use std::sync::atomic::{AtomicBool, Ordering};

use feedback_board::FeedbackReplied;
use laravel::Application;
use laravel::db;
use laravel::event::{self, Event};
use laravel::http::client::Attachment;
use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::testing::{TestRequest, TestResponse};
use serde_json::Value;

use crate::support::pictures::PNG;
use crate::support::{
    REPORTS, User, comment_by, configure, create, create_with, send_report, with_a_broken_disk,
};

fn with_small_files() -> Application {
    create_with(|settings| settings.max_kb = 1)
}

fn with_a_listener_that_fails_once() -> Application {
    let has_failed = AtomicBool::new(false);

    configure()
        .with_events(|events, _| {
            events.listen(move |_: Event<FeedbackReplied>| {
                let result = match has_failed.swap(true, Ordering::Relaxed) {
                    true => Ok(()),
                    false => Err(laravel::Error::msg("The mail server is down.")),
                };

                async move { result }
            });
        })
        .create()
}

struct Reporter<'a> {
    app: &'a Application,
    user: User,
    report: i64,
}

impl<'a> Reporter<'a> {
    async fn new(app: &'a Application) -> laravel::Result<Self> {
        let user = User::factory().create().await?;
        let report = send_report(app, &user).await["id"].as_i64().unwrap();

        Ok(Self { app, user, report })
    }

    fn write(&self) -> TestRequest {
        self.app
            .post(format!("{REPORTS}/{}/replies", self.report))
            .acting_as(&self.user)
    }

    async fn reply(&self, body: Value) -> TestResponse {
        self.write().json(body).await
    }

    async fn image(&self, contents: impl Into<Vec<u8>>, name: &str) -> TestResponse {
        self.write()
            .attach("file", Attachment::from_data(contents.into(), name))
            .await
    }
}

#[laravel::test(app = create)]
async fn a_reply_is_saved_and_answered_with_the_report(app: Application) -> laravel::Result<()> {
    app.freeze_second();
    let reporter = Reporter::new(&app).await?;
    app.travel(1.hours());
    let events = event::fake();

    let answer = reporter
        .reply(json!({ "body": "It happens in Safari too." }))
        .await;

    answer
        .assert_status(201)
        .assert_header("cache-control", "no-store, private");
    let id = answer.json()["data"]["comment_id"].as_i64().unwrap();
    app.assert_database_has(
        "feedback_comments",
        json!({
            "id": id,
            "feedback_item_id": reporter.report,
            "author_type": "user",
            "author_id": reporter.user.id.to_string(),
            "author_role": "reporter",
            "body": "It happens in Safari too.",
            "is_internal": false,
        }),
    )
    .await;
    let time = laravel::now()
        .strftime("%Y-%m-%dT%H:%M:%S+00:00")
        .to_string();
    let report = &answer.json()["data"]["report"];
    assert_eq!(report["id"], reporter.report);
    assert_eq!(
        report["comments"],
        json!([{
            "id": id,
            "role": "reporter",
            "mine": true,
            "body": "It happens in Safari too.",
            "format": "plain",
            "edited_at": null,
            "editable": true,
            "created_at": time,
            "attachments": [],
        }])
    );
    events.assert_dispatched_times::<FeedbackReplied>(1);
    events.assert_dispatched_where::<FeedbackReplied>(|event| {
        event.comment_id == id && !event.is_internal && !event.is_quiet
    });
    let list = app.get(REPORTS).acting_as(&reporter.user).await.json();
    assert_eq!(list["data"][0]["activity_at"], json!(time));
    Ok(())
}

#[laravel::test(app = create)]
async fn a_reply_is_public_and_the_reporters_whatever_else_is_sent(
    app: Application,
) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;

    reporter
        .reply(json!({
            "body": "Hello",
            "is_internal": true,
            "internal": true,
            "author_role": "developer",
            "status": "closed",
        }))
        .await
        .assert_status(201);

    app.assert_database_has(
        "feedback_comments",
        json!({ "is_internal": false, "author_role": "reporter" }),
    )
    .await;
    app.assert_database_has("feedback_items", json!({ "status": "new" }))
        .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn whoever_replies_has_read_the_report(app: Application) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;
    let omar = User::factory().developer().create().await?;
    app.travel(1.minutes());
    comment_by(&omar, "developer", reporter.report, false).await?;
    let unread = async || {
        let list = app.get(REPORTS).acting_as(&reporter.user).await.json();
        list["data"][0]["unread"].clone()
    };
    assert_eq!(unread().await, 1);
    app.travel(1.minutes());

    reporter.reply(json!({ "body": "Thank you." })).await;

    assert_eq!(unread().await, 0);
    Ok(())
}

#[laravel::test(app = create)]
async fn an_image_belongs_to_its_reply(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;

    for (fields, body) in [
        (json!({ "body": "Like this." }), "Like this."),
        (json!({}), ""),
        (json!({ "body": "" }), ""),
    ] {
        let answer = reporter
            .write()
            .form(fields)
            .attach("file", Attachment::from_data(PNG, "after.png"))
            .await;

        answer.assert_status(201);
        let data = &answer.json()["data"];
        let reply = data["report"]["comments"].as_array().unwrap().last();
        let reply = reply.unwrap().clone();
        assert_eq!(reply["id"], data["comment_id"]);
        assert_eq!(reply["body"], body);
        assert_eq!(reply["attachments"][0]["name"], "after.png");
        assert_eq!(reply["attachments"][0]["image"], true);
        assert_eq!(data["report"]["attachments"], json!([]));
        app.assert_database_has(
            "feedback_attachments",
            json!({
                "id": reply["attachments"][0]["id"],
                "feedback_item_id": reporter.report,
                "feedback_comment_id": reply["id"],
            }),
        )
        .await;
    }
    let files: Vec<String> = disk.all_files("").try_collect().await?;
    assert_eq!(files.len(), 3);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_reply_needs_a_text_or_an_image(app: Application) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;

    for body in [
        json!({}),
        json!({ "body": "" }),
        json!({ "body": " \n " }),
        json!({ "body": null, "file": null }),
    ] {
        let answer = reporter.reply(body).await;

        answer.assert_status(422);
        assert_eq!(
            answer.json(),
            json!({
                "message": "Write a reply or attach an image.",
                "errors": { "body": ["Write a reply or attach an image."] },
            })
        );
    }
    app.assert_database_count("feedback_comments", 0).await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_text_is_as_long_as_that_of_a_report(app: Application) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;

    for body in [json!(["a"]), json!("a".repeat(16_001)), json!("a\0b")] {
        reporter
            .reply(json!({ "body": body }))
            .await
            .assert_invalid(&["body"]);
    }
    app.assert_database_count("feedback_comments", 0).await;

    let longest = "😀".repeat(16_000);
    reporter
        .reply(json!({ "body": longest }))
        .await
        .assert_status(201);
    app.assert_database_has("feedback_comments", json!({ "body": longest }))
        .await;
    Ok(())
}

#[laravel::test(app = with_small_files)]
async fn a_reply_takes_only_images_up_to_the_size(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;
    let too_large = [PNG, &[0; 1024]].concat();

    for (contents, name) in [
        (&b"%PDF-1.4\n%%EOF"[..], "a.pdf"),
        (br#"<svg xmlns="http://www.w3.org/2000/svg"/>"#, "a.svg"),
        (b"Only a text", "a.png"),
        (&too_large, "a.png"),
    ] {
        reporter
            .image(contents, name)
            .await
            .assert_invalid(&["file"]);
    }
    app.assert_database_count("feedback_comments", 0).await;
    let files: Vec<String> = disk.all_files("").try_collect().await?;
    assert_eq!(files, [""; 0]);
    Ok(())
}

#[laravel::test(app = with_a_broken_disk)]
async fn no_reply_stays_when_its_image_cannot_be_saved(app: Application) -> laravel::Result<()> {
    let reporter = Reporter::new(&app).await?;
    let events = event::fake();

    reporter
        .write()
        .form([("body", "Like this.")])
        .attach("file", Attachment::from_data(PNG, "after.png"))
        .await
        .assert_status(500);

    app.assert_database_count("feedback_comments", 0).await;
    app.assert_database_missing("feedback_activities", json!({ "action": "replied" }))
        .await;
    events.assert_nothing_dispatched();
    Ok(())
}

#[laravel::test(app = create)]
async fn a_reply_that_is_sent_again_is_saved_once(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let mut reporter = Reporter::new(&app).await?;
    let events = event::fake();
    let send = async |reporter: &Reporter<'_>| {
        let answer = reporter
            .write()
            .header("idempotency-key", "a1b2")
            .form([("body", "Like this.")])
            .attach("file", Attachment::from_data(PNG, "after.png"))
            .await;

        answer.assert_status(201).json()["data"].clone()
    };

    let first = send(&reporter).await;
    let second = send(&reporter).await;

    assert_eq!(second["comment_id"], first["comment_id"]);
    assert_eq!(second["report"]["comments"], first["report"]["comments"]);
    app.assert_database_count("feedback_comments", 1).await;
    app.assert_database_count("feedback_attachments", 1).await;
    let files: Vec<String> = disk.all_files("").try_collect().await?;
    assert_eq!(files.len(), 1);
    events.assert_dispatched_times::<FeedbackReplied>(1);

    let report = send_report(&app, &reporter.user).await;
    reporter.report = report["id"].as_i64().unwrap();
    assert_ne!(send(&reporter).await["comment_id"], first["comment_id"]);
    Ok(())
}

#[laravel::test(app = with_a_listener_that_fails_once)]
async fn a_reply_is_saved_once_when_the_application_fails_after_it(
    app: Application,
) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;
    let send = || {
        reporter
            .write()
            .header("idempotency-key", "a1b2")
            .attach("file", Attachment::from_data(PNG, "after.png"))
    };

    send().await.assert_status(500);
    let answer = send().await;

    answer.assert_status(201);
    let comments = &answer.json()["data"]["report"]["comments"];
    assert_eq!(comments.as_array().unwrap().len(), 1);
    assert_eq!(comments[0]["attachments"].as_array().unwrap().len(), 1);
    let path: Option<String> = db::table("feedback_attachments").value("path").await?;
    let files: Vec<String> = disk.all_files("").try_collect().await?;
    assert_eq!(files, [path.unwrap()]);
    Ok(())
}

use feedback_board::FeedbackReplied;
use laravel::event;
use laravel::http::client::Attachment;
use laravel::storage;
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::testing::{TestRequest, TestResponse};
use serde_json::Value;

use super::desk::Desk;
use crate::support::pictures::PNG;
use crate::support::{create, create_with, send_report};

fn with_small_files() -> Application {
    create_with(|settings| settings.max_kb = 1)
}

fn with_a_broken_disk() -> Application {
    create_with(|settings| settings.disk = "gone".to_owned())
}

fn write(desk: &Desk<'_>) -> TestRequest {
    desk.app
        .post(desk.address("/comments"))
        .acting_as(&desk.omar)
}

async fn image(desk: &Desk<'_>, fields: Value, contents: &[u8], name: &str) -> TestResponse {
    write(desk)
        .form(fields)
        .attach("file", Attachment::from_data(contents.to_vec(), name))
        .await
}

#[laravel::test(app = create)]
async fn a_comment_is_for_the_reporter_or_only_for_developers(
    app: Application,
) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    for (internal, body) in [
        (false, "Which **browser** is it?"),
        (true, "It is the cache."),
    ] {
        let events = event::fake();
        let answer = desk
            .change("/comments", json!({ "body": body, "internal": internal }))
            .await;

        answer
            .assert_status(201)
            .assert_header("cache-control", "no-store, private");
        let id = answer.json()["data"]["comment_id"].as_i64().unwrap();
        let comment = &answer.json()["data"]["report"]["feed"][0];
        assert_eq!(comment["id"], id);
        assert_eq!(comment["role"], "developer");
        assert_eq!(comment["name"], "Omar");
        assert_eq!(comment["internal"], internal);
        assert_eq!(comment["body"], body);
        app.assert_database_has(
            "feedback_comments",
            json!({
                "id": id,
                "author_type": "user",
                "author_id": desk.omar.id.to_string(),
                "is_internal": internal,
            }),
        )
        .await;
        events.assert_dispatched_times::<FeedbackReplied>(1);
        events.assert_dispatched_where::<FeedbackReplied>(move |event| {
            event.comment_id == id && event.is_internal == internal && !event.is_quiet
        });
    }

    app.assert_database_has(
        "feedback_reads",
        json!({ "feedback_item_id": desk.report, "reader_id": desk.omar.id.to_string() }),
    )
    .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn an_image_belongs_to_its_comment(app: Application) -> laravel::Result<()> {
    storage::fake("local")?;
    let desk = Desk::new(&app).await?;

    for (fields, body, is_internal) in [
        (
            json!({ "body": "Like this?", "internal": "0" }),
            "Like this?",
            false,
        ),
        (json!({ "internal": "0" }), "", false),
        (json!({ "body": "", "internal": "0" }), "", false),
        (
            json!({ "body": "Before the fix.", "internal": "1" }),
            "Before the fix.",
            true,
        ),
    ] {
        let answer = image(&desk, fields, PNG, "after.png").await;

        answer.assert_status(201);
        let report = &answer.json()["data"]["report"];
        let comment = &report["feed"][0];
        assert_eq!(comment["body"], body);
        assert_eq!(comment["internal"], is_internal);
        assert_eq!(comment["attachments"][0]["name"], "after.png");
        assert_eq!(comment["attachments"][0]["image"], true);
        let files = report["attachments"].as_array().unwrap();
        assert_eq!(files.last(), Some(&comment["attachments"][0]));
        // The cover is a picture of the reporter.
        assert_eq!(report["cover"], json!(null));
        app.assert_database_has(
            "feedback_attachments",
            json!({
                "id": comment["attachments"][0]["id"],
                "feedback_item_id": desk.report,
                "feedback_comment_id": comment["id"],
            }),
        )
        .await;
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn a_comment_needs_a_text_or_an_image(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    for body in [
        json!({ "internal": false }),
        json!({ "internal": false, "body": "" }),
        json!({ "internal": false, "body": " \n " }),
        json!({ "internal": false, "body": null, "file": null }),
    ] {
        let answer = desk.change("/comments", body).await;

        answer.assert_status(422);
        assert_eq!(
            answer.json(),
            json!({
                "message": "Write a reply or attach an image.",
                "errors": { "body": ["Write a reply or attach an image."] },
            })
        );
    }

    app.assert_database_empty("feedback_comments").await;
    app.assert_database_empty("feedback_reads").await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_text_is_as_long_as_that_of_a_report(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    for body in [json!(["a"]), json!("a".repeat(16_001)), json!("a\0b")] {
        desk.change("/comments", json!({ "body": body, "internal": false }))
            .await
            .assert_invalid(&["body"]);
    }
    app.assert_database_empty("feedback_comments").await;

    let longest = "😀".repeat(16_000);
    desk.change("/comments", json!({ "body": longest, "internal": false }))
        .await
        .assert_status(201);
    app.assert_database_has("feedback_comments", json!({ "body": longest }))
        .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_developer_says_whether_the_reporter_reads_it(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    for body in [
        json!({ "body": "Hello" }),
        json!({ "body": "Hello", "internal": null }),
        json!({ "body": "Hello", "internal": "maybe" }),
    ] {
        desk.change("/comments", body)
            .await
            .assert_invalid(&["internal"]);
    }

    app.assert_database_empty("feedback_comments").await;
    Ok(())
}

#[laravel::test(app = with_small_files)]
async fn a_comment_takes_only_images_up_to_the_size(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let desk = Desk::new(&app).await?;
    let too_large = [PNG, &[0; 1024]].concat();

    for (contents, name) in [
        (&b"%PDF-1.4\n%%EOF"[..], "a.pdf"),
        (br#"<svg xmlns="http://www.w3.org/2000/svg"/>"#, "a.svg"),
        (&too_large, "a.png"),
    ] {
        let fields = json!({ "body": "Like this?", "internal": "0" });

        image(&desk, fields, contents, name)
            .await
            .assert_invalid(&["file"]);
    }

    app.assert_database_empty("feedback_comments").await;
    let files: Vec<String> = disk.all_files("").try_collect().await?;
    assert_eq!(files, [""; 0]);
    Ok(())
}

#[laravel::test(app = with_a_broken_disk)]
async fn no_comment_stays_when_its_image_cannot_be_saved(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let events = event::fake();
    let fields = json!({ "body": "Like this?", "internal": "0" });

    image(&desk, fields, PNG, "after.png")
        .await
        .assert_status(500);

    app.assert_database_empty("feedback_comments").await;
    app.assert_database_empty("feedback_attachments").await;
    events.assert_not_dispatched::<FeedbackReplied>();
    Ok(())
}

#[laravel::test(app = create)]
async fn a_comment_that_is_sent_again_is_saved_once(app: Application) -> laravel::Result<()> {
    let mut desk = Desk::new(&app).await?;
    let events = event::fake();
    let send = async |desk: &Desk<'_>| {
        let answer = write(desk)
            .header("idempotency-key", "a1b2")
            .json(json!({ "body": "Which browser is it?", "internal": false }))
            .await;

        answer.assert_status(201).json()["data"]["comment_id"].clone()
    };

    let first = send(&desk).await;

    assert_eq!(send(&desk).await, first);
    app.assert_database_count("feedback_comments", 1).await;
    events.assert_dispatched_times::<FeedbackReplied>(1);

    desk.report = send_report(&app, &desk.lena).await["id"].as_i64().unwrap();
    assert_ne!(send(&desk).await, first);
    Ok(())
}

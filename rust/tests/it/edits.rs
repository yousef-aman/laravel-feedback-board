use feedback_board::FeedbackReplied;
use laravel::Application;
use laravel::db::{self, values};
use laravel::event;
use laravel::http::client::Attachment;
use laravel::model::update;
use laravel::storage;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::support::pictures::PNG;
use crate::support::{
    REPORTS, Statements, User, assert_locks_a_report, comment_by, create, file_of, file_with,
    send_report,
};

const COMMENTS: &str = "/feedback-board/api/v1/comments";

// Lena's report, which Omar works on.
struct Conversation<'a> {
    app: &'a Application,
    lena: User,
    omar: User,
    report: i64,
}

impl<'a> Conversation<'a> {
    async fn new(app: &'a Application) -> laravel::Result<Self> {
        app.freeze_second();
        let lena = User::factory().create().await?;
        let omar = User::factory().developer().create().await?;
        let report = send_report(app, &lena).await["id"].as_i64().unwrap();
        app.travel(1.hours());

        Ok(Self {
            app,
            lena,
            omar,
            report,
        })
    }

    async fn reply(&self) -> laravel::Result<i64> {
        comment_by(&self.lena, "reporter", self.report, false).await
    }

    async fn edit(&self, changes: Value) -> TestResponse {
        let text = json!({
            "title": "Save fails",
            "description": "In **both** tabs.",
            "format": "markdown",
            "edited_at": null,
        });

        self.send(&self.lena, &self.address(), changed(text, changes))
            .await
    }

    async fn edit_comment(&self, author: &User, id: i64, changes: Value) -> TestResponse {
        let text = json!({ "body": "Now **fixed**.", "format": "markdown", "edited_at": null });

        self.send(author, &comment_address(id), changed(text, changes))
            .await
    }

    async fn send(&self, author: &User, address: &str, body: Value) -> TestResponse {
        self.app.post(address).acting_as(author).json(body).await
    }

    fn address(&self) -> String {
        format!("{REPORTS}/{}/edit", self.report)
    }

    async fn shown(&self) -> Value {
        let report = self.app.get(format!("{REPORTS}/{}", self.report));

        report.acting_as(&self.lena).await.json()["data"].clone()
    }

    async fn move_to(&self, status: &str) -> laravel::Result<()> {
        db::table("feedback_items")
            .update(values! { status: status })
            .await?;

        Ok(())
    }
}

fn comment_address(id: i64) -> String {
    format!("{COMMENTS}/{id}/edit")
}

fn changed(mut text: Value, changes: Value) -> Value {
    let Value::Object(changes) = changes else {
        panic!("{changes} is no object");
    };
    text.as_object_mut().unwrap().extend(changes);

    text
}

fn now() -> Value {
    let time = laravel::now().strftime("%Y-%m-%dT%H:%M:%S+00:00");

    json!(time.to_string())
}

async fn bodies() -> laravel::Result<Vec<String>> {
    db::table("feedback_comments")
        .order_by("id")
        .pluck("body")
        .await
}

#[laravel::test(app = create)]
async fn a_reporter_changes_their_report_and_it_says_when(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let shown = conversation.shown().await;
    assert_eq!(shown["edited_at"], json!(null));
    assert_eq!(shown["editable"], true);

    let answer = conversation.edit(json!({})).await;

    answer
        .assert_ok()
        .assert_header("cache-control", "no-store, private");
    assert_eq!(
        answer.json(),
        json!({ "data": {
            "id": conversation.report,
            "title": "Save fails",
            "description": "In **both** tabs.",
            "format": "markdown",
            "edited_at": now(),
            "attachments": [],
        } })
    );
    let shown = conversation.shown().await;
    assert_eq!(shown["title"], "Save fails");
    assert_eq!(shown["format"], "markdown");
    assert_eq!(shown["edited_at"], now());
    app.assert_database_count("feedback_activities", 1).await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_description_is_plain_again_and_taken_away(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let stored = async |description, format| {
        app.assert_database_has(
            "feedback_items",
            json!({ "description": description, "description_format": format }),
        )
        .await;
    };

    conversation.edit(json!({})).await.assert_ok();
    stored(Some("In **both** tabs."), Some("markdown")).await;

    let seen = now();
    app.travel(1.minutes());
    let plain = json!({ "description": "In both.", "format": "plain", "edited_at": seen });
    conversation.edit(plain).await.assert_ok();
    stored(Some("In both."), None).await;

    let seen = now();
    app.travel(1.minutes());
    conversation
        .edit(json!({ "description": null, "edited_at": seen }))
        .await
        .assert_ok()
        .assert_json_path("data.description", json!(null))
        .assert_json_path("data.format", "plain");
    stored(None, None).await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_text_that_stayed_the_same_is_not_edited(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let reply = conversation.reply().await?;
    let same = json!({ "title": "The button is gone", "description": null });

    conversation
        .edit(same)
        .await
        .assert_ok()
        .assert_json_path("data.edited_at", json!(null));
    let same = json!({ "body": bodies().await?[0], "format": "plain" });
    conversation
        .edit_comment(&conversation.lena, reply, same)
        .await
        .assert_ok()
        .assert_json_path("data.edited_at", json!(null));
    Ok(())
}

#[laravel::test(app = create)]
async fn people_change_the_comments_that_they_wrote(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let events = event::fake();

    for (author, role, is_internal) in [
        (&conversation.lena, "reporter", false),
        (&conversation.omar, "developer", false),
        (&conversation.omar, "developer", true),
    ] {
        let comment = comment_by(author, role, conversation.report, is_internal).await?;

        let answer = conversation.edit_comment(author, comment, json!({})).await;

        answer.assert_ok();
        assert_eq!(
            answer.json(),
            json!({ "data": {
                "id": comment,
                "body": "Now **fixed**.",
                "format": "markdown",
                "edited_at": now(),
                "attachments": [],
            } })
        );
        app.assert_database_has(
            "feedback_comments",
            json!({ "id": comment, "body": "Now **fixed**.", "is_internal": is_internal }),
        )
        .await;
    }
    events.assert_not_dispatched::<FeedbackReplied>();
    Ok(())
}

#[laravel::test(app = create)]
async fn only_its_author_changes_a_text(app: Application) -> laravel::Result<()> {
    let mut conversation = Conversation::new(&app).await?;
    let report = conversation.report;
    let dana = User::factory().developer().create().await?;
    let hers = conversation.reply().await?;
    let his = comment_by(&conversation.omar, "developer", report, false).await?;
    let agents = comment_by(&conversation.omar, "ai", report, false).await?;

    let refused = async |author: &User, comment: i64| {
        conversation
            .edit_comment(author, comment, json!({}))
            .await
            .assert_forbidden();
    };
    refused(&conversation.lena, his).await;
    refused(&conversation.omar, hers).await;
    refused(&conversation.omar, agents).await;
    refused(&dana, his).await;
    for developer in [&conversation.omar, &dana] {
        let text =
            json!({ "title": "A", "description": null, "format": "plain", "edited_at": null });
        conversation
            .send(developer, &conversation.address(), text)
            .await
            .assert_forbidden();
    }

    let omar = &mut conversation.omar;
    update!(omar {
        is_developer: false
    })
    .await?;
    let edit = conversation.edit_comment(&conversation.omar, his, json!({}));
    edit.await.assert_forbidden();

    for body in bodies().await? {
        assert!(body.starts_with("Written by "), "{body}");
    }
    app.assert_database_missing("feedback_items", json!({ "title": "A" }))
        .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn the_texts_of_a_report_that_is_over_stay(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let reply = conversation.reply().await?;
    let lena = &conversation.lena;

    for status in ["closed", "declined"] {
        conversation.move_to(status).await?;

        let report = conversation.edit(json!({})).await;
        let comment = conversation.edit_comment(lena, reply, json!({})).await;

        for answer in [&report, &comment] {
            answer.assert_status(409).assert_json_path("code", "closed");
            answer.assert_json_path(
                "message",
                "This report is closed, so its texts can no longer be changed.",
            );
        }
        report.assert_json_path("data.title", "The button is gone");
        comment.assert_json_path("data.body", &bodies().await?[0]);
        let shown = conversation.shown().await;
        assert_eq!(shown["editable"], false);
        assert_eq!(shown["comments"][0]["editable"], false);
    }

    conversation.move_to("resolved").await?;
    conversation.edit(json!({})).await.assert_ok();
    let edit = conversation.edit_comment(lena, reply, json!({})).await;
    edit.assert_ok();
    let shown = conversation.shown().await;
    assert_eq!(shown["editable"], true);
    assert_eq!(shown["comments"][0]["editable"], true);
    Ok(())
}

#[laravel::test(app = create)]
async fn an_older_window_writes_over_nothing(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let reply = conversation.reply().await?;
    let lena = &conversation.lena;
    conversation.edit(json!({})).await.assert_ok();
    let first = conversation.edit_comment(lena, reply, json!({})).await;
    first.assert_ok();

    let report = conversation.edit(json!({ "title": "Older" })).await;
    let older = json!({ "body": "Older" });
    let comment = conversation.edit_comment(lena, reply, older).await;

    for answer in [&report, &comment] {
        answer
            .assert_status(409)
            .assert_json_path("code", "changed")
            .assert_json_path("data.edited_at", now());
    }
    report.assert_json_path("data.title", "Save fails");
    comment.assert_json_path("data.body", "Now **fixed**.");
    assert_eq!(conversation.shown().await["title"], "Save fails");
    assert_eq!(bodies().await?, ["Now **fixed**."]);
    Ok(())
}

#[laravel::test(app = create)]
async fn edits_in_one_second_are_told_apart(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let reply = conversation.reply().await?;
    let edit = async |text: &str, seen: &Value| {
        let title = json!({ "title": text, "edited_at": seen });
        let body = json!({ "body": text, "edited_at": seen });

        [
            conversation.edit(title).await,
            conversation
                .edit_comment(&conversation.lena, reply, body)
                .await,
        ]
    };

    let mut seen = json!(null);
    for (text, seconds) in [("First", 0), ("Second", 1), ("Third", 2)] {
        let before = seen.clone();

        for answer in edit(text, &before).await {
            answer.assert_ok();
            seen = answer.json()["data"]["edited_at"].clone();
            let time = laravel::now() + seconds.seconds();
            let time = time.strftime("%Y-%m-%dT%H:%M:%S+00:00").to_string();
            assert_eq!(seen, time);
        }
        for answer in edit("Older window", &before).await {
            answer
                .assert_status(409)
                .assert_json_path("data.edited_at", &seen);
        }
    }
    assert_eq!(bodies().await?, ["Third"]);
    Ok(())
}

// Another edit can be saved until then, and MySQL shows a transaction what its first read saw.
#[laravel::test(app = create)]
async fn a_text_is_read_once_its_report_is_locked(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let reply = conversation.reply().await?;
    let statements = Statements::listen();

    conversation.edit(json!({})).await.assert_ok();
    let edit = statements.of_the_transaction();
    assert_locks_a_report(&edit[0]);
    assert!(edit[1].starts_with("update feedback_items"), "{edit:?}");

    let lena = &conversation.lena;
    let answer = conversation.edit_comment(lena, reply, json!({})).await;
    answer.assert_ok();
    let edit = statements.of_the_transaction();
    assert_locks_a_report(&edit[0]);
    assert!(edit[1].contains("from feedback_comments"), "{edit:?}");
    Ok(())
}

#[laravel::test(app = create)]
async fn a_text_that_was_left_out_is_not_an_empty_one(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let lena = &conversation.lena;
    conversation.edit(json!({})).await.assert_ok();
    let reply = conversation.reply().await?;
    file_of(conversation.report, Some(reply), "beside.png").await?;

    let title = json!({ "title": "New", "format": "plain", "edited_at": now() });
    conversation
        .send(lena, &conversation.address(), title)
        .await
        .assert_invalid(&["description"]);
    let nothing = json!({ "format": "plain", "edited_at": null });
    conversation
        .send(lena, &comment_address(reply), nothing)
        .await
        .assert_invalid(&["body"]);

    let shown = conversation.shown().await;
    assert_eq!(shown["title"], "Save fails");
    assert_eq!(shown["description"], "In **both** tabs.");
    assert_eq!(shown["comments"][0]["edited_at"], json!(null));
    Ok(())
}

#[laravel::test(app = create)]
async fn a_comment_needs_a_text_or_a_file_beside_it(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let (lena, report) = (&conversation.lena, conversation.report);
    let reply = conversation.reply().await?;
    file_with(report, Some(reply), "between.png", Some("abcd12345")).await?;

    for body in [json!(null), json!(""), json!(" \n ")] {
        conversation
            .edit_comment(lena, reply, json!({ "body": body }))
            .await
            .assert_invalid_messages(&[("body", "Write a reply or attach an image.")]);
    }

    file_of(report, Some(reply), "beside.png").await?;
    conversation
        .edit_comment(lena, reply, json!({ "body": null }))
        .await
        .assert_ok()
        .assert_json_path("data.body", "")
        .assert_json_path("data.attachments.0.name", "beside.png");
    Ok(())
}

#[laravel::test(app = create)]
async fn an_edit_is_checked_as_a_new_text_is(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let lena = &conversation.lena;
    let reply = conversation.reply().await?;

    for (field, value) in [
        ("title", json!(null)),
        ("title", json!(" ")),
        ("title", json!("a".repeat(256))),
        ("title", json!("a\0b")),
        ("description", json!(["a"])),
        ("description", json!("a".repeat(16_001))),
        ("description", json!("a\0b")),
        ("format", json!(null)),
        ("format", json!("html")),
        ("edited_at", json!(["a"])),
    ] {
        conversation
            .edit(json!({ field: value }))
            .await
            .assert_invalid(&[field]);
    }
    for (field, value) in [
        ("body", json!(["a"])),
        ("body", json!("a".repeat(16_001))),
        ("body", json!("a\0b")),
        ("format", json!("html")),
    ] {
        conversation
            .edit_comment(lena, reply, json!({ field: value }))
            .await
            .assert_invalid(&[field]);
    }
    let unseen = json!({ "title": "A", "description": null, "format": "plain" });
    conversation
        .send(lena, &conversation.address(), unseen)
        .await
        .assert_invalid(&["edited_at"]);
    let unseen = json!({ "body": "A", "format": "plain" });
    conversation
        .send(lena, &comment_address(reply), unseen)
        .await
        .assert_invalid(&["edited_at"]);

    let shown = conversation.shown().await;
    assert_eq!(shown["edited_at"], json!(null));
    assert_eq!(shown["comments"][0]["edited_at"], json!(null));
    Ok(())
}

#[laravel::test(app = create)]
async fn a_text_that_was_longer_stays_as_long_as_it_is(app: Application) -> laravel::Result<()> {
    let conversation = Conversation::new(&app).await?;
    let lena = &conversation.lena;
    let reply = conversation.reply().await?;
    let long = "ص".repeat(20_000);
    let longer = format!("{long}ص");
    db::table("feedback_items")
        .update(values! { description: &long })
        .await?;
    db::table("feedback_comments")
        .update(values! { body: &long })
        .await?;

    conversation
        .edit(json!({ "description": longer }))
        .await
        .assert_invalid(&["description"]);
    conversation
        .edit_comment(lena, reply, json!({ "body": longer }))
        .await
        .assert_invalid(&["body"]);

    let edit = conversation.edit(json!({ "description": long })).await;
    edit.assert_ok();
    let edit = json!({ "body": long, "format": "markdown" });
    let edit = conversation.edit_comment(lena, reply, edit).await;
    edit.assert_ok();
    Ok(())
}

#[laravel::test(app = create)]
async fn an_image_that_was_taken_out_is_deleted_and_no_other(
    app: Application,
) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let conversation = Conversation::new(&app).await?;
    let (lena, report) = (&conversation.lena, conversation.report);
    let reply = conversation.reply().await?;
    let other = conversation.reply().await?;
    for (comment, name, key) in [
        (Some(reply), "kept.png", Some("kept12345")),
        (Some(reply), "gone.png", Some("gone12345")),
        (Some(reply), "beside.png", None),
        (Some(other), "of-another.png", Some("gone12345")),
        (None, "of-the-report.png", Some("gone12345")),
        (None, "beside-the-report.png", None),
    ] {
        file_with(report, comment, name, key).await?;
        let path = format!("feedback-board/{report}/{name}");
        disk.put(&path, PNG.to_vec()).await?;
    }
    let left = async || {
        let names: laravel::Result<Vec<String>> = db::table("feedback_attachments")
            .order_by("id")
            .pluck("original_name")
            .await;
        let names = names.unwrap();
        for name in [
            "kept.png",
            "gone.png",
            "beside.png",
            "of-another.png",
            "of-the-report.png",
            "beside-the-report.png",
        ] {
            let path = format!("feedback-board/{report}/{name}");
            if names.iter().any(|left| left == name) {
                disk.assert_exists(&path).await;
            } else {
                disk.assert_missing(&path).await;
            }
        }

        names
    };

    let body = json!({ "body": "Look: ![a.png](image:kept12345)" });
    let answer = conversation.edit_comment(lena, reply, body).await;

    answer
        .assert_ok()
        .assert_json_path("data.attachments.0.key", "kept12345")
        .assert_json_path("data.attachments.1.name", "beside.png");
    assert_eq!(
        left().await,
        [
            "kept.png",
            "beside.png",
            "of-another.png",
            "of-the-report.png",
            "beside-the-report.png",
        ]
    );

    conversation.edit(json!({})).await.assert_ok();
    assert_eq!(
        left().await,
        [
            "kept.png",
            "beside.png",
            "of-another.png",
            "beside-the-report.png",
        ]
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn a_text_takes_images_for_half_an_hour_after_its_edit(
    app: Application,
) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let conversation = Conversation::new(&app).await?;
    let lena = &conversation.lena;
    let reply = conversation.reply().await?;
    let add = async |to: &str| {
        app.post(to)
            .acting_as(lena)
            .form([("key", "late12345")])
            .attach("file", Attachment::from_data(PNG, "a.png"))
            .await
    };
    let to_the_report = format!("{REPORTS}/{}/attachments", conversation.report);
    let to_the_reply = format!("{COMMENTS}/{reply}/attachments");
    app.travel(2.hours());
    for address in [&to_the_report, &to_the_reply] {
        let answer = add(address).await;
        answer.assert_status(409);
        answer.assert_json_path("code", "expired");
    }

    let image = "![a.png](image:late12345)";
    let edit = conversation.edit(json!({ "description": image })).await;
    edit.assert_ok();
    let edit = json!({ "body": image });
    let edit = conversation.edit_comment(lena, reply, edit).await;
    edit.assert_ok();

    app.travel(30.minutes());
    for address in [&to_the_report, &to_the_reply] {
        add(address)
            .await
            .assert_status(201)
            .assert_json_path("data.key", "late12345");
    }
    app.travel(1.seconds());
    for address in [&to_the_report, &to_the_reply] {
        add(address).await.assert_status(409);
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn edits_have_the_limit_of_replies(app: Application) -> laravel::Result<()> {
    app.freeze_time();
    let conversation = Conversation::new(&app).await?;
    let lena = &conversation.lena;
    let reply = conversation.reply().await?;

    for _ in 0..10 {
        conversation.edit(json!({ "title": null })).await;
        conversation
            .edit_comment(lena, reply, json!({ "body": null }))
            .await
            .assert_status(422);
    }

    conversation.edit(json!({})).await.assert_status(429);
    conversation
        .edit_comment(lena, reply, json!({}))
        .await
        .assert_status(429)
        .assert_header("cache-control", "no-store, private");
    app.post(format!("{REPORTS}/{}/replies", conversation.report))
        .acting_as(lena)
        .json(json!({ "body": "Any news?" }))
        .await
        .assert_status(429);
    Ok(())
}

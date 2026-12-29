use laravel::Application;
use laravel::db::{self, values};
use laravel::http::client::Attachment;
use laravel::storage::{self, FakeDisk};
use laravel::stream::TryStreamExt;
use laravel::testing::prelude::*;
use laravel::testing::{TestRequest, TestResponse};
use serde_json::Value;

use crate::support::pictures::{JPEG, LOCATION, PNG};
use crate::support::{User, create, create_with, send_report};

fn with_metadata() -> Application {
    create_with(|settings| settings.strip_metadata = false)
}

fn with_two_files() -> Application {
    create_with(|settings| settings.max_files = 2)
}

fn with_small_files() -> Application {
    create_with(|settings| settings.max_kb = 512)
}

fn with_large_files() -> Application {
    create_with(|settings| settings.max_kb = 20 * 1024)
}

fn with_drawings() -> Application {
    create_with(|settings| settings.extensions = vec!["dwg".to_owned()])
}

fn with_many_files() -> Application {
    create_with(|settings| settings.max_files = 100)
}

struct Reporter<'a> {
    app: &'a Application,
    user: User,
    report: Value,
}

impl<'a> Reporter<'a> {
    async fn new(app: &'a Application) -> laravel::Result<Self> {
        let user = User::factory().create().await?;
        let report = send_report(app, &user).await;

        Ok(Self { app, user, report })
    }

    fn files(&self) -> &str {
        self.report["attachments"]["url"].as_str().unwrap()
    }

    async fn add(&self, contents: impl Into<Vec<u8>>, name: &str) -> TestResponse {
        add(self.app, self.files(), contents, name)
            .acting_as(&self.user)
            .await
    }
}

fn add(app: &Application, files: &str, contents: impl Into<Vec<u8>>, name: &str) -> TestRequest {
    app.post(files)
        .attach("file", Attachment::from_data(contents.into(), name))
}

async fn path() -> laravel::Result<String> {
    let path: Option<String> = db::table("feedback_attachments").value("path").await?;

    Ok(path.unwrap())
}

async fn paths(disk: &FakeDisk) -> laravel::Result<Vec<String>> {
    disk.all_files("").try_collect().await
}

#[laravel::test(app = create)]
async fn a_photo_is_saved_without_its_location(app: Application) -> laravel::Result<()> {
    app.freeze_second();
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;

    let answer = reporter.add(JPEG, "beach.jpeg").await;

    answer
        .assert_status(201)
        .assert_header("cache-control", "no-store, private");
    let path = path().await?;
    let directory = format!("feedback-board/{}/", reporter.report["id"]);
    assert!(
        path.starts_with(&directory) && path.ends_with(".jpg"),
        "{path}"
    );
    assert!(!path.contains("beach"), "{path}");
    let saved = disk.get(&path).await?;
    assert!(!saved.windows(LOCATION.len()).any(|bytes| bytes == LOCATION));
    assert!(saved.ends_with(b"pixels\xFF\xD9"));
    let file = answer.json()["data"].clone();
    let time = laravel::now().strftime("%Y-%m-%dT%H:%M:%S+00:00");
    assert_eq!(
        file,
        json!({
            "id": file["id"],
            "name": "beach.jpeg",
            "url": format!("http://localhost/feedback-board/attachments/{}", file["id"]),
            "image": true,
            "key": null,
            "size": saved.len(),
            "created_at": time.to_string(),
        })
    );
    app.assert_database_has(
        "feedback_attachments",
        json!({
            "id": file["id"],
            "feedback_item_id": reporter.report["id"],
            "feedback_comment_id": null,
            "disk": "local",
            "original_name": "beach.jpeg",
            "mime": "image/jpeg",
            "size": saved.len(),
        }),
    )
    .await;
    Ok(())
}

#[laravel::test(app = with_metadata)]
async fn an_application_can_keep_the_metadata(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;

    reporter.add(JPEG, "beach.jpeg").await.assert_status(201);

    disk.assert_contents(&path().await?, JPEG).await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_text_is_saved_as_it_is(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;

    reporter
        .add("GPS module failed", "app.LOG")
        .await
        .assert_status(201);

    let path = path().await?;
    assert!(path.ends_with(".log"), "{path}");
    disk.assert_contents(&path, "GPS module failed").await;
    app.assert_database_has("feedback_attachments", json!({ "mime": "text/plain" }))
        .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn only_the_reporter_adds_files(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;
    let [stranger, developer] = [
        User::factory().create().await?,
        User::factory().developer().create().await?,
    ];

    for user in [&stranger, &developer] {
        add(&app, reporter.files(), PNG, "a.png")
            .acting_as(user)
            .await
            .assert_forbidden()
            .assert_header("cache-control", "no-store, private");
    }
    add(&app, reporter.files(), PNG, "a.png")
        .await
        .assert_unauthorized()
        .assert_exact_json(json!({ "message": "Unauthenticated." }));

    app.assert_database_empty("feedback_attachments").await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_report_that_is_not_there_takes_no_files(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    for id in ["999999", "0", "-1", "abc", "99999999999999999999"] {
        add(
            &app,
            &format!("/feedback-board/api/v1/reports/{id}/attachments"),
            PNG,
            "a.png",
        )
        .acting_as(&user)
        .await
        .assert_not_found()
        .assert_header("content-type", "application/json")
        .assert_header("cache-control", "no-store, private");
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn a_report_takes_files_for_half_an_hour(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;

    app.travel(29.minutes());
    reporter.add(PNG, "a.png").await.assert_status(201);

    app.travel(2.minutes());
    reporter
        .add(PNG, "b.png")
        .await
        .assert_status(409)
        .assert_json_path("code", "expired")
        .assert_header("cache-control", "no-store, private");
    app.assert_database_count("feedback_attachments", 1).await;
    Ok(())
}

#[laravel::test(app = with_two_files)]
async fn a_report_takes_so_many_files(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;
    let report = reporter.report["id"].as_i64().unwrap();
    // The files of an answer have a limit of their own.
    stored_file(
        &disk,
        report,
        Some(comment(report, false).await?),
        "answer.png",
        "image/png",
    )
    .await?;

    reporter.add(PNG, "a.png").await.assert_status(201);
    reporter.add(PNG, "b.png").await.assert_status(201);

    reporter
        .add(PNG, "c.png")
        .await
        .assert_invalid_messages(&[("file", "You can attach up to 2 files.")]);
    app.assert_database_count("feedback_attachments", 3).await;
    assert_eq!(paths(&disk).await?.len(), 3);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_file_of_another_type_is_refused(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;

    for (contents, name) in [
        (&b"MZ\x90\0\x03\0\0\0"[..], "setup.exe"),
        (b"MZ\x90\0\x03\0\0\0", "photo.png"),
        (b"<!DOCTYPE html><script>alert(1)</script>", "photo.png"),
        (
            b"<?xml version=\"1.0\"?><svg xmlns=\"http://www.w3.org/2000/svg\"/>",
            "photo.svg",
        ),
        (b"plain words", "photo.png"),
        (b"plain words", "no-extension"),
        (b"\0\x01\x02\x03", "app.log"),
        (b"", "photo.png"),
        (b"", "notes.txt"),
    ] {
        reporter
            .add(contents, name)
            .await
            .assert_invalid_messages(&[("file", &format!("{name} is not an allowed file type."))]);
    }
    for request in [
        app.post(reporter.files()),
        app.post(reporter.files()).form([("file", "text")]),
    ] {
        request
            .acting_as(&reporter.user)
            .await
            .assert_invalid(&["file"]);
    }

    app.assert_database_empty("feedback_attachments").await;
    assert!(paths(&disk).await?.is_empty());
    Ok(())
}

// Newer versions of infer know a drawing. With one of them only on our side, this file is refused.
#[laravel::test(app = with_drawings)]
async fn a_type_that_the_framework_does_not_know_goes_by_its_name(
    app: Application,
) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;

    reporter
        .add(&b"AC1032\0\0\0\0\0\x06\x01\x80"[..], "plan.dwg")
        .await
        .assert_status(201);
    app.assert_database_count("feedback_attachments", 1).await;
    Ok(())
}

#[laravel::test(app = with_small_files)]
async fn a_file_that_is_too_large_is_refused(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;

    reporter
        .add("a".repeat(512 * 1024), "whole.txt")
        .await
        .assert_status(201);

    reporter
        .add("a".repeat(512 * 1024 + 1), "more.txt")
        .await
        .assert_invalid_messages(&[("file", "more.txt is larger than 0.5 MB.")]);
    app.assert_database_count("feedback_attachments", 1).await;
    Ok(())
}

#[laravel::test(app = with_large_files)]
async fn a_large_file_is_let_in_when_the_settings_allow_it(
    app: Application,
) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;

    reporter
        .add("a".repeat(17 * 1024 * 1024), "large.txt")
        .await
        .assert_status(201);

    reporter
        .add("a".repeat(20 * 1024 * 1024 + 1), "larger.txt")
        .await
        .assert_invalid_messages(&[("file", "larger.txt is larger than 20 MB.")]);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_long_name_still_says_what_the_file_is(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;

    reporter
        .add(PNG, &format!("{}.png", "ص".repeat(300)))
        .await
        .assert_status(201)
        .assert_json_path("data.name", format!("{}.png", "ص".repeat(251)));
    Ok(())
}

#[laravel::test(app = with_many_files)]
async fn a_user_adds_so_many_files_a_minute(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;
    app.freeze_time();

    for _ in 0..60 {
        reporter.add(PNG, "a.png").await.assert_status(201);
    }

    reporter
        .add(PNG, "a.png")
        .await
        .assert_status(429)
        .assert_header_present("retry-after");
    Ok(())
}

async fn comment(report: i64, is_internal: bool) -> laravel::Result<i64> {
    let now = laravel::now().timestamp();

    db::table("feedback_comments")
        .insert_get_id(
            values! {
                feedback_item_id: report,
                author_role: "developer",
                body: "Look at this",
                is_internal: is_internal,
                created_at: now,
                updated_at: now,
            },
            "id",
        )
        .await
}

// An older version could have stored any type and any name.
async fn stored_file(
    disk: &FakeDisk,
    report: i64,
    comment: Option<i64>,
    name: &str,
    mime: &str,
) -> laravel::Result<String> {
    let now = laravel::now().timestamp();
    let path = format!("feedback-board/{report}/{name}");
    disk.put(&path, PNG.to_vec()).await?;
    let id = db::table("feedback_attachments")
        .insert_get_id(
            values! {
                feedback_item_id: report,
                feedback_comment_id: comment,
                disk: "local",
                path: path,
                original_name: name,
                mime: mime,
                size: PNG.len() as i64,
                created_at: now,
                updated_at: now,
            },
            "id",
        )
        .await?;

    Ok(format!("/feedback-board/attachments/{id}"))
}

#[laravel::test(app = create)]
async fn a_picture_opens_for_the_reporter_and_the_developers(
    app: Application,
) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;
    let [stranger, developer] = [
        User::factory().create().await?,
        User::factory().developer().create().await?,
    ];
    let report = reporter.report["id"].as_i64().unwrap();
    let file = stored_file(&disk, report, None, "photo.png", "image/png").await?;

    for user in [&reporter.user, &developer] {
        let answer = app.get(&file).acting_as(user).await;

        answer
            .assert_ok()
            .assert_header("content-type", "image/png")
            .assert_header("content-disposition", "inline; filename=\"photo.png\"")
            .assert_header("x-content-type-options", "nosniff")
            .assert_header("cache-control", "private, max-age=3600")
            .assert_header(
                "content-security-policy",
                "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            );
        assert_eq!(answer.bytes(), PNG);
    }

    app.get(&file).acting_as(&stranger).await.assert_forbidden();
    app.get(&file).await.assert_redirect_to("/login");
    app.get("/feedback-board/attachments/999999")
        .acting_as(&developer)
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test(app = create)]
async fn a_file_that_could_run_is_a_download(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;
    let report = reporter.report["id"].as_i64().unwrap();

    for (name, mime) in [
        ("logo.svg", "image/svg+xml"),
        ("invoice.pdf", "application/pdf"),
        ("photo.png", "image/jpeg"),
        ("page.png", "text/html"),
        ("page.html", "image/png"),
    ] {
        let file = stored_file(&disk, report, None, name, mime).await?;

        app.get(&file)
            .acting_as(&reporter.user)
            .await
            .assert_ok()
            .assert_download(name)
            .assert_header("x-content-type-options", "nosniff");
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn a_file_that_is_gone_is_not_found(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;
    let report = reporter.report["id"].as_i64().unwrap();
    let file = stored_file(&disk, report, None, "photo.png", "image/png").await?;
    disk.delete(&format!("feedback-board/{report}/photo.png"))
        .await?;

    app.get(&file)
        .acting_as(&reporter.user)
        .await
        .assert_not_found();

    // The application took its disk out of the configuration.
    db::table("feedback_attachments")
        .update(values! { disk: "old" })
        .await?;
    app.get(&file)
        .acting_as(&reporter.user)
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test(app = create)]
async fn the_files_of_a_note_are_for_the_developers(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let reporter = Reporter::new(&app).await?;
    let developer = User::factory().developer().create().await?;
    let report = reporter.report["id"].as_i64().unwrap();
    let [note, reply] = [comment(report, true).await?, comment(report, false).await?];
    let [of_note, of_reply] = [
        stored_file(&disk, report, Some(note), "note.png", "image/png").await?,
        stored_file(&disk, report, Some(reply), "reply.png", "image/png").await?,
    ];

    app.get(&of_note)
        .acting_as(&reporter.user)
        .await
        .assert_forbidden();
    app.get(&of_note).acting_as(&developer).await.assert_ok();
    app.get(&of_reply)
        .acting_as(&reporter.user)
        .await
        .assert_ok();
    Ok(())
}

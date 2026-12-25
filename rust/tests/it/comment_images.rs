use laravel::Application;
use laravel::http::client::Attachment;
use laravel::model::update;
use laravel::storage;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::support::pictures::PNG;
use crate::support::{REPORTS, User, comment_by, create, create_with, file_of, send_report};

fn with_two_files() -> Application {
    create_with(|settings| settings.max_files = 2)
}

fn with_many_files() -> Application {
    create_with(|settings| settings.max_files = 100)
}

fn with_small_files() -> Application {
    create_with(|settings| settings.max_kb = 1)
}

async fn add(app: &Application, user: &User, comment: i64) -> TestResponse {
    add_file(app, user, comment, PNG, "after.png").await
}

async fn add_file(
    app: &Application,
    user: &User,
    comment: i64,
    contents: &[u8],
    name: &str,
) -> TestResponse {
    app.post(format!(
        "/feedback-board/api/v1/comments/{comment}/attachments"
    ))
    .acting_as(user)
    .attach("file", Attachment::from_data(contents.to_vec(), name))
    .await
}

async fn report_of(app: &Application, user: &User) -> i64 {
    send_report(app, user).await["id"].as_i64().unwrap()
}

#[laravel::test(app = create)]
async fn an_image_is_added_as_the_report_shows_it(app: Application) -> laravel::Result<()> {
    let disk = storage::fake("local")?;
    let lena = User::factory().create().await?;
    let report = report_of(&app, &lena).await;
    let comment = comment_by(&lena, "reporter", report, false).await?;

    let answer = add(&app, &lena, comment).await;

    answer
        .assert_status(201)
        .assert_header("cache-control", "no-store, private");
    let file = &answer.json()["data"];
    let shown = app
        .get(format!("{REPORTS}/{report}"))
        .acting_as(&lena)
        .await
        .json();
    assert_eq!(shown["data"]["comments"][0]["attachments"], json!([file]));
    assert_eq!(shown["data"]["attachments"], json!([]));
    let row = json!({
        "id": file["id"],
        "feedback_item_id": report,
        "feedback_comment_id": comment,
    });
    app.assert_database_has("feedback_attachments", row).await;
    let path: Option<String> = laravel::db::table("feedback_attachments")
        .value("path")
        .await?;
    disk.assert_exists(&path.unwrap()).await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_developer_adds_images_to_their_reply_and_note(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let omar = User::factory().developer().create().await?;
    let report = report_of(&app, &User::factory().create().await?).await;

    for is_internal in [false, true] {
        let comment = comment_by(&omar, "developer", report, is_internal).await?;

        add(&app, &omar, comment).await.assert_status(201);
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn only_the_author_adds_an_image(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let lena = User::factory().create().await?;
    let mut omar = User::factory().developer().create().await?;
    let dana = User::factory().developer().create().await?;
    let report = report_of(&app, &lena).await;
    let hers = comment_by(&lena, "reporter", report, false).await?;
    let his = comment_by(&omar, "developer", report, true).await?;

    for (user, comment) in [(&omar, hers), (&lena, his), (&dana, his)] {
        add(&app, user, comment).await.assert_forbidden();
    }

    update!(omar {
        is_developer: false
    })
    .await?;
    add(&app, &omar, his).await.assert_forbidden();
    app.assert_database_count("feedback_attachments", 0).await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_comment_of_nobody_takes_no_image(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let lena = User::factory().create().await?;
    let report = report_of(&app, &lena).await;
    let comment = comment_by(&lena, "ai", report, false).await?;
    laravel::db::table("feedback_comments")
        .update(laravel::db::values! {
            author_type: None::<&str>,
            author_id: None::<&str>,
        })
        .await?;

    add(&app, &lena, comment).await.assert_forbidden();
    Ok(())
}

#[laravel::test(app = create)]
async fn a_comment_takes_images_for_half_an_hour(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    app.freeze_second();
    let lena = User::factory().create().await?;
    let report = report_of(&app, &lena).await;
    app.travel(1.hours());
    let comment = comment_by(&lena, "reporter", report, false).await?;

    app.travel(30.minutes());
    add(&app, &lena, comment).await.assert_status(201);

    app.travel(1.seconds());
    let answer = add(&app, &lena, comment).await;
    answer.assert_status(409);
    assert_eq!(
        answer.json(),
        json!({ "code": "expired", "message": "Some images could not be saved." })
    );
    app.assert_database_count("feedback_attachments", 1).await;
    Ok(())
}

#[laravel::test(app = with_two_files)]
async fn each_comment_takes_as_many_images_as_a_report(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let lena = User::factory().create().await?;
    let report = report_of(&app, &lena).await;
    let first = comment_by(&lena, "reporter", report, false).await?;
    let second = comment_by(&lena, "reporter", report, false).await?;
    file_of(report, None, "own.png").await?;
    file_of(report, None, "own.png").await?;

    add(&app, &lena, first).await.assert_status(201);
    add(&app, &lena, first).await.assert_status(201);
    let full = add(&app, &lena, first).await;
    full.assert_status(422);
    assert_eq!(
        full.json()["errors"],
        json!({ "file": ["You can attach up to 2 files."] })
    );
    add(&app, &lena, second).await.assert_status(201);
    Ok(())
}

#[laravel::test(app = with_small_files)]
async fn a_comment_takes_only_images_up_to_the_size(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    let lena = User::factory().create().await?;
    let report = report_of(&app, &lena).await;
    let comment = comment_by(&lena, "reporter", report, false).await?;

    for (contents, name) in [
        (&b"%PDF-1.4\n%%EOF"[..], "a.pdf"),
        (&[PNG, &[0; 1024]].concat(), "a.png"),
    ] {
        add_file(&app, &lena, comment, contents, name)
            .await
            .assert_invalid(&["file"]);
    }
    app.post(format!(
        "/feedback-board/api/v1/comments/{comment}/attachments"
    ))
    .acting_as(&lena)
    .json(json!({ "file": "after.png" }))
    .await
    .assert_invalid(&["file"]);
    app.post(format!(
        "/feedback-board/api/v1/comments/{comment}/attachments"
    ))
    .acting_as(&lena)
    .json(Value::Null)
    .await
    .assert_status(422);
    app.assert_database_count("feedback_attachments", 0).await;
    Ok(())
}

#[laravel::test(app = with_many_files)]
async fn files_of_reports_and_comments_have_one_limit(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    app.freeze_time();
    let lena = User::factory().create().await?;
    let report = report_of(&app, &lena).await;
    let comment = comment_by(&lena, "reporter", report, false).await?;

    for _ in 0..30 {
        add(&app, &lena, comment).await.assert_status(201);
        app.post(format!("{REPORTS}/{report}/attachments"))
            .acting_as(&lena)
            .attach("file", Attachment::from_data(PNG, "a.png"))
            .await
            .assert_status(201);
    }

    add(&app, &lena, comment).await.assert_status(429);
    Ok(())
}

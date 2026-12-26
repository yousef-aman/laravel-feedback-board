use feedback_board::FeedbackBoard;
use laravel::Application;
use laravel::testing::prelude::*;

use crate::support::{User, create, create_with, host};

const CONFIG: &str = "/feedback-board/api/v1/config";

fn with_own_texts() -> Application {
    host(FeedbackBoard::<User>::new().texts(laravel::embed!("tests/fixtures/lang"))).create()
}

fn with_other_limits() -> Application {
    create_with(|settings| {
        settings.max_files = 1;
        settings.max_kb = 1536;
        settings.extensions = [" .PDF", "png", "pdf", ""].map(str::to_owned).to_vec();
    })
}

#[laravel::test(app = create)]
async fn a_guest_is_refused(app: Application) {
    app.get(CONFIG)
        .await
        .assert_unauthorized()
        .assert_exact_json(json!({ "message": "Unauthenticated." }))
        .assert_header("cache-control", "no-store, private");
}

#[laravel::test(app = create)]
async fn a_user_without_access_has_no_document(app: Application) -> laravel::Result<()> {
    let user = User::factory().follower().create().await?;

    app.get(CONFIG)
        .acting_as(&user)
        .await
        .assert_ok()
        .assert_exact_json(json!({ "data": null }))
        .assert_header("cache-control", "no-store, private");
    Ok(())
}

#[laravel::test(app = create)]
async fn a_page_asks_in_its_own_language(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.get(format!("{CONFIG}?lang=ar"))
        .acting_as(&user)
        .await
        .assert_json_path("data.dir", "rtl")
        .assert_json_path("data.strings.submit", "إرسال البلاغ")
        .assert_json_path_where("data.urls.reports", |url: String| {
            url.contains("?locale=ar&")
        });
    app.get(CONFIG)
        .acting_as(&user)
        .await
        .assert_json_path("data.dir", "ltr")
        .assert_json_path_where("data.urls.reports", |url: String| {
            url.contains("?locale=en&")
        });
    Ok(())
}

#[laravel::test(app = create)]
async fn a_language_that_is_not_a_name_is_ignored(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    for query in [
        "lang=",
        "lang=../../ar",
        "lang[]=ar",
        &format!("lang={}", "a".repeat(36)),
    ] {
        app.get(format!("{CONFIG}?{query}"))
            .acting_as(&user)
            .await
            .assert_ok()
            .assert_json_path_where("data.urls.reports", |url: String| {
                url.contains("?locale=en&")
            });
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn the_limits_are_in_the_texts(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let texts = app.get(CONFIG).acting_as(&user).await.json()["data"]["strings"].clone();

    let texts = texts.as_object().unwrap();
    assert_eq!(texts.len(), 35);
    for (name, text) in texts {
        assert!(!text.as_str().unwrap().is_empty(), "{name} has no text");
    }
    assert_eq!(
        texts["attachments_hint"],
        "or paste a screenshot directly · Allowed: JPG, JPEG, PNG, GIF, WEBP, PDF, TXT, LOG · up to 10 MB each · Up to 10 files"
    );
    assert_eq!(texts["max_files_reached"], "You can attach up to 10 files.");
    // The browser knows the name and the size of a file.
    assert_eq!(texts["file_too_large"], ":name is larger than 10 MB.");
    assert_eq!(texts["size_kb"], ":size KB");
    Ok(())
}

#[laravel::test(app = with_other_limits)]
async fn the_settings_change_the_form(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.get(CONFIG)
        .acting_as(&user)
        .await
        .assert_json_path(
            "data.attachments",
            json!({ "max_files": 1, "max_kb": 1536, "extensions": ["pdf", "png"] }),
        )
        .assert_json_path(
            "data.strings.file_too_large",
            ":name is larger than 1.5 MB.",
        );
    Ok(())
}

#[laravel::test(app = with_own_texts)]
async fn the_application_replaces_texts(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.get(format!("{CONFIG}?lang=ar"))
        .acting_as(&user)
        .await
        .assert_json_path("data.strings.launcher", "أخبرنا بالمشكلة")
        .assert_json_path("data.strings.submit", "إرسال البلاغ");
    Ok(())
}

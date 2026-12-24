//! What the addresses in a page say about it: its language, and the user it was made for.

use laravel::Application;
use laravel::db;
use laravel::http::client::Attachment;
use laravel::testing::prelude::*;

use crate::support::{
    REPORTS, User, configure, create, create_with, report, report_address, send_report,
};

const OLD_KEY: &str = "an old key of thirty-two bytes!!";
const NEW_KEY: &str = "the new key of thirty-two bytes!";

fn with_room_for_one_file() -> Application {
    create_with(|settings| settings.max_files = 1)
}

#[laravel::test(app = with_room_for_one_file)]
async fn an_answer_is_in_the_language_of_the_page(app: Application) -> laravel::Result<()> {
    let _disk = laravel::storage::fake("local")?;
    let user = User::factory().create().await?;

    let report = app
        .post(report_address(&app, &user, "ar").await)
        .acting_as(&user)
        .json(report())
        .await;

    report.assert_status(201);
    let locale: Option<String> = db::table("feedback_items").value("meta->locale").await?;
    assert_eq!(locale.as_deref(), Some("ar"));
    let report = report.json();
    let files = report["data"]["attachments"]["url"].as_str().unwrap();
    let mut answers = Vec::new();
    for _ in 0..2 {
        let file = Attachment::from_data("It happened again.", "notes.txt");
        answers.push(app.post(files).acting_as(&user).attach("file", file).await);
    }
    answers[0].assert_status(201);
    answers[1].assert_invalid_messages(&[("file", "يمكنك إرفاق 1 ملفات كحد أقصى.")]);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_changed_address_is_refused(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let address = report_address(&app, &user, "en").await;

    for changed in [
        address.replace("locale=en", "locale=ar"),
        address.replace("locale=en&", ""),
        address.split_once("&signature=").unwrap().0.to_owned(),
        format!("{REPORTS}?locale=ar"),
    ] {
        app.post(&changed)
            .acting_as(&user)
            .json(report())
            .await
            .assert_forbidden()
            .assert_header("cache-control", "no-store, private");
    }

    app.assert_database_empty("feedback_items").await;
    Ok(())
}

/// Someone can sign in as another user in a second tab, and then send the form of the first one.
#[laravel::test(app = create)]
async fn a_page_of_someone_else_is_not_used(app: Application) -> laravel::Result<()> {
    let [first, second] = [
        User::factory().create().await?,
        User::factory().create().await?,
    ];
    let reports = report_address(&app, &first, "en").await;
    let (_, query) = reports.split_once('?').unwrap();
    let own_report = send_report(&app, &second).await;
    let files = own_report["attachments"]["url"].as_str().unwrap();

    for request in [
        app.post(&reports).json(report()),
        app.post(format!("{files}?{query}")).attach(
            "file",
            Attachment::from_data("It happened again.", "notes.txt"),
        ),
    ] {
        request
            .header("accept", "text/html")
            .acting_as(&second)
            .await
            .assert_unauthorized()
            .assert_exact_json(json!({ "message": "Unauthenticated." }));
    }

    app.assert_database_count("feedback_items", 1).await;
    app.assert_database_empty("feedback_attachments").await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_program_needs_no_page(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let report = send_report(&app, &user).await;

    let files = report["attachments"]["url"].as_str().unwrap();
    assert!(files.ends_with("/attachments"), "{files}");
    Ok(())
}

#[laravel::test]
async fn a_page_outlives_a_change_of_the_key() -> laravel::Result<()> {
    let before = configure().with_envs([("APP_KEY", OLD_KEY)]).create();
    let after = configure()
        .with_envs([("APP_KEY", NEW_KEY), ("APP_PREVIOUS_KEYS", OLD_KEY)])
        .create();
    let address = before
        .scope(async || -> laravel::Result<String> {
            let user = User::factory().state(|user, _| user.id(7)).create().await?;

            Ok(report_address(&before, &user, "ar").await)
        })
        .await?;

    after
        .scope(async || -> laravel::Result<()> {
            let user = User::factory().state(|user, _| user.id(7)).create().await?;

            let report = after.post(&address).acting_as(&user).json(report()).await;

            report.assert_status(201);
            let report = report.json();
            let files = report["data"]["attachments"]["url"].as_str().unwrap();
            let (_, signature) = files.split_once("&signature=").unwrap();
            let today = report_address(&after, &user, "ar").await;
            assert!(
                today.ends_with(signature),
                "{files} isn't signed with the new key"
            );
            Ok(())
        })
        .await
}

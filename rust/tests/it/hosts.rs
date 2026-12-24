use feedback_board::{FeedbackBoard, FeedbackUser};
use laravel::Application;
use laravel::auth::Authenticatable;
use laravel::model::create;
use laravel::testing::prelude::*;

use crate::support::{Account, Member, User, create, host, send_report};

fn with_members() -> Application {
    host(FeedbackBoard::<Member>::new()).create()
}

fn with_accounts() -> Application {
    host(FeedbackBoard::<Account>::new()).create()
}

#[laravel::test(app = create)]
async fn a_user_has_an_integer_key(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    sends_and_follows_a_report(&app, &user, &user.id.to_string()).await;
    Ok(())
}

#[laravel::test(app = with_members)]
async fn a_user_has_a_uuid(app: Application) -> laravel::Result<()> {
    let member = create!(Member {
        email: "member@app.test",
        password: "password"
    })
    .await?;

    sends_and_follows_a_report(&app, &member, &member.id.to_string()).await;
    Ok(())
}

#[laravel::test(app = with_accounts)]
async fn a_user_has_a_text_as_key(app: Application) -> laravel::Result<()> {
    let account = create!(Account {
        code: "RUH-01",
        email: "ruh@app.test",
        password: "password"
    })
    .await?;

    sends_and_follows_a_report(&app, &account, "RUH-01").await;
    Ok(())
}

#[laravel::test(app = with_accounts)]
async fn a_key_can_have_255_characters(app: Application) -> laravel::Result<()> {
    let code = "c".repeat(255);
    let account = create!(Account {
        code: &code,
        email: "long@app.test",
        password: "password"
    })
    .await?;

    sends_and_follows_a_report(&app, &account, &code).await;
    Ok(())
}

async fn sends_and_follows_a_report<U: FeedbackUser + Authenticatable>(
    app: &Application,
    user: &U,
    key: &str,
) {
    let button = app
        .get("/feedback-board/api/v1/config")
        .acting_as(user)
        .await
        .json();
    let report = app
        .post(button["data"]["urls"]["reports"].as_str().unwrap())
        .acting_as(user)
        .json(json!({ "type": "bug", "title": "The button is gone" }))
        .await;

    report.assert_status(201);
    app.assert_database_has(
        "feedback_items",
        json!({ "reporter_type": "user", "reporter_id": key }),
    )
    .await;
    app.assert_database_has(
        "feedback_activities",
        json!({ "actor_type": "user", "actor_id": key }),
    )
    .await;

    app.post(
        report.json()["data"]["attachments"]["url"]
            .as_str()
            .unwrap(),
    )
    .acting_as(user)
    .await
    .assert_invalid(&["file"]);
}

#[laravel::test(app = create)]
async fn a_user_of_another_type_is_a_guest(app: Application) -> laravel::Result<()> {
    let member = create!(Member {
        email: "member@app.test",
        password: "password"
    })
    .await?;

    app.get("/page")
        .acting_as(&member)
        .await
        .assert_ok()
        .assert_dont_see("feedback-board");
    for path in ["config", "reports"] {
        app.get(format!("/feedback-board/api/v1/{path}"))
            .acting_as(&member)
            .await
            .assert_unauthorized()
            .assert_exact_json(json!({ "message": "Unauthenticated." }));
    }
    app.get("/feedback-board/feedback")
        .acting_as(&member)
        .await
        .assert_redirect_to("/login");
    Ok(())
}

#[laravel::test(app = create)]
async fn an_application_forgets_a_reporter_and_deletes_a_report(
    app: Application,
) -> laravel::Result<()> {
    let lena = User::factory().create().await?;
    let id = send_report(&app, &lena).await["id"].as_i64().unwrap();

    app.command(&format!(
        "feedback-board:forget-reporter {} --force",
        lena.id
    ))
    .await
    .assert_successful()
    .assert_error_output_contains(&format!("Removed user {} from 1 report.", lena.id));
    app.command("feedback-board:release-replies")
        .await
        .assert_successful();

    assert_eq!(feedback_board::forget_reporter(lena.id).await?, 0);
    assert!(feedback_board::delete_report(id).await?);
    app.assert_database_count("feedback_items", 0).await;
    Ok(())
}

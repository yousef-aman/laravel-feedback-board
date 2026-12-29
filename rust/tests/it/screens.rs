use feedback_board::{board_screen, button, reports_screen};
use laravel::Application;
use laravel::inertia::{self, AssertablePage, props};
use laravel::prelude::*;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::support::{User, configure, document};

fn with_a_page() -> Application {
    configure()
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.get("/support", support);
            });
        })
        .create()
}

async fn support(request: Request) -> laravel::Result<impl IntoResponse> {
    Ok(inertia::render(
        "Dashboard",
        props! {
            feedbackBoard => button(&request).await?,
            reports => reports_screen(&request).await?,
            board => board_screen(&request).await?,
        },
    ))
}

async fn page_for(app: &Application, user: Option<&User>) -> AssertablePage {
    let request = app.get("/support");

    match user {
        Some(user) => request.acting_as(user).await,
        None => request.await,
    }
    .assert_ok()
    .assert_inertia()
}

#[laravel::test(app = with_a_page)]
async fn a_page_of_the_application_has_the_same_documents(app: Application) -> laravel::Result<()> {
    let developer = User::factory().developer().create().await?;

    let page = page_for(&app, Some(&developer)).await;

    let button = app
        .get("/feedback-board/api/v1/config")
        .acting_as(&developer)
        .await
        .json();
    let mut shared = page.prop("feedbackBoard").unwrap().clone();
    // Only the button of a page knows a route.
    let address = shared["urls"]["reports"].as_str().unwrap();
    let (address, _) = address.split_once("&route=").unwrap();
    shared["urls"]["reports"] = address.into();
    assert_eq!(shared, button["data"]);
    for (screen, address) in [
        ("reports", "/feedback-board/feedback"),
        ("board", "/feedback-board/feedback/board"),
    ] {
        let own = app.get(address).acting_as(&developer).await.text();
        assert_eq!(
            page.prop(&format!("{screen}.config")),
            document(&own).as_ref()
        );

        let script = page.prop(&format!("{screen}.script")).unwrap();
        let script = script.as_str().unwrap();
        assert!(script.contains("/screens.js?id="), "{script}");
        app.get(script).await.assert_ok();

        let editor = page.prop(&format!("{screen}.config.editor")).unwrap();
        assert_eq!(editor, &shared["editor"]);
    }
    let script = shared["editor"]["url"].as_str().unwrap();
    assert!(script.contains("/editor.js?id="), "{script}");
    app.get(script).await.assert_ok();
    Ok(())
}

#[laravel::test(app = with_a_page)]
async fn a_page_has_no_document_that_its_reader_may_not_see(
    app: Application,
) -> laravel::Result<()> {
    let reporter = User::factory().create().await?;
    let follower = User::factory().follower().create().await?;

    for (reader, expected) in [
        (None, [false, false, false]),
        (Some(&follower), [false, false, false]),
        (Some(&reporter), [true, true, false]),
    ] {
        let page = page_for(&app, reader).await;

        let is_there = ["feedbackBoard", "reports.config", "board.config"]
            .map(|document| page.prop(document) != Some(&Value::Null));
        assert_eq!(is_there, expected);
    }
    Ok(())
}

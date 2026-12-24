use feedback_board::FeedbackBoard;
use laravel::Application;
use laravel::testing::prelude::*;

use crate::support::{User, create, document, host};

const ELEMENT: &str = "<feedback-board-button";

fn in_esperanto() -> Application {
    host(FeedbackBoard::<User>::new().texts(laravel::embed!("tests/fixtures/lang")))
        .with_envs([("APP_LOCALE", "eo")])
        .create()
}

#[laravel::test(app = create)]
async fn a_reporter_finds_the_button_on_the_page(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let page = app.get("/page").acting_as(&user).await;

    page.assert_see_html(ELEMENT)
        .assert_see_html("data-form=\"http://localhost/vendor/feedback-board/form.js?id=")
        .assert_see_html("data-config=\"http://localhost/feedback-board/api/v1/config?lang=en\"")
        .assert_see_html(
            "<script type=\"module\" src=\"http://localhost/vendor/feedback-board/button.js?id=",
        );
    assert_eq!(document(&page.text()).unwrap()["access"], "form");
    Ok(())
}

#[laravel::test(app = create)]
async fn nobody_else_finds_a_button(app: Application) -> laravel::Result<()> {
    let user = User::factory().follower().create().await?;

    for page in [
        app.get("/page").await,
        app.get("/page").acting_as(&user).await,
    ] {
        page.assert_ok()
            .assert_see("Acme")
            .assert_dont_see_html(ELEMENT)
            .assert_dont_see_html("button.js");
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn an_inertia_page_has_a_button_before_anyone_signs_in(
    app: Application,
) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let before = app.get("/inertia").await;
    before
        .assert_see_html(ELEMENT)
        .assert_see_html("data-config=\"http://localhost/feedback-board/api/v1/config?lang=en\"")
        .assert_dont_see_html("<script type=\"application/json\">{\"v\":1");
    let after = app.get("/inertia").acting_as(&user).await;
    after.assert_see_html("\"access\":\"form\"");
    Ok(())
}

#[laravel::test(app = in_esperanto)]
async fn a_text_can_not_end_the_document(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let page = app.get("/page").acting_as(&user).await;

    page.assert_dont_see_html("<script>alert(1)");
    assert_eq!(
        document(&page.text()).unwrap()["strings"]["heading"],
        "</script><script>alert(1)</script><!--"
    );
    Ok(())
}

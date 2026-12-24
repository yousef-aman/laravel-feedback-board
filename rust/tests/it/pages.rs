#[cfg(feature = "mcp")]
use feedback_board::{McpOutcomes, McpSettings};
use feedback_board::{Settings, Theme, pages};
use laravel::Application;
use laravel::http::Next;
use laravel::prelude::*;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;

use crate::support::{User, configure, create, create_with, document, send_report};

const REPORTS: &str = "/feedback-board/feedback";
const BOARD: &str = "/feedback-board/feedback/board";

fn in_arabic() -> Application {
    configure().with_envs([("APP_LOCALE", "ar")]).create()
}

fn with_a_dangerous_name() -> Application {
    configure()
        .with_envs([("APP_NAME", "</script><script>alert(1)</script>")])
        .create()
}

#[laravel::http::middleware]
async fn use_a_nonce(request: Request, next: Next) -> laravel::http::Response {
    laravel::view::use_csp_nonce("r4nd0m");
    next.run(request).await
}

fn with_a_nonce() -> Application {
    configure()
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.prepend(use_a_nonce);
            });
        })
        .create()
}

fn with_links() -> Application {
    configure()
        .with_config(|config, _| {
            config.section_mut::<Settings>().route_prefix = "help".to_owned();
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.get("/links", links);
            });
        })
        .create()
}

async fn links() -> laravel::Result<impl IntoResponse> {
    Ok(view(
        "links",
        data! {
            "reports" => route!(pages::reports)?,
            "report" => route!(pages::reports, [("report", 15)])?,
            "board" => route!(pages::board)?,
        },
    ))
}

#[laravel::test(app = create)]
async fn a_reporter_opens_their_reports(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let page = app.get(REPORTS).acting_as(&user).await;

    page.assert_ok()
        .assert_header("cache-control", "no-store, private")
        .assert_see_html("<html lang=\"en\" dir=\"ltr\">")
        .assert_see_html("<title>My reports</title>")
        .assert_see_html("<feedback-board-reports class=\"fb-scope\" standalone>")
        .assert_see_html("/vendor/feedback-board/screens.js?id=");
    let document = document(&page.text()).unwrap();
    assert_eq!(document["form"]["access"], "form");
    assert_eq!(
        document["app"],
        json!({ "name": "Acme", "url": "http://localhost" })
    );
    assert_eq!(
        document["api"]["url"],
        "http://localhost/feedback-board/api/v1"
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn a_user_who_may_not_report_any_more_still_follows_their_reports(
    app: Application,
) -> laravel::Result<()> {
    let mut user = User::factory().create().await?;
    send_report(&app, &user).await;
    laravel::model::update!(user { can_report: false }).await?;

    let page = app.get(REPORTS).acting_as(&user).await;

    page.assert_ok();
    assert_eq!(document(&page.text()).unwrap()["form"], json!(null));
    Ok(())
}

#[laravel::test(app = create)]
async fn a_user_without_access_has_no_page(app: Application) -> laravel::Result<()> {
    let user = User::factory().follower().create().await?;

    app.get(REPORTS).acting_as(&user).await.assert_forbidden();
    app.get(BOARD).acting_as(&user).await.assert_forbidden();
    Ok(())
}

#[laravel::test(app = create)]
async fn a_guest_signs_in_first(app: Application) {
    app.get(REPORTS).await.assert_redirect_to("/login");
    app.get(BOARD).await.assert_redirect_to("/login");
}

#[laravel::test(app = create)]
async fn the_board_is_for_developers(app: Application) -> laravel::Result<()> {
    let [developer, reporter] = [
        User::factory().developer().create().await?,
        User::factory().create().await?,
    ];

    let page = app.get(BOARD).acting_as(&developer).await;

    page.assert_ok()
        .assert_header("cache-control", "no-store, private")
        .assert_see_html("<feedback-board-kanban class=\"fb-scope\" standalone>");
    assert_eq!(document(&page.text()).unwrap()["agents"], json!(null));
    app.get(BOARD).acting_as(&reporter).await.assert_forbidden();
    Ok(())
}

#[laravel::test(app = in_arabic)]
async fn a_page_has_the_direction_of_its_language(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let page = app.get(REPORTS).acting_as(&user).await;

    page.assert_see_html("<html lang=\"ar\" dir=\"rtl\">");
    let document = document(&page.text()).unwrap();
    assert_eq!(document["locale"], "ar");
    assert_eq!(document["form"]["dir"], "rtl");
    Ok(())
}

#[laravel::test]
async fn the_theme_sets_the_colours_of_the_page() -> laravel::Result<()> {
    for (theme, scheme, name) in [
        (Theme::Class, "light", "class"),
        (Theme::Light, "light", "light"),
        (Theme::Dark, "dark", "dark"),
        (Theme::System, "light dark", "system"),
    ] {
        let app = create_with(move |settings| settings.theme = theme);

        let page = page_of_a_developer(&app, REPORTS).await?;

        page.assert_see_html(&format!(
            "<meta name=\"color-scheme\" content=\"{scheme}\">"
        ))
        .assert_see_html(&format!("data-fb-theme=\"{name}\""));
    }
    Ok(())
}

#[laravel::test(app = with_a_dangerous_name)]
async fn a_name_can_not_end_the_document_of_a_page(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let page = app.get(REPORTS).acting_as(&user).await;

    page.assert_ok().assert_dont_see_html("<script>alert(1)");
    assert_eq!(
        document(&page.text()).unwrap()["app"]["name"],
        "</script><script>alert(1)</script>"
    );
    Ok(())
}

#[laravel::test(app = with_a_nonce)]
async fn a_strict_policy_lets_the_page_load_its_files(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let page = app.get(REPORTS).acting_as(&user).await;

    assert_eq!(page.text().matches("nonce=\"r4nd0m\"").count(), 2);
    Ok(())
}

#[cfg(feature = "mcp")]
#[laravel::test]
async fn a_developer_gives_a_key_as_much_as_the_settings_allow() -> laravel::Result<()> {
    for (outcomes, levels) in [
        (McpOutcomes::Off, json!(["notes"])),
        (McpOutcomes::Drafts, json!(["notes", "drafts"])),
        (McpOutcomes::Send, json!(["notes", "drafts", "send"])),
    ] {
        let app = configure()
            .with_config(move |config, _| {
                *config.section_mut::<McpSettings>() = McpSettings {
                    enabled: true,
                    outcomes,
                };
            })
            .create();

        let page = page_of_a_developer(&app, BOARD).await?;

        assert_eq!(
            document(&page.text()).unwrap()["agents"],
            json!({ "levels": levels })
        );
    }
    Ok(())
}

#[laravel::test]
async fn a_reply_carries_the_images_that_a_report_accepts() -> laravel::Result<()> {
    for (allowed, images) in [
        (&["PDF", "PNG", "webp", "txt"][..], json!(["png", "webp"])),
        (&["pdf"], json!(null)),
    ] {
        let app = create_with(move |settings| {
            settings.extensions = allowed.iter().map(ToString::to_string).collect();
        });

        let page = page_of_a_developer(&app, REPORTS).await?;

        let accepted = document(&page.text()).unwrap()["images"]["extensions"].clone();
        assert_eq!(accepted, images);
    }
    Ok(())
}

async fn page_of_a_developer(app: &Application, path: &str) -> laravel::Result<TestResponse> {
    app.scope(async || {
        let developer = User::factory().developer().create().await?;

        Ok(app.get(path).acting_as(&developer).await)
    })
    .await
}

#[laravel::test(app = with_links)]
async fn an_application_links_to_both_pages(app: Application) -> laravel::Result<()> {
    let page = app.get("/links").await.assert_ok().text();

    for link in [
        "http://localhost/help/feedback",
        "http://localhost/help/feedback?report=15",
        "http://localhost/help/feedback/board",
    ] {
        let times = page.matches(&format!("\"{link}\"")).count();
        assert_eq!(times, 2, "{link}\n{page}");
    }
    Ok(())
}

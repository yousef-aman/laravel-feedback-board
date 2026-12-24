mod contract;
pub mod pictures;
mod scenario;
mod users;

use std::env;

use feedback_board::{FeedbackBoard, FeedbackUser, Settings};
use laravel::Application;
use laravel::auth::UserProvider;
use laravel::foundation::ApplicationBuilder;
use laravel::inertia::{self, RootPage};
use laravel::model;
use laravel::prelude::*;
use laravel::testing::MakesHttpRequests;
use laravel::view::Html;
use serde_json::{Value, json};

pub use contract::{assert_recorded, recording};
pub use scenario::Scenario;
pub use users::{Account, Member, User};

/// Where the API takes a report from a program that has no page.
pub const REPORTS: &str = "/feedback-board/api/v1/reports";

laravel::db::migrations!(fn migrations = "tests/host/database/migrations");

/// The application of most tests.
pub fn create() -> Application {
    configure().create()
}

pub fn configure() -> ApplicationBuilder {
    host(FeedbackBoard::<User>::new())
}

/// An application with other settings of the package.
pub fn create_with(change: impl FnOnce(&mut Settings) + 'static) -> Application {
    configure()
        .with_config(|config, _| change(config.section_mut::<Settings>()))
        .create()
}

/// The application of the recorded answers. Fill it with a [`Scenario`].
pub fn create_recorded() -> Application {
    configure()
        .with_envs([
            ("APP_URL", "https://app.test"),
            ("FEEDBACK_BOARD_MCP", "true"),
            ("FEEDBACK_BOARD_MCP_OUTCOMES", "send"),
        ])
        .with_config(|config, _| {
            let settings = config.section_mut::<Settings>();
            settings.max_files = 5;
            settings.max_kb = 1024;
        })
        .create()
}

/// An application around the package, with a guard for its users and two pages with the button.
pub fn host<U>(package: FeedbackBoard<U>) -> ApplicationBuilder
where
    U: FeedbackUser,
    model::Users<U>: UserProvider<User = U>,
{
    // The same tests run on MySQL and PostgreSQL with the address of an empty database.
    let database = env::var("TEST_DATABASE_URL").unwrap_or_else(|_| "sqlite::memory:".to_owned());

    Application::configure()
        .for_testing(concat!(env!("CARGO_MANIFEST_DIR"), "/tests/host"))
        .with_envs([("DATABASE_URL", database.as_str()), ("APP_NAME", "Acme")])
        .refresh_database()
        .with_providers(|providers| {
            providers.add(package);
        })
        .with_migrations(migrations())
        .with_auth(|auth, _| {
            auth.session::<model::Users<U>>();
            auth.discover(env!("CARGO_CRATE_NAME"));
        })
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.append(inertia::middleware(HandleInertiaRequests));
            });
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.get("/login", login);
                route.get("/page", async || view("page", data! {}));
                route.inertia("/inertia", "Dashboard");
            });
        })
}

/// The least that a report needs.
pub fn report() -> Value {
    json!({ "type": "bug", "title": "The button is gone" })
}

/// Sends a report, and returns what the answer says about it.
pub async fn send_report(app: &Application, user: &User) -> Value {
    let answer = app.post(REPORTS).acting_as(user).json(report()).await;
    answer.assert_status(201);

    answer.json()["data"].clone()
}

/// The address that a page in a language sends its reports to.
pub async fn report_address(app: &Application, user: &User, language: &str) -> String {
    let button = app
        .get(format!("/feedback-board/api/v1/config?lang={language}"))
        .acting_as(user)
        .await;

    button.json()["data"]["urls"]["reports"]
        .as_str()
        .unwrap()
        .to_owned()
}

/// The document that a page gives to its screen or its button.
pub fn document(page: &str) -> Option<Value> {
    let (_, rest) = page.split_once("<script type=\"application/json\">")?;
    let (document, _) = rest.split_once("</script>")?;

    Some(serde_json::from_str(document).unwrap())
}

#[laravel::auth::page(login)]
async fn login() -> &'static str {
    "Log in"
}

struct HandleInertiaRequests;

impl inertia::Middleware for HandleInertiaRequests {
    fn root_view(&self, page: &RootPage<'_>) -> laravel::Result<Html> {
        page.view("inertia").render()
    }
}

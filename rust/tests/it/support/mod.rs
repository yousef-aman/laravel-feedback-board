mod contract;
pub mod pictures;
mod rows;
mod scenario;
mod statements;
mod users;

use std::env;

use feedback_board::{FeedbackBoard, FeedbackUser, Settings};
use laravel::Application;
use laravel::auth::UserProvider;
use laravel::config::filesystems::{Filesystems, LocalDisk};
use laravel::foundation::ApplicationBuilder;
use laravel::inertia::{self, RootPage};
use laravel::model;
use laravel::prelude::*;
use laravel::testing::MakesHttpRequests;
use laravel::view::Html;
use serde_json::{Value, json};

#[cfg(feature = "mcp")]
pub use contract::differences;
pub use contract::{assert_recorded, recording};
pub use rows::{comment_by, file_of, file_with, time_of};
pub use scenario::Scenario;
pub use statements::{Statements, assert_locks_a_report};
pub use users::{Account, Member, User};

// The address without a signed query, as a program without a page sends to it.
pub const REPORTS: &str = "/feedback-board/api/v1/reports";

// A build without the server does not start with agents.
const WITH_SERVER: &str = if cfg!(feature = "mcp") {
    "true"
} else {
    "false"
};

laravel::db::migrations!(fn migrations = "tests/host/database/migrations");

pub fn create() -> Application {
    configure().create()
}

pub fn configure() -> ApplicationBuilder {
    host(FeedbackBoard::<User>::new())
}

pub fn create_with(change: impl FnOnce(&mut Settings) + 'static) -> Application {
    configure()
        .with_config(|config, _| change(config.section_mut::<Settings>()))
        .create()
}

// A file is no directory, so nothing can be written there.
pub fn with_a_broken_disk() -> Application {
    configure()
        .with_config(|config, _| {
            let disk = LocalDisk::new(concat!(env!("CARGO_MANIFEST_DIR"), "/Cargo.toml"));
            config.section_mut::<Filesystems>().add_disk("local", disk);
        })
        .create()
}

// `outcomes` is the most that a key may do.
pub fn with_agents(outcomes: &str) -> ApplicationBuilder {
    configure().with_envs([
        ("FEEDBACK_BOARD_MCP", WITH_SERVER),
        ("FEEDBACK_BOARD_MCP_OUTCOMES", outcomes),
    ])
}

pub fn without_agents() -> Application {
    with_agents("send")
        .with_envs([("FEEDBACK_BOARD_MCP", "false")])
        .create()
}

// The settings are those of the recordings.
pub fn create_recorded() -> Application {
    configure()
        .with_envs([
            ("APP_URL", "https://app.test"),
            ("FEEDBACK_BOARD_MCP", WITH_SERVER),
            ("FEEDBACK_BOARD_MCP_OUTCOMES", "send"),
        ])
        .with_config(|config, _| {
            let settings = config.section_mut::<Settings>();
            settings.max_files = 5;
            settings.max_kb = 1024;
        })
        .create()
}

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

pub fn report() -> Value {
    json!({ "type": "bug", "title": "The button is gone" })
}

pub async fn send_report(app: &Application, user: &User) -> Value {
    let answer = app.post(REPORTS).acting_as(user).json(report()).await;
    answer.assert_status(201);

    answer.json()["data"].clone()
}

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

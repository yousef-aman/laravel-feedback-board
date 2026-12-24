mod contract;
mod scenario;
mod users;

use std::env;

use feedback_board::{FeedbackBoard, FeedbackUser, Settings};
use laravel::Application;
use laravel::auth::UserProvider;
use laravel::foundation::ApplicationBuilder;
use laravel::model;

pub use scenario::Scenario;
pub use users::{Account, Member, User};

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

/// An application around the package, with a guard for its users.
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
        })
}

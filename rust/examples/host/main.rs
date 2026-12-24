//! A small application with the feedback board.
//!
//! `cargo run --example host` serves it at <http://127.0.0.1:8000>. `SERVER_PORT` chooses another
//! port, and `APP_LOCALE=ar` another language. The data stays in `target/example`, and mail is only
//! written to the terminal. With `--features mcp`, a developer can connect a coding agent.
//!
//! An application of yours needs four things of it: `FeedbackUser` in `user.rs`, the provider in
//! `configure`, `{{ feedback_board() }}` in the layout, and a login page that Laravel knows.

mod user;

use std::fs;
use std::process::ExitCode;

use feedback_board::FeedbackBoard;
use laravel::Application;
use laravel::auth::{Auth, Authenticate};
use laravel::config::filesystems::{Filesystems, LocalDisk};
use laravel::foundation::ApplicationBuilder;
use laravel::prelude::*;
use laravel::{db, lang, model};

use crate::user::User;

const BASE_PATH: &str = concat!(env!("CARGO_MANIFEST_DIR"), "/examples/host");
const AGENTS: &str = if cfg!(feature = "mcp") {
    "true"
} else {
    "false"
};
const DATA: &str = concat!(env!("CARGO_MANIFEST_DIR"), "/target/example");

db::migrations!(fn migrations = "examples/host/database/migrations");

fn main() -> ExitCode {
    configure().run()
}

fn configure() -> ApplicationBuilder {
    Application::configure()
        .with_envs([
            ("APP_BASE_PATH", BASE_PATH),
            ("APP_ENV", "local"),
            ("APP_KEY", "a key that only the example uses"),
            ("APP_NAME", "Acme"),
            (
                "DATABASE_URL",
                &format!("sqlite://{DATA}/database.sqlite?mode=rwc"),
            ),
            ("FEEDBACK_BOARD_DEVELOPER_EMAIL", user::DEVELOPER),
            ("FEEDBACK_BOARD_MCP", AGENTS),
            ("FEEDBACK_BOARD_MCP_OUTCOMES", "drafts"),
            ("MAIL_MAILER", "log"),
        ])
        .with_config(|config, _| {
            let files = LocalDisk::new(format!("{DATA}/files"));
            config.section_mut::<Filesystems>().add_disk("local", files);
        })
        .with_providers(|providers| {
            providers.add(FeedbackBoard::<User>::new());
        })
        .with_migrations(migrations())
        .with_auth(|auth, _| {
            auth.session::<model::Users<User>>();
            auth.discover(env!("CARGO_CRATE_NAME"));
        })
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.get("/", home).middleware(Authenticate);
                route.get("/login", accounts);
                route.post("/login/{user}", login);
                route.post("/logout", logout);
            });
        })
        .booted(async |_| {
            fs::create_dir_all(DATA)?;
            db::migrate().await?;

            user::create_accounts().await
        })
}

async fn home(auth: Auth<User>) -> laravel::Result<impl IntoResponse> {
    Ok(view(
        "home",
        data! { "locale" => lang::locale(), "user" => auth.user().await? },
    ))
}

#[laravel::auth::page(login)]
async fn accounts() -> laravel::Result<impl IntoResponse> {
    Ok(view(
        "login",
        data! { "locale" => lang::locale(), "users" => User::all().await? },
    ))
}

// Only an example may sign anyone in with one click.
async fn login(user: User, auth: Auth<User>) -> laravel::Result<Redirect> {
    auth.login(&user).await?;

    Ok(Redirect::intended(home, ()))
}

async fn logout(auth: Auth<User>) -> laravel::Result<Redirect> {
    auth.logout().await?;

    Ok(Redirect::to("/login"))
}

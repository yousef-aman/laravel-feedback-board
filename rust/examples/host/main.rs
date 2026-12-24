//! A small application with the feedback board.
//!
//! `cargo run --example host` prepares a database and serves the application at
//! <http://127.0.0.1:8000>. `SERVER_PORT` chooses another port, and `APP_LOCALE=ar` another
//! language. The data stays next to the program, in the `target` directory.

mod user;

use std::path::PathBuf;
use std::process::{Command, ExitCode};
use std::{env, fs, io};

use feedback_board::FeedbackBoard;
use laravel::Application;
use laravel::auth::{Auth, Authenticate};
use laravel::config::filesystems::{Filesystems, LocalDisk};
use laravel::foundation::ApplicationBuilder;
use laravel::prelude::*;
use laravel::{lang, model};

use crate::user::User;

const BASE_PATH: &str = concat!(env!("CARGO_MANIFEST_DIR"), "/examples/host");

laravel::db::migrations!(fn migrations = "examples/host/database/migrations");

fn main() -> ExitCode {
    match start() {
        Ok(code) => code,
        Err(error) => {
            eprintln!("The example can't keep its data next to its program: {error}");

            ExitCode::FAILURE
        }
    }
}

fn start() -> io::Result<ExitCode> {
    let program = env::current_exe()?;
    let data = program.with_extension("data");
    fs::create_dir_all(&data)?;

    // Without a command the program serves, and then the tables have to be there.
    if env::args_os().len() == 1 {
        let prepared = Command::new(program).args(["migrate", "--seed"]).status()?;
        if !prepared.success() {
            return Ok(ExitCode::FAILURE);
        }
    }

    Ok(configure(data).run())
}

fn configure(data: PathBuf) -> ApplicationBuilder {
    let database = format!(
        "sqlite://{}?mode=rwc",
        data.join("database.sqlite").display()
    );

    Application::configure()
        .with_envs([
            ("APP_BASE_PATH", BASE_PATH),
            ("APP_ENV", "local"),
            ("APP_KEY", "a key that only the example uses"),
            ("APP_NAME", "Acme"),
            ("DATABASE_URL", &database),
        ])
        .with_config(move |config, _| {
            let files = LocalDisk::new(data.join("files"));
            config.section_mut::<Filesystems>().add_disk("local", files);
        })
        .with_providers(|providers| {
            providers.add(FeedbackBoard::<User>::new());
        })
        .with_migrations(migrations())
        .with_seeders(|seeders, _| {
            seeders.discover(env!("CARGO_CRATE_NAME"));
        })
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

/// Signs anyone in with one click, which only an example may do.
async fn login(user: User, auth: Auth<User>) -> laravel::Result<Redirect> {
    auth.login(&user).await?;

    Ok(Redirect::intended(home, ()))
}

async fn logout(auth: Auth<User>) -> laravel::Result<Redirect> {
    auth.logout().await?;

    Ok(Redirect::to("/login"))
}

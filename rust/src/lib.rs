//! A feedback board for Laravel for Rust: users send reports with screenshots, and developers answer
//! them on a board.
//!
//! An application implements [`FeedbackUser`] for its users, adds [`FeedbackBoard`] to its providers,
//! and prints the button in its layout with `{{ feedback_board() }}`. The
//! [guide](https://github.com/yousef-aman/laravel-feedback-board/blob/main/rust/README.md) shows
//! each step.
//!
//! - [`pages`] are "My reports" and the board, for links to them.
//! - [`Settings`] is what an application can change, and [`set_theme`] what one request can.
//! - [`reports_screen`] and [`board_screen`] show the same two in a page of the application, and
//!   [`button`] is for Inertia.
//! - Events such as [`FeedbackStatusChanged`] tell the application what happens. They are heard once
//!   the change is saved.
//! - [`notify_developers`](FeedbackBoard::notify_developers) chooses who hears by mail about a new
//!   report.
//! - The feature `mcp` has the server that a developer's coding agent connects to. [`McpSettings`]
//!   turn it on.
//! - [`forget_reporter`] removes a person from the reports they sent, and [`delete_report`] deletes
//!   a report.

mod actions;
mod checks;
mod commands;
mod connection;
mod context;
mod current_user;
mod deployed;
mod directory;
mod documents;
mod events;
#[cfg(test)]
mod factories;
mod files;
mod http;
mod inline_images;
mod json;
mod launcher;
mod locale;
mod mail;
#[cfg(feature = "mcp")]
mod mcp;
mod models;
mod names;
pub mod pages;
mod person;
mod plain_text;
mod provider;
mod screens;
mod settings;
mod signed_query;
mod team;
mod texts;
mod theme;
mod time;

#[cfg(test)]
extern crate self as feedback_board;
#[cfg(test)]
#[path = "../tests/it/support/mod.rs"]
#[allow(
    dead_code,
    unused_imports,
    reason = "the integration tests use the rest"
)]
mod support;

pub use actions::{delete_report, forget_reporter};
pub use events::{FeedbackCreated, FeedbackReopened, FeedbackReplied, FeedbackStatusChanged};
pub use models::Status;
pub use person::{FeedbackUser, IntoText, Person};
pub use provider::FeedbackBoard;
pub use screens::{Screen, board_screen, button, reports_screen};
pub use settings::{McpOutcomes, McpSettings, Settings, Theme};
pub use theme::set_theme;

const NAMESPACE: &str = "feedback-board";

laravel::db::migrations!(fn migrations = "database/migrations");

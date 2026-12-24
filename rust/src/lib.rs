//! A feedback board for Laravel for Rust: users send reports with screenshots, and developers answer
//! them on a board.
//!
//! An application implements [`FeedbackUser`] for its users and adds [`FeedbackBoard`] to its
//! providers.

#[cfg_attr(not(test), expect(dead_code, reason = "no route calls them yet"))]
mod actions;
mod commands;
mod connection;
mod context;
mod current_user;
mod directory;
mod documents;
mod events;
#[cfg(test)]
mod factories;
mod files;
mod http;
mod json;
mod launcher;
mod locale;
#[cfg(feature = "mcp")]
mod mcp;
#[allow(unused_imports, reason = "the board and the agents use the rest")]
mod models;
mod names;
pub mod pages;
mod person;
mod provider;
mod screens;
mod settings;
mod signed_query;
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

pub use events::{FeedbackCreated, FeedbackReopened, FeedbackReplied, FeedbackStatusChanged};
pub use models::Status;
pub use person::{FeedbackUser, IntoEmail, Person};
pub use provider::FeedbackBoard;
pub use screens::{Screen, board_screen, button, reports_screen};
pub use settings::{McpOutcomes, McpSettings, Settings, Theme};
pub use theme::set_theme;

const NAMESPACE: &str = "feedback-board";

laravel::db::migrations!(fn migrations = "database/migrations");

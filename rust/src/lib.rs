//! A feedback board for Laravel for Rust: users send reports with screenshots, and developers answer
//! them on a board.
//!
//! An application implements [`FeedbackUser`] for its users and adds [`FeedbackBoard`] to its
//! providers.

mod context;
mod current_user;
mod directory;
mod documents;
mod files;
mod http;
mod launcher;
mod locale;
#[allow(unused_imports, reason = "the board and the agents use the rest")]
mod models;
pub mod pages;
mod person;
mod provider;
mod screens;
mod settings;
mod signed_query;
mod texts;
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

pub use person::{FeedbackUser, Person};
pub use provider::FeedbackBoard;
pub use screens::{Screen, board_screen, button, reports_screen};
pub use settings::{McpOutcomes, McpSettings, Settings, Theme};

const NAMESPACE: &str = "feedback-board";

laravel::db::migrations!(fn migrations = "database/migrations");

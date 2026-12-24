mod context;
mod current_user;
mod directory;
mod documents;
mod files;
mod http;
mod launcher;
mod locale;
mod models;
mod person;
mod provider;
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
pub use settings::{McpOutcomes, McpSettings, Settings, Theme};

/// The name of the package's views and assets in the application.
const NAMESPACE: &str = "feedback-board";

laravel::db::migrations!(fn migrations = "database/migrations");

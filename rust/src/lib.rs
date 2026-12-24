mod context;
mod current_user;
mod directory;
mod files;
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

laravel::db::migrations!(fn migrations = "database/migrations");

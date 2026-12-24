use laravel::Enum;
use laravel::model::model;
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};

/// A reply that the reporter reads too, or a note that only developers see.
#[model]
pub struct FeedbackComment {
    pub id: i64,
    pub feedback_item_id: i64,
    pub author_type: Option<String>,
    pub author_id: Option<String>,
    #[default]
    pub author_role: AuthorRole,
    pub body: String,
    #[default]
    pub is_internal: bool,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum AuthorRole {
    Reporter,
    Developer,
    Ai,
}

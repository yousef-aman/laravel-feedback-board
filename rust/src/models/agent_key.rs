use laravel::Enum;
use laravel::model::model;
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};

/// A developer's key for a coding agent. Only its hash is stored.
#[model]
pub struct FeedbackAgentKey {
    pub id: i64,
    pub owner_type: String,
    pub owner_id: String,
    pub name: String,
    #[default]
    pub level: AgentLevel,
    #[serde(skip)]
    pub key_hash: String,
    pub last_used_at: Option<Timestamp>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}

/// What an agent may do with its key, from the least to the most.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum AgentLevel {
    Notes,
    Drafts,
    Send,
}

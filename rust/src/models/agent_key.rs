use laravel::Enum;
use laravel::db::Condition;
use laravel::model::model;
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};

use crate::current_user::CurrentUser;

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

impl FeedbackAgentKey {
    pub fn owned_by(user: &CurrentUser) -> Condition {
        Self::owner_type.eq(&user.kind) & Self::owner_id.eq(&user.id)
    }
}

// From the least to the most, because the levels are compared.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum AgentLevel {
    Notes,
    Drafts,
    Send,
}

impl AgentLevel {
    pub const fn name(self) -> &'static str {
        match self {
            Self::Notes => "notes",
            Self::Drafts => "drafts",
            Self::Send => "send",
        }
    }

    pub fn named(name: &str) -> Option<Self> {
        Self::VARIANTS
            .iter()
            .copied()
            .find(|level| level.name() == name)
    }
}

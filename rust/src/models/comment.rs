use laravel::Enum;
use laravel::db::Condition;
use laravel::model::{HasMany, model};
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};

use super::FeedbackAttachment;
use crate::current_user::CurrentUser;
use crate::names::Someone;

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

    #[has_many]
    pub attachments: HasMany<FeedbackAttachment>,
}

impl FeedbackComment {
    // Everyone but the developers must only get comments through this.
    pub fn is_public() -> Condition {
        Self::is_internal.eq(false)
    }

    pub fn author(&self) -> Someone<'_> {
        (self.author_type.as_deref(), self.author_id.as_deref())
    }

    pub fn is_written_by(&self, user: &CurrentUser) -> bool {
        self.author_type.as_ref() == Some(&user.kind) && self.author_id.as_ref() == Some(&user.id)
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum AuthorRole {
    Reporter,
    Developer,
    Ai,
}

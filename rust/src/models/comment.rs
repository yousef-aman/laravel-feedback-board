use std::borrow::Cow;

use laravel::Enum;
use laravel::db::Condition;
use laravel::model::{HasMany, model};
use laravel::prelude::*;
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};

use super::{FeedbackAttachment, FeedbackItem, ReportPolicy, TextFormat};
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
    pub body_format: Option<TextFormat>,
    pub edited_at: Option<Timestamp>,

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

    // By what the comment itself was allowed by.
    pub async fn authorize(&self, author: &CurrentUser) -> laravel::Result<()> {
        if self.author_role == AuthorRole::Reporter {
            let report = FeedbackItem::find_or_fail(self.feedback_item_id).await?;

            author.authorize(ReportPolicy::follow, &report).await
        } else {
            author.authorize(ReportPolicy::manage, ()).await
        }
    }

    // An agent has always written Markdown.
    pub fn format(&self) -> TextFormat {
        self.body_format.unwrap_or(match self.author_role {
            AuthorRole::Ai => TextFormat::Markdown,
            AuthorRole::Reporter | AuthorRole::Developer => TextFormat::Plain,
        })
    }

    pub fn plain_body(&self) -> Cow<'_, str> {
        self.format().plain(&self.body)
    }

    // `report` is the one that the comment is on.
    pub fn is_editable_by(&self, user: &CurrentUser, report: &FeedbackItem) -> bool {
        report.takes_edits() && self.author_role != AuthorRole::Ai && self.is_written_by(user)
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum AuthorRole {
    Reporter,
    Developer,
    Ai,
}

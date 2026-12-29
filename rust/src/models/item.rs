use std::borrow::Cow;

use laravel::Enum;
use laravel::auth::policy;
use laravel::db::{self, Condition, col, values};
use laravel::model::{BelongsToMany, HasMany, model};
use laravel::prelude::*;
use laravel::time::Timestamp;
use laravel::time::civil::Date;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use super::{
    FeedbackAttachment, FeedbackChecklist, FeedbackComment, FeedbackLabel, FeedbackMember,
    FeedbackTask, TextFormat,
};
use crate::current_user::CurrentUser;
use crate::names::Someone;
use crate::person;

const DAYS_TO_ANSWER: i64 = 14;

#[model]
pub struct FeedbackItem {
    pub id: i64,
    pub project: String,
    pub reporter_type: Option<String>,
    pub reporter_id: Option<String>,
    pub reporter_name: Option<String>,
    pub reporter_email: Option<String>,
    pub title: String,
    pub description: Option<String>,
    pub r#type: ReportType,
    #[default]
    pub status: Status,
    pub priority: Option<Priority>,
    pub assignee_type: Option<String>,
    pub assignee_id: Option<String>,
    pub meta: Option<Value>,
    pub external_refs: Option<Value>,
    pub ai_state: Option<Value>,
    pub resolved_at: Option<Timestamp>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
    pub reporter_read_at: Option<Timestamp>,
    pub reporter_activity_at: Option<Timestamp>,
    pub reporter_answer: Option<ReporterAnswer>,
    pub reporter_answered_at: Option<Timestamp>,
    pub description_format: Option<TextFormat>,
    // When its reporter changed the title or the description last.
    pub edited_at: Option<Timestamp>,
    pub due_on: Option<Date>,

    // The files of a comment are on the comment.
    #[has_many(filter = FeedbackAttachment::feedback_comment_id.is_null())]
    pub attachments: HasMany<FeedbackAttachment>,
    #[has_many(filter = FeedbackComment::is_public())]
    pub conversation: HasMany<FeedbackComment>,
    #[belongs_to_many(table = "feedback_item_label")]
    pub labels: BelongsToMany<FeedbackLabel>,
    #[has_many]
    pub members: HasMany<FeedbackMember>,
    #[has_many]
    pub checklists: HasMany<FeedbackChecklist>,
}

impl FeedbackItem {
    pub async fn locked(id: i64) -> laravel::Result<Self> {
        Self::query().lock_for_update().find_or_fail(id).await
    }

    // The reporter can be forgotten after they were allowed to send something.
    pub async fn locked_for(reporter: &CurrentUser, id: i64) -> laravel::Result<Self> {
        let report = Self::locked(id).await?;
        reporter.authorize(ReportPolicy::follow, &report).await?;

        Ok(report)
    }

    pub fn sent_by(user: &CurrentUser) -> Condition {
        Self::reporter_type.eq(&user.kind) & Self::reporter_id.eq(&user.id)
    }

    pub fn is_sent_by(&self, user: &CurrentUser) -> bool {
        self.reporter_type.as_ref() == Some(&user.kind)
            && self.reporter_id.as_ref() == Some(&user.id)
    }

    pub fn shown_description(&self) -> Option<&str> {
        self.description
            .as_deref()
            .filter(|text| !text.trim().is_empty())
    }

    pub fn format(&self) -> TextFormat {
        self.description_format.unwrap_or_default()
    }

    pub fn plain_description(&self) -> Option<Cow<'_, str>> {
        self.description
            .as_deref()
            .map(|text| self.format().plain(text))
    }

    // The texts of a report that is over stay as they are.
    pub const fn takes_edits(&self) -> bool {
        !matches!(self.status, Status::Closed | Status::Declined)
    }

    pub fn is_editable_by(&self, user: &CurrentUser) -> bool {
        self.takes_edits() && self.is_sent_by(user)
    }

    pub fn reporter_label(&self) -> Option<&str> {
        person::label(
            self.reporter_name.as_deref(),
            self.reporter_email.as_deref(),
        )
    }

    // As the screens list them.
    pub async fn load_plan(&mut self) -> laravel::Result<()> {
        let tasks = FeedbackChecklist::tasks.query(|tasks| {
            tasks
                .order_by(FeedbackTask::position)
                .order_by(FeedbackTask::id)
        });

        self.load((
            Self::labels.query(|labels| labels.order_by(FeedbackLabel::id)),
            Self::members.query(|members| members.order_by(FeedbackMember::id)),
            Self::checklists
                .query(|checklists| checklists.with(tasks).order_by(FeedbackChecklist::id)),
        ))
        .await
    }

    pub fn assignee(&self) -> Someone<'_> {
        (self.assignee_type.as_deref(), self.assignee_id.as_deref())
    }

    // Reading is no change of the report, so its `updated_at` stays.
    pub async fn mark_as_read(&self) -> laravel::Result<()> {
        db::table("feedback_items")
            .filter(col("id").eq(self.id))
            .update(values! { reporter_read_at: laravel::now() })
            .await?;

        Ok(())
    }

    // The resolution that the reporter is asked about: "Did this fix the problem?"
    pub fn asked_at(&self) -> Option<Timestamp> {
        let is_asked = self.status == Status::Resolved && self.reporter_answer.is_none();
        let first = (laravel::now() - DAYS_TO_ANSWER.days()).timestamp();

        self.resolved_at.filter(|time| is_asked && *time > first)
    }
}

pub struct ReportPolicy;

#[policy]
impl ReportPolicy {
    pub fn create(user: &CurrentUser) -> bool {
        user.person.can_report
    }

    pub fn view(user: &CurrentUser, report: &FeedbackItem) -> bool {
        user.person.is_developer || report.is_sent_by(user)
    }

    // What only the reporter does with a report: reading it as theirs, writing more about it.
    pub fn follow(user: &CurrentUser, report: &FeedbackItem) -> bool {
        report.is_sent_by(user)
    }

    pub fn manage(user: &CurrentUser) -> bool {
        user.person.is_developer
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum ReportType {
    Bug,
    Feature,
    Question,
    Other,
}

impl ReportType {
    pub const fn name(self) -> &'static str {
        match self {
            Self::Bug => "bug",
            Self::Feature => "feature",
            Self::Question => "question",
            Self::Other => "other",
        }
    }

    pub const fn icon(self) -> &'static str {
        match self {
            Self::Bug => "exclamation-triangle",
            Self::Feature => "light-bulb",
            Self::Question => "question-mark-circle",
            Self::Other => "ellipsis-horizontal-circle",
        }
    }
}

/// The column of the board that a report is in.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum Status {
    New,
    InReview,
    InProgress,
    Resolved,
    Closed,
    Declined,
}

impl Status {
    /// Whether the report still waits for the developers.
    pub const fn is_open(self) -> bool {
        matches!(self, Self::New | Self::InReview | Self::InProgress)
    }

    pub(crate) const fn name(self) -> &'static str {
        match self {
            Self::New => "new",
            Self::InReview => "in_review",
            Self::InProgress => "in_progress",
            Self::Resolved => "resolved",
            Self::Closed => "closed",
            Self::Declined => "declined",
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum Priority {
    Low,
    Medium,
    High,
    Urgent,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum ReporterAnswer {
    Fixed,
    NotFixed,
}

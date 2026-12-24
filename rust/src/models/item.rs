use laravel::Enum;
use laravel::auth::policy;
use laravel::db::Condition;
use laravel::model::model;
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::current_user::CurrentUser;

/// A report, with what its reporter wrote and where the developers are with it.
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
}

impl FeedbackItem {
    pub fn sent_by(user: &CurrentUser) -> Condition {
        Self::reporter_type.eq(&user.kind) & Self::reporter_id.eq(&user.id)
    }

    pub fn is_sent_by(&self, user: &CurrentUser) -> bool {
        self.reporter_type.as_ref() == Some(&user.kind)
            && self.reporter_id.as_ref() == Some(&user.id)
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

    pub fn add_file(user: &CurrentUser, report: &FeedbackItem) -> bool {
        report.is_sent_by(user)
    }

    /// Everything on the board, with the notes that only developers read.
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

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum Priority {
    Low,
    Medium,
    High,
    Urgent,
}

/// What the reporter said about a report that was closed as solved.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum ReporterAnswer {
    Fixed,
    NotFixed,
}

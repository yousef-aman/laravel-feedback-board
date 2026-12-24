use laravel::Enum;
use laravel::model::model;
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use super::item::Status;

/// One line of a report's history.
#[model]
pub struct FeedbackActivity {
    pub id: i64,
    pub feedback_item_id: i64,
    pub actor_type: Option<String>,
    pub actor_id: Option<String>,
    pub action: ActivityAction,
    pub from_status: Option<Status>,
    pub to_status: Option<Status>,
    pub properties: Option<Value>,
    pub created_at: Timestamp,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum ActivityAction {
    Created,
    StatusChanged,
    Replied,
    Assigned,
    PriorityChanged,
    TypeChanged,
    ReporterConfirmed,
    ReporterReopened,
}

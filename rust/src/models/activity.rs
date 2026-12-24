use laravel::Enum;
use laravel::model::model;
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use super::item::Status;
use crate::names::Someone;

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

impl FeedbackActivity {
    pub fn actor(&self) -> Someone<'_> {
        (self.actor_type.as_deref(), self.actor_id.as_deref())
    }

    pub fn assignee(&self) -> Someone<'_> {
        (self.text("assignee_type"), self.text("assignee_id"))
    }

    pub fn text(&self, property: &str) -> Option<&str> {
        self.property(property)?.as_str()
    }

    pub fn property(&self, name: &str) -> Option<&Value> {
        self.properties.as_ref()?.get(name)
    }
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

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

    // A row that the package for PHP wrote has the ID as a number, and an older one has no kind.
    // Alone the ID is sure to be of a user only when they took the report themselves.
    pub fn assignee(&self) -> Option<Assignee> {
        let id = match self.property("assignee_id")? {
            Value::String(id) => id.clone(),
            Value::Number(id) => id.to_string(),
            _ => return None,
        };
        let kind = match self.text("assignee_type") {
            None if self.actor_id.as_ref() == Some(&id) => self.actor_type.as_deref(),
            kind => kind,
        };

        Some(Assignee {
            kind: kind.map(str::to_owned),
            id,
        })
    }

    pub fn text(&self, property: &str) -> Option<&str> {
        self.property(property)?.as_str()
    }

    pub fn property(&self, name: &str) -> Option<&Value> {
        self.properties.as_ref()?.get(name)
    }
}

pub struct Assignee {
    kind: Option<String>,
    id: String,
}

impl Assignee {
    pub fn as_someone(&self) -> Someone<'_> {
        (self.kind.as_deref(), Some(&self.id))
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
    DueChanged,
    MemberAdded,
    MemberRemoved,
}

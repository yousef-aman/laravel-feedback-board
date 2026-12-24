use laravel::Enum;
use laravel::model::model;
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};

/// A reply that an agent wrote and a developer still has to approve.
#[model]
pub struct FeedbackPreparedReply {
    pub id: i64,
    pub feedback_item_id: i64,
    pub outcome: String,
    pub body: String,
    pub state: PreparedReplyState,
    pub commit_sha: Option<String>,
    pub agent_key_id: Option<i64>,
    pub agent_key_name: String,
    pub prepared_by_type: String,
    pub prepared_by_id: String,
    pub approved_by_type: Option<String>,
    pub approved_by_id: Option<String>,
    pub approved_via: Option<String>,
    pub approved_at: Option<Timestamp>,
    pub sent_via: Option<String>,
    pub sent_at: Option<Timestamp>,
    pub feedback_comment_id: Option<i64>,
    pub image_disk: Option<String>,
    pub image_path: Option<String>,
    pub image_name: Option<String>,
    pub image_mime: Option<String>,
    pub image_size: Option<i64>,
    #[serde(skip)]
    pub upload_token_hash: Option<String>,
    pub upload_expires_at: Option<Timestamp>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum PreparedReplyState {
    Draft,
    Approved,
    Sent,
    Discarded,
}

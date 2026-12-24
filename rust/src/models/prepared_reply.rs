use laravel::Enum;
use laravel::db::{self, Condition};
use laravel::model::model;
use laravel::time::Timestamp;
use serde::{Deserialize, Serialize};
use serde_json::json;
use sha2::{Digest, Sha256};

use super::item::{FeedbackItem, Status};
use crate::names::Someone;
use crate::settings::McpSettings;

#[model]
pub struct FeedbackPreparedReply {
    pub id: i64,
    pub feedback_item_id: i64,
    pub outcome: Status,
    pub body: String,
    pub state: PreparedReplyState,
    pub commit_sha: Option<String>,
    pub agent_key_id: Option<i64>,
    pub agent_key_name: String,
    pub prepared_by_type: String,
    pub prepared_by_id: String,
    pub approved_by_type: Option<String>,
    pub approved_by_id: Option<String>,
    pub approved_via: Option<Via>,
    pub approved_at: Option<Timestamp>,
    pub sent_via: Option<Via>,
    pub sent_at: Option<Timestamp>,
    pub feedback_comment_id: Option<i64>,
    #[embed]
    pub image: ReplyImage,
    #[serde(skip)]
    pub upload_token_hash: Option<String>,
    pub upload_expires_at: Option<Timestamp>,
    pub created_at: Timestamp,
    pub updated_at: Timestamp,
}

impl FeedbackPreparedReply {
    pub fn waiting() -> Condition {
        Self::state.is_in([PreparedReplyState::Draft, PreparedReplyState::Approved])
    }

    // The one that the developers may decide about.
    pub async fn waiting_on(report: &FeedbackItem) -> laravel::Result<Option<Self>> {
        let is_on = laravel::config().section::<McpSettings>().outcomes_on();
        if !is_on || !report.status.is_open() {
            return Ok(None);
        }

        Self::query()
            .filter(Self::feedback_item_id.eq(report.id))
            .filter(Self::waiting())
            .latest(Self::id)
            .first()
            .await
    }

    pub fn is_waiting(&self) -> bool {
        matches!(
            self.state,
            PreparedReplyState::Draft | PreparedReplyState::Approved
        )
    }

    // The owner of the key that the agent used.
    pub fn writer(&self) -> Someone<'_> {
        (Some(&self.prepared_by_type), Some(&self.prepared_by_id))
    }

    pub fn approver(&self) -> Someone<'_> {
        (
            self.approved_by_type.as_deref(),
            self.approved_by_id.as_deref(),
        )
    }

    // What a developer saw. The time of the last change would miss a second one at the same moment.
    pub fn fingerprint(&self) -> String {
        let seen = json!([
            self.id,
            self.state,
            self.outcome,
            self.body,
            self.image.path,
            self.approved_by_type,
            self.approved_by_id,
        ]);

        hex::encode(Sha256::digest(seen.to_string()))
    }
}

// A picture of what was fixed. It has every value or none.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize, db::Embed)]
pub struct ReplyImage {
    pub disk: Option<String>,
    pub path: Option<String>,
    pub name: Option<String>,
    pub mime: Option<String>,
    pub size: Option<i64>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum PreparedReplyState {
    Draft,
    Approved,
    Sent,
    Discarded,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum Via {
    Board,
    // An agent, for the owner of its key.
    Terminal,
    // The console, once the fix is live.
    Command,
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::factories::developer;
    use crate::models::FeedbackItem;
    use crate::support::create;

    #[laravel::test(app = create)]
    async fn a_fingerprint_covers_everything_that_a_developer_sees() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .approved_by(&developer().await?, Via::Board)
            .create()
            .await?;
        let seen = reply.fingerprint();
        let after = |change: fn(&mut FeedbackPreparedReply)| {
            let mut reply = reply.clone();
            change(&mut reply);
            reply.fingerprint()
        };

        for (part, changed) in [
            ("id", after(|reply| reply.id += 1)),
            (
                "state",
                after(|reply| reply.state = PreparedReplyState::Draft),
            ),
            ("outcome", after(|reply| reply.outcome = Status::Closed)),
            ("body", after(|reply| reply.body.push('!'))),
            (
                "image",
                after(|reply| reply.image.path = Some("1/after.png".to_owned())),
            ),
            (
                "kind of approver",
                after(|reply| reply.approved_by_type = Some("admin".to_owned())),
            ),
            ("approver", after(|reply| reply.approved_by_id = None)),
        ] {
            assert_ne!(changed, seen, "{part}");
        }

        assert_eq!(seen.len(), 64);
        assert_eq!(after(|reply| reply.commit_sha = Some("c".repeat(40))), seen);
        assert_eq!(reply.fresh().await?.unwrap().fingerprint(), seen);
        Ok(())
    }
}

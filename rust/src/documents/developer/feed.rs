use std::cmp::Reverse;
use std::collections::HashMap;

use serde::Deserialize;
use serde_json::{Value, json};

use super::prepared_reply::writer;
use crate::documents::attachment::attachment;
use crate::models::{
    ActivityAction, AuthorRole, FeedbackActivity, FeedbackAttachment, FeedbackComment,
    FeedbackItem, FeedbackPreparedReply, PreparedReplyState, Priority,
};
use crate::names::{Names, Someone};
use crate::settings::McpSettings;
use crate::time::iso;

// What was written about a report, and what happened to it.
pub struct Feed {
    comments: Vec<FeedbackComment>,
    changes: Vec<FeedbackActivity>,
    // What agents wrote, by the comment that it became.
    prepared: HashMap<i64, FeedbackPreparedReply>,
}

impl Feed {
    pub async fn of(report: &FeedbackItem) -> laravel::Result<Self> {
        let comments = FeedbackComment::query()
            .filter(FeedbackComment::feedback_item_id.eq(report.id))
            .get()
            .await?;
        // The comment is there itself.
        let changes = FeedbackActivity::query()
            .filter(FeedbackActivity::feedback_item_id.eq(report.id))
            .filter(FeedbackActivity::action.ne(ActivityAction::Replied))
            .get()
            .await?;
        let prepared = if laravel::config().section::<McpSettings>().outcomes_on() {
            FeedbackPreparedReply::query()
                .filter(FeedbackPreparedReply::feedback_item_id.eq(report.id))
                .filter(FeedbackPreparedReply::state.eq(PreparedReplyState::Sent))
                .get()
                .await?
        } else {
            Vec::new()
        };

        Ok(Self {
            comments,
            changes,
            prepared: prepared
                .into_iter()
                .filter_map(|reply| Some((reply.feedback_comment_id?, reply)))
                .collect(),
        })
    }

    pub fn everyone(&self) -> impl Iterator<Item = Someone<'_>> {
        let authors = self.comments.iter().map(FeedbackComment::author);
        let writers = self.prepared.values().map(FeedbackPreparedReply::writer);
        let actors = self
            .changes
            .iter()
            .flat_map(|change| [change.actor(), change.assignee()]);

        authors.chain(writers).chain(actors)
    }

    // The newest is first. A comment comes before the changes of the same second.
    pub fn entries(
        &self,
        report: &FeedbackItem,
        files: &[FeedbackAttachment],
        names: &Names,
    ) -> laravel::Result<Vec<Value>> {
        let mut entries = Vec::new();
        for comment in &self.comments {
            let place = (comment.created_at.as_second(), true, comment.id);
            entries.push((place, self.comment(comment, report, files, names)?));
        }
        for change in &self.changes {
            let place = (change.created_at.as_second(), false, change.id);
            entries.push((place, activity(change, names)));
        }
        entries.sort_unstable_by_key(|(place, _)| Reverse(*place));

        Ok(entries.into_iter().map(|(_, entry)| entry).collect())
    }

    fn comment(
        &self,
        comment: &FeedbackComment,
        report: &FeedbackItem,
        files: &[FeedbackAttachment],
        names: &Names,
    ) -> laravel::Result<Value> {
        // A guest who reported it has no account.
        let name = names.get(comment.author()).or_else(|| {
            let is_reporter = comment.author_role == AuthorRole::Reporter;

            is_reporter.then(|| report.reporter_label().map(str::to_owned))?
        });
        let files = files
            .iter()
            .filter(|file| file.feedback_comment_id == Some(comment.id))
            .map(attachment)
            .collect::<laravel::Result<Vec<_>>>()?;
        let reply = self.prepared.get(&comment.id);

        Ok(json!({
            "kind": "comment",
            "id": comment.id,
            "role": comment.author_role,
            "name": name,
            "internal": comment.is_internal,
            "body": comment.body,
            "created_at": iso(comment.created_at),
            "attachments": files,
            "written_by": reply.map(|reply| writer(reply, names)),
        }))
    }
}

fn activity(change: &FeedbackActivity, names: &Names) -> Value {
    let is_unassigned = change.action == ActivityAction::Assigned
        && change.property("assignee_id") == Some(&Value::Null);
    let to = match change.action {
        ActivityAction::StatusChanged => json!(change.to_status),
        ActivityAction::PriorityChanged => {
            json!(
                change
                    .property("to")
                    .and_then(|to| Priority::deserialize(to).ok())
            )
        }
        ActivityAction::TypeChanged => json!(change.text("to")),
        _ => Value::Null,
    };

    json!({
        "kind": "activity",
        "id": change.id,
        "action": if is_unassigned { json!("unassigned") } else { json!(change.action) },
        "actor": names.get(change.actor()),
        "from": change.from_status,
        "to": to,
        "assignee": names.get(change.assignee()),
        "created_at": iso(change.created_at),
    })
}

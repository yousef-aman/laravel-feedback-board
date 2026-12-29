use std::cmp::Reverse;
use std::collections::HashMap;

use serde::Deserialize;
use serde_json::{Value, json};

use super::prepared_reply::writer;
use crate::current_user::CurrentUser;
use crate::documents::attachment::attachment;
use crate::models::{
    ActivityAction, Assignee, AuthorRole, FeedbackActivity, FeedbackAttachment, FeedbackComment,
    FeedbackItem, FeedbackPreparedReply, PreparedReplyState, Priority,
};
use crate::names::{Names, Someone};
use crate::settings::McpSettings;
use crate::time::iso;

// What was written about a report, and what happened to it.
pub struct Feed {
    comments: Vec<FeedbackComment>,
    changes: Vec<FeedbackActivity>,
    // Who got the report, by the change.
    assignees: HashMap<i64, Assignee>,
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

        let assignees = changes
            .iter()
            .filter_map(|change| Some((change.id, change.assignee()?)))
            .collect();

        Ok(Self {
            comments,
            changes,
            assignees,
            prepared: prepared
                .into_iter()
                .filter_map(|reply| Some((reply.feedback_comment_id?, reply)))
                .collect(),
        })
    }

    pub fn everyone(&self) -> impl Iterator<Item = Someone<'_>> {
        let authors = self.comments.iter().map(FeedbackComment::author);
        let writers = self.prepared.values().map(FeedbackPreparedReply::writer);
        let actors = self.changes.iter().map(FeedbackActivity::actor);
        let assignees = self.assignees.values().map(Assignee::as_someone);

        authors.chain(writers).chain(actors).chain(assignees)
    }

    // The newest is first. A comment comes before the changes of the same second.
    pub fn entries(
        &self,
        report: &FeedbackItem,
        developer: &CurrentUser,
        files: &[FeedbackAttachment],
        names: &Names,
    ) -> laravel::Result<Vec<Value>> {
        let mut entries = Vec::new();
        for comment in &self.comments {
            let place = (comment.created_at.as_second(), true, comment.id);
            let mut entry = self.comment(comment, report, files, names)?;
            entry["editable"] = comment.is_editable_by(developer, report).into();
            entries.push((place, entry));
        }
        for change in &self.changes {
            let place = (change.created_at.as_second(), false, change.id);
            entries.push((place, self.change(change, names)));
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
            "format": comment.format(),
            "edited_at": comment.edited_at.map(iso),
            "created_at": iso(comment.created_at),
            "attachments": files,
            "written_by": reply.map(|reply| writer(reply, names)),
        }))
    }

    fn change(&self, change: &FeedbackActivity, names: &Names) -> Value {
        let assignee = self.assignees.get(&change.id);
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
            ActivityAction::TypeChanged | ActivityAction::DueChanged => json!(change.text("to")),
            _ => Value::Null,
        };

        json!({
            "kind": "activity",
            "id": change.id,
            "action": if is_unassigned { json!("unassigned") } else { json!(change.action) },
            "actor": names.get(change.actor()),
            "from": change.from_status,
            "to": to,
            "assignee": assignee.and_then(|assignee| names.get(assignee.as_someone())),
            "created_at": iso(change.created_at),
        })
    }
}

#[cfg(test)]
mod tests {
    use laravel::model::create;
    use laravel::testing::prelude::*;

    use super::*;
    use crate::documents::developer;
    use crate::documents::developer::queries::count_queries;
    use crate::factories::developer;
    use crate::models::Status;
    use crate::support::{User, create, with_agents};

    fn create_with_agents() -> Application {
        with_agents("drafts").create()
    }

    async fn feed_of(report: &FeedbackItem) -> laravel::Result<Vec<Value>> {
        let report = FeedbackItem::find_or_fail(report.id).await?;
        let report = developer::report(report, &developer().await?).await?;

        Ok(report["feed"].as_array().unwrap().clone())
    }

    async fn named(name: &str) -> laravel::Result<CurrentUser> {
        Ok((&create!(User::factory() { name }).await?).into())
    }

    #[laravel::test(app = create)]
    async fn the_newest_is_first_and_a_comment_before_the_changes_of_its_second(
        app: Application,
    ) -> laravel::Result<()> {
        app.freeze_second();
        let report = FeedbackItem::factory().create().await?;
        let change = async |action| {
            let change = create!(FeedbackActivity::factory().on(&report) { action }).await?;

            laravel::Result::<_, laravel::Error>::Ok(json!(["activity", change.id]))
        };
        let mut expected = Vec::new();
        for _ in 0..2 {
            let comment = FeedbackComment::factory().on(&report).create().await?;
            expected.insert(0, json!(["comment", comment.id]));
        }
        app.travel(100.milliseconds());
        expected.push(change(ActivityAction::Created).await?);
        // The comment itself says it.
        change(ActivityAction::Replied).await?;
        app.travel(1.minutes());
        expected.insert(0, change(ActivityAction::PriorityChanged).await?);

        let feed = feed_of(&report).await?;

        let places: Vec<_> = feed
            .iter()
            .map(|entry| json!([entry["kind"], entry["id"]]))
            .collect();
        assert_eq!(places, expected);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_change_is_values_and_not_words(app: Application) -> laravel::Result<()> {
        app.freeze_second();
        let [dana, sara] = [named("Dana").await?, named("Sara").await?];
        let number = |user: &CurrentUser| user.id.parse::<i64>().unwrap();
        let property = |name: &str, value: Value| Some(json!({ "from": "low", name: value }));
        let assigned = |id: Option<&str>| {
            Some(json!({ "assignee_type": id.map(|_| "user"), "assignee_id": id }))
        };

        for (action, statuses, properties, expected) in [
            (
                ActivityAction::Created,
                (None, Some(Status::New)),
                None,
                json!({ "action": "created" }),
            ),
            (
                ActivityAction::StatusChanged,
                (Some(Status::New), Some(Status::Closed)),
                None,
                json!({ "action": "status_changed", "from": "new", "to": "closed" }),
            ),
            (
                ActivityAction::Assigned,
                (None, None),
                assigned(Some(&sara.id)),
                json!({ "action": "assigned", "assignee": "Sara" }),
            ),
            (
                ActivityAction::Assigned,
                (None, None),
                assigned(Some("999999")),
                json!({ "action": "assigned", "assignee": "#999999" }),
            ),
            (
                ActivityAction::Assigned,
                (None, None),
                assigned(None),
                json!({ "action": "unassigned" }),
            ),
            (
                ActivityAction::Assigned,
                (None, None),
                Some(json!({ "assignee_id": number(&sara), "assignee_type": "user" })),
                json!({ "action": "assigned", "assignee": "Sara" }),
            ),
            // An ID alone is the actor's, or of somebody unknown.
            (
                ActivityAction::Assigned,
                (None, None),
                Some(json!({ "assignee_id": number(&dana) })),
                json!({ "action": "assigned", "assignee": "Dana" }),
            ),
            (
                ActivityAction::Assigned,
                (None, None),
                Some(json!({ "assignee_id": number(&sara) })),
                json!({ "action": "assigned", "assignee": format!("#{}", sara.id) }),
            ),
            (
                ActivityAction::Assigned,
                (None, None),
                Some(json!({ "assignee_id": null })),
                json!({ "action": "unassigned" }),
            ),
            (
                ActivityAction::PriorityChanged,
                (None, None),
                property("to", json!("high")),
                json!({ "action": "priority_changed", "to": "high" }),
            ),
            (
                ActivityAction::PriorityChanged,
                (None, None),
                property("to", json!(null)),
                json!({ "action": "priority_changed" }),
            ),
            (
                ActivityAction::PriorityChanged,
                (None, None),
                property("to", json!("no such priority")),
                json!({ "action": "priority_changed" }),
            ),
            (
                ActivityAction::TypeChanged,
                (None, None),
                property("to", json!("feature")),
                json!({ "action": "type_changed", "to": "feature" }),
            ),
            (
                ActivityAction::DueChanged,
                (None, None),
                property("to", json!("2026-11-05")),
                json!({ "action": "due_changed", "to": "2026-11-05" }),
            ),
            (
                ActivityAction::DueChanged,
                (None, None),
                property("to", json!(null)),
                json!({ "action": "due_changed" }),
            ),
            (
                ActivityAction::MemberAdded,
                (None, None),
                assigned(Some(&sara.id)),
                json!({ "action": "member_added", "assignee": "Sara" }),
            ),
            (
                ActivityAction::MemberRemoved,
                (None, None),
                assigned(Some("999999")),
                json!({ "action": "member_removed", "assignee": "#999999" }),
            ),
            (
                ActivityAction::ReporterConfirmed,
                (None, None),
                None,
                json!({ "action": "reporter_confirmed" }),
            ),
            (
                ActivityAction::ReporterReopened,
                (None, None),
                property("comment_id", json!(4)),
                json!({ "action": "reporter_reopened" }),
            ),
        ] {
            let report = FeedbackItem::factory().create().await?;
            let change = create!(FeedbackActivity::factory().on(&report) {
                actor_type: &dana.kind,
                actor_id: &dana.id,
                action,
                from_status: statuses.0,
                to_status: statuses.1,
                properties,
            })
            .await?;
            let mut entry = json!({
                "kind": "activity",
                "id": change.id,
                "actor": "Dana",
                "from": null,
                "to": null,
                "assignee": null,
                "created_at": iso(change.created_at),
            });
            for (name, value) in expected.as_object().unwrap() {
                entry[name] = value.clone();
            }

            assert_eq!(feed_of(&report).await?, [entry]);
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn nobody_is_named_where_nobody_is_known() -> laravel::Result<()> {
        let report = create!(FeedbackItem::factory() { reporter_name: "Rania" }).await?;
        FeedbackActivity::factory().on(&report).create().await?;
        for author_role in [AuthorRole::Reporter, AuthorRole::Developer, AuthorRole::Ai] {
            create!(FeedbackComment::factory().on(&report) { author_role }).await?;
        }

        let feed = feed_of(&report).await?;

        let names: Vec<_> = feed.iter().map(|entry| &entry["name"]).collect();
        // The reporter is known from the report itself.
        assert_eq!(
            names,
            [&json!(null), &json!(null), &json!("Rania"), &json!(null)]
        );
        assert_eq!(feed[3]["actor"], json!(null));
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_text_is_as_it_was_written() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let body = "**Cause:** `a < b`\n\n<script>alert(1)</script> [log](javascript:alert(1))";
        create!(FeedbackComment::factory().on(&report) {
            author_role: AuthorRole::Ai,
            body,
        })
        .await?;

        // The screens make safe HTML of it.
        assert_eq!(feed_of(&report).await?[0]["body"], body);
        Ok(())
    }

    async fn sent(report: &FeedbackItem) -> laravel::Result<FeedbackComment> {
        let comment = FeedbackComment::factory()
            .on(report)
            .by(&named("Dana").await?)
            .create()
            .await?;
        create!(FeedbackPreparedReply::factory().on(report) {
            state: PreparedReplyState::Sent,
            prepared_by_id: named("Sara").await?.id,
            feedback_comment_id: comment.id,
        })
        .await?;

        Ok(comment)
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = create_with_agents)]
    async fn a_comment_that_an_agent_prepared_says_so(app: Application) -> laravel::Result<()> {
        app.freeze_time();
        let report = FeedbackItem::factory().create().await?;
        sent(&report).await?;
        FeedbackComment::factory().on(&report).create().await?;

        let feed = feed_of(&report).await?;

        assert_eq!(feed[0]["written_by"], json!(null));
        assert_eq!(feed[1]["name"], "Dana");
        assert_eq!(
            feed[1]["written_by"],
            json!({ "name": "Sara", "key": "laptop" })
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn nothing_is_said_about_agents_while_they_prepare_no_replies() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        sent(&report).await?;
        let looked_up = count_queries("feedback_prepared_replies");

        assert_eq!(feed_of(&report).await?[0]["written_by"], json!(null));
        assert_eq!(looked_up.load(std::sync::atomic::Ordering::Relaxed), 0);
        Ok(())
    }
}

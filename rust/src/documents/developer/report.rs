use std::iter;

use serde_json::{Value, json};

use super::context::{context, web_link};
use super::cover;
use super::feed::Feed;
use super::plan;
use super::prepared_reply::prepared_reply;
use crate::current_user::CurrentUser;
use crate::documents::attachment::{attachment, attachments};
use crate::models::{
    FeedbackAttachment, FeedbackItem, FeedbackMember, FeedbackPreparedReply, FeedbackRead,
};
use crate::names::Names;
use crate::time::iso;

// The developer has read the report now.
pub async fn report(mut report: FeedbackItem, developer: &CurrentUser) -> laravel::Result<Value> {
    // Before the rest is loaded, so that a comment that comes in the meantime stays unread.
    FeedbackRead::mark(report.id, developer).await?;

    let files = FeedbackAttachment::query()
        .filter(FeedbackAttachment::feedback_item_id.eq(report.id))
        .order_by(FeedbackAttachment::id)
        .get()
        .await?;
    report.load_plan().await?;
    let feed = Feed::of(&report).await?;
    let reply = FeedbackPreparedReply::waiting_on(&report).await?;
    let names = Names::of(
        feed.everyone()
            .chain(iter::once(report.assignee()))
            .chain(report.members.iter().map(FeedbackMember::as_someone))
            .chain(
                reply
                    .iter()
                    .flat_map(|reply| [reply.writer(), reply.approver()]),
            ),
    )
    .await?;
    let refs = report.external_refs.as_ref();

    Ok(json!({
        "id": report.id,
        "type": report.r#type,
        "title": report.title,
        "description": report.description,
        "format": report.format(),
        "edited_at": report.edited_at.map(iso),
        "editable": report.is_editable_by(developer),
        "status": report.status,
        "priority": report.priority,
        "created_at": iso(report.created_at),
        "reporter": report.reporter_label(),
        "assignee": names.get(report.assignee()),
        "answer": report.reporter_answer,
        "cover": cover::among(&files).map(attachment).transpose()?,
        "attachments": attachments(&files)?,
        "context": context(&report),
        "pull_request": refs.and_then(|refs| refs["pr_url"].as_str()).and_then(web_link),
        "feed": feed.entries(&report, developer, &files, &names)?,
        "prepared": reply.map(|reply| prepared_reply(&reply, &names)).transpose()?,
        "labels": report.labels.iter().map(|label| label.id).collect::<Vec<_>>(),
        "due_on": report.due_on,
        "members": plan::members(&report, &names),
        "checklists": report.checklists.iter().map(plan::checklist).collect::<Vec<_>>(),
    }))
}

#[cfg(test)]
mod tests {
    use std::sync::atomic::Ordering;
    use std::sync::{Arc, Mutex};

    use laravel::model::{create, update};
    use laravel::testing::prelude::*;

    use super::*;
    use crate::documents::developer::queries::count_queries;
    use crate::factories::{self, developer};
    use crate::models::{
        ActivityAction, AuthorRole, FeedbackActivity, FeedbackComment, PreparedReplyState,
        Priority, ReporterAnswer, Status, Via,
    };
    use crate::support::{User, create, with_agents};

    fn create_with_agents() -> Application {
        with_agents("drafts").create()
    }

    async fn read(report: &FeedbackItem, developer: &CurrentUser) -> laravel::Result<Value> {
        super::report(FeedbackItem::find_or_fail(report.id).await?, developer).await
    }

    async fn named(name: &str) -> laravel::Result<User> {
        create!(User::factory().developer() { name }).await
    }

    #[laravel::test(app = create)]
    async fn a_report_is_everything_that_the_developers_know(
        app: Application,
    ) -> laravel::Result<()> {
        app.freeze_second();
        let dana = CurrentUser::from(&named("Dana").await?);
        let report = create!(FeedbackItem::factory() {
            title: "Save does nothing",
            description: "Twice.\nNothing.",
            status: Status::InReview,
            priority: Priority::Urgent,
            reporter_email: "rania@app.test",
            reporter_answer: ReporterAnswer::NotFixed,
            assignee_type: &dana.kind,
            assignee_id: &dana.id,
        })
        .await?;
        let note = create!(FeedbackComment::factory().on(&report).by(&dana).internal() {
            author_role: AuthorRole::Developer,
            body: "See the **log**.",
        })
        .await?;
        let time = iso(report.created_at);
        let mut files = Vec::new();
        for (name, mime, comment_id) in [
            ("trace.png", "image/png", Some(note.id)),
            ("log.txt", "text/plain", None),
            ("screen.png", "image/png", None),
        ] {
            let file = create!(FeedbackAttachment::factory().on(&report) {
                feedback_comment_id: comment_id,
                original_name: name,
                mime,
                size: 512,
            })
            .await?;
            files.push(json!({
                "id": file.id,
                "name": name,
                "url": format!("http://localhost/feedback-board/attachments/{}", file.id),
                "image": mime == "image/png",
                "key": null,
                "size": 512,
                "created_at": time,
            }));
        }

        assert_eq!(
            read(&report, &dana).await?,
            json!({
                "id": report.id,
                "type": "bug",
                "title": "Save does nothing",
                "description": "Twice.\nNothing.",
                "format": "plain",
                "edited_at": null,
                "editable": false,
                "status": "in_review",
                "priority": "urgent",
                "created_at": time,
                "reporter": "rania@app.test",
                "assignee": "Dana",
                "answer": "not_fixed",
                "cover": files[2],
                "attachments": files,
                "context": [],
                "pull_request": null,
                "feed": [{
                    "kind": "comment",
                    "id": note.id,
                    "role": "developer",
                    "name": "Dana",
                    "internal": true,
                    "body": "See the **log**.",
                    "format": "plain",
                    "edited_at": null,
                    "editable": true,
                    "created_at": time,
                    "attachments": [files[0]],
                    "written_by": null,
                }],
                "prepared": null,
                "labels": [],
                "due_on": null,
                "members": [],
                "checklists": [],
            })
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn the_cover_is_the_one_of_the_board() -> laravel::Result<()> {
        let omar = developer().await?;
        for names in [
            &["log.txt", "logo.svg", "first.jpg", "second.png"][..],
            // The first picture is only downloaded.
            &["page.html", "second.png"],
            &["log.txt"],
            &[],
        ] {
            let report = FeedbackItem::factory().create().await?;
            for name in names {
                let mime = match name.rsplit_once('.').unwrap().1 {
                    "txt" => "text/plain",
                    "svg" => "image/svg+xml",
                    "jpg" => "image/jpeg",
                    _ => "image/png",
                };
                create!(FeedbackAttachment::factory().on(&report) {
                    original_name: *name,
                    mime
                })
                .await?;
            }

            let board = cover::of_every_report().await?;
            let cover = board.get(&report.id).map(attachment).transpose()?;

            assert_eq!(read(&report, &omar).await?["cover"], json!(cover));
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_pull_request_is_a_link_only_when_it_is_safe() -> laravel::Result<()> {
        let omar = developer().await?;
        let address = "https://github.com/a/b/pull/7";
        for (refs, expected) in [
            (json!(null), json!(null)),
            (json!({ "issue_url": address }), json!(null)),
            (json!({ "pr_url": address }), json!(address)),
            (json!({ "pr_url": "javascript:alert(1)" }), json!(null)),
        ] {
            let report = create!(FeedbackItem::factory() { external_refs: refs }).await?;

            assert_eq!(read(&report, &omar).await?["pull_request"], expected);
        }
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = create_with_agents)]
    async fn a_waiting_reply_says_who_wrote_and_who_approved_it() -> laravel::Result<()> {
        let [omar, sara] = [named("Omar").await?, named("Sara").await?];
        let report = FeedbackItem::factory().create().await?;
        let mut reply = create!(FeedbackPreparedReply::factory().on(&report) {
            body: "Fixed in **2.1**.",
            prepared_by_id: sara.id.to_string(),
        })
        .await?;
        let expected = |reply: &FeedbackPreparedReply, state: &str, approver: Option<&str>| {
            json!({
                "state": state,
                "outcome": "resolved",
                "body": "Fixed in **2.1**.",
                "image_url": null,
                "written_by": { "name": "Sara", "key": "laptop" },
                "approved_by": approver,
                "fingerprint": reply.fingerprint(),
            })
        };
        let prepared = async || {
            let report = read(&report, &developer().await?).await?;

            laravel::Result::<_, laravel::Error>::Ok(report["prepared"].clone())
        };
        assert_eq!(prepared().await?, expected(&reply, "draft", None));

        update!(reply {
            state: PreparedReplyState::Approved,
            approved_by_type: Some("user"),
            approved_by_id: Some(omar.id.to_string()),
            approved_via: Some(Via::Board),
        })
        .await?;
        assert_eq!(
            prepared().await?,
            expected(&reply, "approved", Some("Omar"))
        );

        omar.delete().await?;
        assert_eq!(prepared().await?, expected(&reply, "approved", None));
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = create_with_agents)]
    async fn only_the_latest_waiting_reply_of_an_open_report_is_shown() -> laravel::Result<()> {
        let omar = developer().await?;
        let mut report = FeedbackItem::factory().create().await?;
        for (state, body) in [
            (PreparedReplyState::Draft, "Earlier"),
            (PreparedReplyState::Draft, "Later"),
            (PreparedReplyState::Discarded, "Discarded"),
        ] {
            create!(FeedbackPreparedReply::factory().on(&report) { state, body }).await?;
        }
        assert_eq!(read(&report, &omar).await?["prepared"]["body"], "Later");

        update!(report {
            status: Status::Closed
        })
        .await?;

        assert_eq!(read(&report, &omar).await?["prepared"], json!(null));
        app_keeps(2).await
    }

    #[laravel::test(app = create)]
    async fn no_reply_is_shown_while_agents_prepare_none() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        FeedbackPreparedReply::factory()
            .on(&report)
            .create()
            .await?;

        assert_eq!(
            read(&report, &developer().await?).await?["prepared"],
            json!(null)
        );
        app_keeps(1).await
    }

    async fn app_keeps(count: u64) -> laravel::Result<()> {
        let waiting = FeedbackPreparedReply::query().filter(FeedbackPreparedReply::waiting());

        assert_eq!(waiting.count().await?, count);
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = create_with_agents)]
    async fn the_address_of_an_image_changes_with_the_image() -> laravel::Result<()> {
        let omar = developer().await?;
        let mut addresses = Vec::new();
        for path in ["7/before.png", "7/after.png"] {
            let report = FeedbackItem::factory().create().await?;
            let reply = FeedbackPreparedReply::factory()
                .on(&report)
                .with_image(path)
                .create()
                .await?;
            let prepared = read(&report, &omar).await?["prepared"].clone();
            let (address, version) = prepared["image_url"]
                .as_str()
                .unwrap()
                .split_once("?v=")
                .unwrap();
            let page = format!(
                "http://localhost/feedback-board/prepared-replies/{}/image",
                reply.id
            );

            assert_eq!(address, page);
            addresses.push(version.to_owned());
        }

        assert_ne!(addresses[0], addresses[1]);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_report_is_read_by_the_developer_who_opened_it() -> laravel::Result<()> {
        let [omar, dana] = [developer().await?, developer().await?];
        let [opened, other] = [
            FeedbackItem::factory().create().await?,
            FeedbackItem::factory().create().await?,
        ];
        read(&opened, &omar).await?;
        read(&opened, &omar).await?;
        read(&other, &dana).await?;

        let reads: Vec<(Option<i64>, String)> = FeedbackRead::query()
            .order_by(FeedbackRead::id)
            .get()
            .await?
            .into_iter()
            .map(|read| (read.feedback_item_id, read.reader_id))
            .collect();
        assert_eq!(
            reads,
            [(Some(opened.id), omar.id), (Some(other.id), dana.id)]
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_comment_that_comes_while_the_report_is_read_stays_unread() -> laravel::Result<()> {
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        let order: Arc<Mutex<Vec<&str>>> = Arc::default();
        laravel::db::listen({
            let order = Arc::clone(&order);
            move |query| {
                let sql = query.sql.replace(['"', '`'], "");
                for step in ["insert into feedback_reads", "from feedback_comments"] {
                    if sql.contains(step) {
                        order.lock().unwrap().push(step);
                    }
                }
            }
        });

        read(&report, &omar).await?;

        assert_eq!(
            *order.lock().unwrap(),
            ["insert into feedback_reads", "from feedback_comments"]
        );
        Ok(())
    }

    #[laravel::test(app = create_with_agents)]
    async fn a_longer_conversation_and_plan_need_no_more_queries() -> laravel::Result<()> {
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        FeedbackPreparedReply::factory()
            .on(&report)
            .approved_by(&omar, Via::Board)
            .create()
            .await?;
        let add = async |count: usize| -> laravel::Result<()> {
            for _ in 0..count {
                let author = factories::developer().await?;
                let comment = FeedbackComment::factory()
                    .on(&report)
                    .by(&author)
                    .create()
                    .await?;
                create!(FeedbackAttachment::factory().on(&report) {
                    feedback_comment_id: comment.id
                })
                .await?;
                create!(FeedbackPreparedReply::factory().on(&report) {
                    state: PreparedReplyState::Sent,
                    prepared_by_id: &author.id,
                    feedback_comment_id: comment.id,
                })
                .await?;
                create!(FeedbackActivity::factory().on(&report) {
                    action: ActivityAction::Assigned,
                    actor_type: &author.kind,
                    actor_id: &author.id,
                    properties: json!({ "assignee_type": "user", "assignee_id": &author.id }),
                })
                .await?;
                factories::add_plan(&report).await?;
            }

            Ok(())
        };
        add(3).await?;
        let queries = count_queries("");
        read(&report, &omar).await?;
        let of_three = queries.swap(0, Ordering::Relaxed);

        add(9).await?;
        queries.store(0, Ordering::Relaxed);
        let document = read(&report, &omar).await?;

        assert_eq!(document["feed"].as_array().unwrap().len(), 24);
        for part in ["labels", "members", "checklists"] {
            assert_eq!(document[part].as_array().unwrap().len(), 12, "{part}");
        }
        assert_eq!(queries.load(Ordering::Relaxed), of_three);
        Ok(())
    }
}

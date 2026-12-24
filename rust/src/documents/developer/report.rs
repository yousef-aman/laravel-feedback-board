use std::iter;

use serde_json::{Value, json};

use super::context::{context, web_link};
use super::cover;
use super::feed::Feed;
use super::prepared_reply::prepared_reply;
use crate::current_user::CurrentUser;
use crate::documents::attachment::{attachment, attachments};
use crate::models::{FeedbackAttachment, FeedbackItem, FeedbackPreparedReply, FeedbackRead};
use crate::names::Names;
use crate::time::iso;

// The developer has read the report now.
pub async fn report(report: FeedbackItem, developer: &CurrentUser) -> laravel::Result<Value> {
    // Before the rest is loaded, so that a comment that comes in the meantime stays unread.
    FeedbackRead::mark(report.id, developer).await?;

    let files = FeedbackAttachment::query()
        .filter(FeedbackAttachment::feedback_item_id.eq(report.id))
        .order_by(FeedbackAttachment::id)
        .get()
        .await?;
    let feed = Feed::of(&report).await?;
    let reply = FeedbackPreparedReply::waiting_on(&report).await?;
    let names = Names::of(
        feed.everyone().chain(iter::once(report.assignee())).chain(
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
        "feed": feed.entries(&report, &files, &names)?,
        "prepared": reply.map(|reply| prepared_reply(&reply, &names)).transpose()?,
    }))
}

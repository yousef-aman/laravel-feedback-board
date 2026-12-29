use laravel::db::{self, col};
use laravel::prelude::*;
use laravel::time::Timestamp;
use serde_json::{Value, json};

use super::attachment::attachments;
use crate::current_user::CurrentUser;
use crate::models::{
    ActivityAction, AuthorRole, FeedbackActivity, FeedbackAttachment, FeedbackComment,
    FeedbackItem, ReportType, ReporterAnswer, Status,
};
use crate::time::iso;

#[derive(db::FromRow)]
struct Row {
    id: i64,
    r#type: ReportType,
    title: String,
    status: Status,
    activity_at: Timestamp,
    replies: i64,
    unread: i64,
}

// The latest activity is first.
pub async fn reports(reporter: &CurrentUser) -> laravel::Result<Vec<Value>> {
    let activity = db::raw!("coalesce(reporter_activity_at, created_at)");
    let replies = db::table("feedback_comments")
        .select([col("*").count()])
        .filter(col("feedback_comments.feedback_item_id").eq(col("feedback_items.id")))
        .filter(FeedbackComment::is_public());
    let unread = replies
        .clone()
        .filter(FeedbackComment::author_role.ne(AuthorRole::Reporter))
        .filter(col("feedback_comments.created_at").gt(db::raw!(
            "coalesce(feedback_items.reporter_read_at, feedback_items.created_at)"
        )));

    let rows: Vec<Row> = db::table("feedback_items")
        .select((
            "id",
            "type",
            "title",
            "status",
            activity.clone().alias("activity_at"),
            replies.alias("replies"),
            unread.alias("unread"),
        ))
        .filter(FeedbackItem::sent_by(reporter))
        .latest(activity)
        .order_by(col("id").desc())
        .get()
        .await?;

    Ok(rows
        .iter()
        .map(|row| {
            json!({
                "id": row.id,
                "type": row.r#type,
                "title": row.title,
                "status": row.status,
                "activity_at": iso(row.activity_at),
                "replies": row.replies,
                "unread": row.unread,
            })
        })
        .collect())
}

// The reporter has read the report now.
pub async fn report(mut report: FeedbackItem, reporter: &CurrentUser) -> laravel::Result<Value> {
    // Before the rest is loaded, so that a reply that comes in the meantime stays unread.
    report.mark_as_read().await?;

    let files = |files: db::Builder<FeedbackAttachment>| files.order_by(FeedbackAttachment::id);
    report
        .load((
            FeedbackItem::attachments.query(files),
            FeedbackItem::conversation
                .query(|comments| {
                    comments
                        .order_by(FeedbackComment::created_at)
                        .order_by(FeedbackComment::id)
                })
                .with(FeedbackComment::attachments.query(files)),
        ))
        .await?;
    let comments = report
        .conversation
        .iter()
        .map(|comment| public_comment(comment, &report, reporter))
        .collect::<laravel::Result<Vec<_>>>()?;
    let page = report.meta.as_ref().and_then(|meta| meta["url"].as_str());

    Ok(json!({
        "id": report.id,
        "type": report.r#type,
        "title": report.title,
        "description": report.shown_description(),
        "format": report.format(),
        "edited_at": report.edited_at.map(iso),
        "editable": report.is_editable_by(reporter),
        "status": report.status,
        "created_at": iso(report.created_at),
        "page_url": page.filter(|address| !address.trim().is_empty()),
        "closed_at": closed_at(&report).await?.map(iso),
        "attachments": attachments(&report.attachments)?,
        "comments": comments,
        "asked_at": report.asked_at().map(iso),
        "confirmed": report.reporter_answer == Some(ReporterAnswer::Fixed),
        "read_before": iso(report.reporter_read_at.unwrap_or(report.created_at)),
    }))
}

fn public_comment(
    comment: &FeedbackComment,
    report: &FeedbackItem,
    reporter: &CurrentUser,
) -> laravel::Result<Value> {
    let is_reply = comment.author_role == AuthorRole::Reporter;

    Ok(json!({
        "id": comment.id,
        "role": comment.author_role,
        "mine": comment.is_written_by(reporter),
        "body": comment.body,
        "format": comment.format(),
        "edited_at": comment.edited_at.map(iso),
        "editable": is_reply && comment.is_editable_by(reporter, report),
        "created_at": iso(comment.created_at),
        "attachments": attachments(&comment.attachments)?,
    }))
}

async fn closed_at(report: &FeedbackItem) -> laravel::Result<Option<Timestamp>> {
    if !matches!(report.status, Status::Closed | Status::Declined) {
        return Ok(None);
    }

    FeedbackActivity::query()
        .filter(FeedbackActivity::feedback_item_id.eq(report.id))
        .filter(FeedbackActivity::action.eq(ActivityAction::StatusChanged))
        .latest(FeedbackActivity::created_at)
        .value(FeedbackActivity::created_at)
        .await
}

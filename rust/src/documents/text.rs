use laravel::prelude::*;
use serde_json::{Value, json};

use super::attachment::attachments;
use crate::models::{FeedbackAttachment, FeedbackComment, FeedbackItem};
use crate::time::iso;

// Only the text and its files, for the person who has edited it.
pub async fn report(id: i64) -> laravel::Result<Value> {
    let mut report = FeedbackItem::find_or_fail(id).await?;
    report
        .load(FeedbackItem::attachments.query(|files| files.order_by(FeedbackAttachment::id)))
        .await?;

    Ok(json!({
        "id": report.id,
        "title": report.title,
        "description": report.shown_description(),
        "format": report.format(),
        "edited_at": report.edited_at.map(iso),
        "attachments": attachments(&report.attachments)?,
    }))
}

pub async fn comment(id: i64) -> laravel::Result<Value> {
    let mut comment = FeedbackComment::find_or_fail(id).await?;
    comment
        .load(FeedbackComment::attachments.query(|files| files.order_by(FeedbackAttachment::id)))
        .await?;

    Ok(json!({
        "id": comment.id,
        "body": comment.body,
        "format": comment.format(),
        "edited_at": comment.edited_at.map(iso),
        "attachments": attachments(&comment.attachments)?,
    }))
}

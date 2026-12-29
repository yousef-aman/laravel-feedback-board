use laravel::db::{self, Condition};
use laravel::model::update;
use laravel::prelude::*;
use laravel::time::Timestamp;

use crate::current_user::CurrentUser;
use crate::files;
use crate::inline_images::mentioned;
use crate::models::{FeedbackAttachment, FeedbackComment, FeedbackItem, TextFormat};
use crate::time::iso;

#[derive(Debug, thiserror::Error, laravel::errors::Status)]
#[status(409)]
pub enum NotEdited {
    #[error("The texts of this report can't be changed any more.")]
    Closed,
    #[error("The text was changed in another window.")]
    Changed,
}

// What the author wrote now. `seen` is the `edited_at` of the text that they started from.
pub struct Edit<'a> {
    pub text: Option<&'a str>,
    pub format: TextFormat,
    pub seen: Option<&'a str>,
}

pub async fn edit_report(
    id: i64,
    title: &str,
    description: Edit<'_>,
    reporter: &CurrentUser,
) -> laravel::Result<()> {
    let Edit { text, format, seen } = description;

    db::transaction(async |_| {
        let mut report = FeedbackItem::locked_for(reporter, id).await?;
        check(&report, report.edited_at.map(iso).as_deref(), seen)?;

        let format = text.and_then(|_| format.stored());
        let is_same = report.title == title
            && report.description.as_deref() == text
            && report.description_format == format;
        if !is_same {
            update!(report {
                title,
                description: text,
                description_format: format,
                edited_at: Some(time_after(report.edited_at)),
            })
            .await?;
        }

        delete_pictures(
            FeedbackAttachment::feedback_item_id.eq(id)
                & FeedbackAttachment::feedback_comment_id.is_null(),
            text.unwrap_or_default(),
        )
        .await
    })
    .await
}

pub async fn edit_comment(
    id: i64,
    report_id: i64,
    body: Edit<'_>,
    author: &CurrentUser,
) -> laravel::Result<()> {
    let Edit { text, format, seen } = body;
    let text = text.unwrap_or_default();

    db::transaction(async |_| {
        let report = FeedbackItem::locked(report_id).await?;
        let mut comment = FeedbackComment::find_or_fail(id).await?;
        // They can be forgotten since they were allowed to.
        if !comment.is_written_by(author) {
            laravel::abort!(403);
        }
        check(&report, comment.edited_at.map(iso).as_deref(), seen)?;

        let format = format.stored();
        if comment.body != text || comment.body_format != format {
            update!(comment {
                body: text,
                body_format: format,
                edited_at: Some(time_after(comment.edited_at)),
            })
            .await?;
        }

        delete_pictures(FeedbackAttachment::feedback_comment_id.eq(id), text).await
    })
    .await
}

fn check(
    report: &FeedbackItem,
    edited_at: Option<&str>,
    seen: Option<&str>,
) -> laravel::Result<()> {
    if !report.takes_edits() {
        Err(NotEdited::Closed)?;
    }
    if edited_at != seen {
        Err(NotEdited::Changed)?;
    }

    Ok(())
}

// Another window tells two edits apart by the second only.
fn time_after(last: Option<Timestamp>) -> Timestamp {
    let now = laravel::now().timestamp();

    match last {
        Some(last) if now.as_second() <= last.as_second() => last + 1.seconds(),
        _ => now,
    }
}

// Those that were taken out of the text. A file beside it stays.
async fn delete_pictures(files_of_the_text: Condition, text: &str) -> laravel::Result<()> {
    files::delete_attachments(
        files_of_the_text
            & FeedbackAttachment::inline_key.is_not_null()
            & FeedbackAttachment::inline_key.is_not_in(mentioned(text)),
    )
    .await
}

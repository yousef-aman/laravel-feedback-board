use std::collections::HashMap;

use laravel::db;

use crate::files::IMAGES;
use crate::models::FeedbackAttachment;

// A report shows its first picture. One in a comment isn't the report's own, and one that is named
// like another file is only downloaded.
pub async fn of_every_report() -> laravel::Result<HashMap<i64, FeedbackAttachment>> {
    let first = db::table("feedback_attachments")
        .select([db::col("id").min()])
        .filter(FeedbackAttachment::feedback_comment_id.is_null())
        .filter(FeedbackAttachment::mime.is_in(IMAGES.map(|(_, mime)| mime)))
        .group_by([FeedbackAttachment::feedback_item_id]);
    let covers = FeedbackAttachment::query()
        .filter(FeedbackAttachment::id.is_in(first))
        .get()
        .await?;

    Ok(covers
        .into_iter()
        .filter(FeedbackAttachment::is_image)
        .map(|file| (file.feedback_item_id, file))
        .collect())
}

// The same for the files of one report, by ID.
pub fn among(files: &[FeedbackAttachment]) -> Option<&FeedbackAttachment> {
    files
        .iter()
        .find(|file| {
            let mime = file.mime.as_deref();

            file.feedback_comment_id.is_none()
                && IMAGES.iter().any(|(_, image)| mime == Some(image))
        })
        .filter(|file| file.is_image())
}

#[cfg(test)]
mod tests {
    use laravel::model::create;

    use super::*;
    use crate::models::{FeedbackComment, FeedbackItem};
    use crate::support::create;

    #[laravel::test(app = create)]
    async fn the_cover_is_the_first_picture_of_the_report_itself() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let comment = FeedbackComment::factory().on(&report).create().await?;
        for (name, mime, comment_id) in [
            ("log.txt", "text/plain", None),
            ("logo.svg", "image/svg+xml", None),
            ("comment.png", "image/png", Some(comment.id)),
            ("first.JPG", "image/jpeg", None),
            ("second.png", "image/png", None),
        ] {
            create!(FeedbackAttachment::factory().on(&report) {
                feedback_comment_id: comment_id,
                original_name: name,
                mime,
            })
            .await?;
        }

        let covers = of_every_report().await?;

        assert_eq!(covers[&report.id].original_name, "first.JPG");
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_picture_that_is_only_downloaded_is_no_cover() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        for name in ["page.html", "screen.png"] {
            create!(FeedbackAttachment::factory().on(&report) { original_name: name }).await?;
        }

        assert!(of_every_report().await?.is_empty());
        Ok(())
    }
}

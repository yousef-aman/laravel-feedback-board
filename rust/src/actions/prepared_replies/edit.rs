use laravel::model::update;
use laravel::time::Timestamp;

use super::approve::mark_approved;
use super::change;
use crate::current_user::CurrentUser;
use crate::files;
use crate::models::{FeedbackPreparedReply, PreparedReplyState, ReplyImage, Via};

pub async fn edit(
    reply: &FeedbackPreparedReply,
    body: &str,
    editor: &CurrentUser,
    seen: &str,
) -> laravel::Result<()> {
    change(reply, Some(seen), async |_, mut reply| {
        update!(reply { body }).await?;
        // The approval was for the other text.
        if reply.state == PreparedReplyState::Approved {
            mark_approved(&mut reply, editor, Via::Board).await?;
        }

        Ok(())
    })
    .await
}

pub async fn discard(reply: &FeedbackPreparedReply, seen: &str) -> laravel::Result<()> {
    change(reply, Some(seen), async |_, reply| throw_away(reply).await).await
}

// The caller has locked the report and acts alone on its replies.
pub async fn discard_waiting(report_id: i64) -> laravel::Result<()> {
    let waiting = FeedbackPreparedReply::query()
        .filter(FeedbackPreparedReply::feedback_item_id.eq(report_id))
        .filter(FeedbackPreparedReply::waiting())
        .get()
        .await?;
    for reply in waiting {
        throw_away(reply).await?;
    }

    Ok(())
}

pub(super) async fn throw_away(mut reply: FeedbackPreparedReply) -> laravel::Result<()> {
    let image = reply.image.clone();
    update!(reply {
        state: PreparedReplyState::Discarded,
        image: ReplyImage::default(),
        upload_token_hash: None::<String>,
        upload_expires_at: None::<Timestamp>,
    })
    .await?;

    delete_file(image).await
}

pub(super) async fn delete_file(image: ReplyImage) -> laravel::Result<()> {
    match image.disk.zip(image.path) {
        Some((disk, path)) => files::delete_after_commit(disk, path).await,
        None => Ok(()),
    }
}

#[cfg(all(test, feature = "mcp"))]
mod tests {
    use laravel::model::{create, update};
    use laravel::testing::prelude::*;
    use laravel::{Application, storage};

    use super::*;
    use crate::factories::developer;
    use crate::models::{FeedbackItem, PreparedReplyState, ReplyImage, Via};
    use crate::support::create;

    #[laravel::test(app = create)]
    async fn an_edited_draft_is_still_a_draft() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .create()
            .await?;

        edit(&reply, "Two.", &developer().await?, &reply.fingerprint()).await?;

        let saved = reply.fresh().await?.unwrap();
        assert_eq!(saved.body, "Two.");
        assert_eq!(saved.state, PreparedReplyState::Draft);
        assert_eq!(saved.approved_by_id, None);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn the_editor_of_an_approved_reply_approves_the_new_text(
        app: Application,
    ) -> laravel::Result<()> {
        let [first, editor] = [developer().await?, developer().await?];
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .approved_by(&first, Via::Terminal)
            .create()
            .await?;
        app.travel(1.hour());
        app.freeze_second();

        edit(&reply, "Two.", &editor, &reply.fingerprint()).await?;

        let saved = reply.fresh().await?.unwrap();
        assert_eq!(saved.body, "Two.");
        assert_eq!(saved.state, PreparedReplyState::Approved);
        assert_eq!(saved.approved_by_id, Some(editor.id));
        assert_eq!(saved.approved_via, Some(Via::Board));
        assert_eq!(saved.approved_at, Some(laravel::now().timestamp()));
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_discarded_reply_keeps_no_image() -> laravel::Result<()> {
        let disk = storage::fake("local")?;
        disk.put("1/after.png", "a picture").await?;
        disk.put("1/other.png", "a picture").await?;
        let report = FeedbackItem::factory().create().await?;
        let reply = create!(
            FeedbackPreparedReply::factory().on(&report).with_image("1/after.png") {
                upload_token_hash: Some("a".repeat(64)),
                upload_expires_at: Some(laravel::now()),
            }
        )
        .await?;

        discard(&reply, &reply.fingerprint()).await?;

        let saved = reply.fresh().await?.unwrap();
        assert_eq!(saved.state, PreparedReplyState::Discarded);
        assert_eq!(saved.image, ReplyImage::default());
        assert_eq!(saved.upload_token_hash, None);
        assert_eq!(saved.upload_expires_at, None);
        assert!(disk.missing("1/after.png").await?);
        assert!(disk.exists("1/other.png").await?);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_disk_that_fails_keeps_no_reply_waiting() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let mut reply = FeedbackPreparedReply::factory()
            .on(&report)
            .with_image("after.png")
            .create()
            .await?;
        update!(reply {
            image: ReplyImage {
                disk: Some("no-such-disk".to_owned()),
                ..reply.image.clone()
            }
        })
        .await?;

        discard(&reply, &reply.fingerprint()).await?;

        let saved = reply.fresh().await?.unwrap();
        assert_eq!(saved.state, PreparedReplyState::Discarded);
        assert_eq!(saved.image, ReplyImage::default());
        Ok(())
    }
}

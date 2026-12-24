use laravel::model::update;
use laravel::prelude::*;
use laravel::time::Timestamp;
use laravel::{str, task};

use super::edit::delete_file;
use super::{Problem, alone, back_to_draft, change};
use crate::actions::agent_keys::hash;
use crate::files::{self, Upload};
use crate::models::{FeedbackItem, FeedbackPreparedReply, PreparedReplyState, ReplyImage};

pub const TOKEN_MINUTES: i64 = 10;

// Returns the token for one upload. A person has to see the image, so the reply is a draft again.
pub async fn ask_for_image(reply: &FeedbackPreparedReply) -> laravel::Result<String> {
    let token = str::random(40);
    change(reply, None, async |_, mut reply| {
        back_to_draft(FeedbackPreparedReply::id.eq(reply.id)).await?;

        update!(reply {
            upload_token_hash: Some(hash(&token)),
            upload_expires_at: Some(laravel::now() + TOKEN_MINUTES.minutes()),
        })
        .await
    })
    .await?;

    Ok(token)
}

pub fn takes_image(reply: &FeedbackPreparedReply, token: &str) -> bool {
    let now: Timestamp = laravel::now().into();

    reply.state == PreparedReplyState::Draft
        && reply.upload_token_hash == Some(hash(token))
        && reply.upload_expires_at.is_some_and(|until| until > now)
}

pub async fn add_image(
    reply: &FeedbackPreparedReply,
    token: String,
    upload: Upload,
) -> laravel::Result<()> {
    let (id, report_id) = (reply.id, reply.feedback_item_id);
    let store = async move || {
        files::store_with(report_id, upload, async |file| {
            FeedbackItem::locked(report_id).await?;
            let mut reply = FeedbackPreparedReply::query()
                .lock_for_update()
                .find_or_fail(id)
                .await?;
            if !takes_image(&reply, &token) {
                Err(Problem::NotWaiting)?;
            }

            let old = reply.image.clone();
            let extension = file.path.rsplit_once('.').map_or("", |(_, last)| last);
            update!(reply {
                image: ReplyImage {
                    disk: Some(file.disk.clone()),
                    path: Some(file.path.clone()),
                    // The reporter downloads it, so its name isn't one that the agent chose.
                    name: Some(format!("after.{extension}")),
                    mime: Some(file.mime.clone()),
                    size: Some(file.size),
                },
                upload_token_hash: None::<String>,
                upload_expires_at: None::<Timestamp>,
            })
            .await?;

            delete_file(old).await
        })
        .await
    };

    // A client that goes away in the middle would leave a file without a reply.
    task::spawn(async move { alone(report_id, store).await }).await?
}

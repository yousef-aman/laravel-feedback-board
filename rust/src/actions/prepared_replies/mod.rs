mod approve;
mod edit;
#[cfg(feature = "mcp")]
mod image;
#[cfg(feature = "mcp")]
mod prepare;
mod send;

use laravel::prelude::*;
use laravel::{cache, db};

use crate::NAMESPACE;
use crate::models::{FeedbackItem, FeedbackPreparedReply};
use edit::throw_away;
pub use {
    approve::{approve, back_to_draft, return_approvals_of_key},
    edit::{discard, discard_waiting, edit},
    send::send,
};
#[cfg(feature = "mcp")]
pub use {
    image::{TOKEN_MINUTES, add_image, ask_for_image, takes_image},
    prepare::{NewReply, prepare},
    send::release,
};

#[derive(Debug, PartialEq, Eq, thiserror::Error, laravel::errors::Status)]
#[status(409)]
pub enum Problem {
    #[error("The report is finished, so it takes no prepared reply.")]
    NotOpen,
    #[cfg(feature = "mcp")]
    #[error("The report already has an approved reply.")]
    ApprovedExists,
    #[error("This reply is no longer waiting.")]
    NotWaiting,
    #[error("The person who approved this reply may no longer manage the board.")]
    ApproverGone,
    #[cfg(feature = "mcp")]
    #[error("The reply on report {0} is a draft; a person has to approve it first.")]
    OnlyDraft(i64),
    #[error("A reply with an image is approved on the board only.")]
    HasImage,
    #[error("This reply changed since it was shown. Review it again.")]
    Changed,
}

// Two people who act on the replies of one report at the same moment take turns.
pub async fn alone<T, Fut>(report_id: i64, work: impl FnOnce() -> Fut) -> laravel::Result<T>
where
    Fut: Future<Output = laravel::Result<T>>,
{
    cache::lock(&format!("{NAMESPACE}:prepared:{report_id}"), 10.seconds())?
        .block(5.seconds())
        // On the heap, because a debug build copies such a large future until the stack is full.
        .get(|| Box::pin(work()))
        .await
}

// `seen` is the fingerprint of the reply that the person decided about.
async fn change<T>(
    reply: &FeedbackPreparedReply,
    seen: Option<&str>,
    work: impl AsyncFnOnce(FeedbackItem, FeedbackPreparedReply) -> laravel::Result<T>,
) -> laravel::Result<T> {
    let report_id = reply.feedback_item_id;
    let done = alone(report_id, async || {
        db::transaction(async |_| {
            // The report first: ending it locks it too before it discards the reply.
            let report = FeedbackItem::locked(report_id).await?;
            let reply = FeedbackPreparedReply::query()
                .lock_for_update()
                .find_or_fail(reply.id)
                .await?;
            if !reply.is_waiting() {
                Err(Problem::NotWaiting)?;
            }
            if seen.is_some_and(|seen| seen != reply.fingerprint()) {
                Err(Problem::Changed)?;
            }
            if !report.status.is_open() {
                throw_away(reply).await?;
                // A value, because an error would undo the discarding.
                return Ok(Err(Problem::NotOpen));
            }

            work(report, reply).await.map(Ok)
        })
        .await
    })
    .await?;

    Ok(done?)
}

#[cfg(all(test, feature = "mcp"))]
mod tests {
    use std::sync::{Arc, Mutex};

    use laravel::cache::LockTimeout;
    use laravel::model::{create, update};
    use laravel::storage;

    use super::*;
    use crate::current_user::CurrentUser;
    use crate::factories::developer;
    use crate::models::{FeedbackComment, PreparedReplyState, Status, Via};
    use crate::support::create;

    #[derive(Clone, Copy, Debug, PartialEq, Eq)]
    enum Act {
        Approve,
        Edit,
        Send,
        Release,
        Discard,
    }

    const ACTS: [Act; 5] = [
        Act::Approve,
        Act::Edit,
        Act::Send,
        Act::Release,
        Act::Discard,
    ];

    impl Act {
        async fn on(
            self,
            reply: &FeedbackPreparedReply,
            seen: &str,
            person: &CurrentUser,
        ) -> laravel::Result<()> {
            match self {
                Self::Approve => approve(reply, person, Via::Board, seen).await,
                Self::Edit => edit(reply, "Edited.", person, seen).await,
                Self::Send => send(reply, person, Via::Board, seen).await,
                Self::Release => release(reply, Via::Board).await,
                Self::Discard => discard(reply, seen).await,
            }
        }
    }

    #[laravel::test(app = create)]
    async fn a_reply_that_no_longer_waits_stays_as_it_is() -> laravel::Result<()> {
        let omar = developer().await?;

        for act in ACTS {
            for state in [PreparedReplyState::Sent, PreparedReplyState::Discarded] {
                let report = FeedbackItem::factory().create().await?;
                let reply = FeedbackPreparedReply::factory()
                    .on(&report)
                    .approved_by(&omar, Via::Board)
                    .create()
                    .await?;
                let mut now = reply.clone();
                update!(now { state }).await?;

                let refused = act.on(&reply, &now.fingerprint(), &omar).await.unwrap_err();

                assert_eq!(
                    refused.downcast_ref(),
                    Some(&Problem::NotWaiting),
                    "{act:?}"
                );
                assert_eq!(reply.fresh().await?.unwrap().state, state, "{act:?}");
                assert_eq!(report.fresh().await?.unwrap().status, Status::New);
            }
        }
        assert_eq!(FeedbackComment::query().count().await?, 0);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_reply_that_changed_since_it_was_seen_stays_as_it_is() -> laravel::Result<()> {
        let omar = developer().await?;

        for act in ACTS.into_iter().filter(|act| *act != Act::Release) {
            // The text is compared first, so a finished report doesn't discard the reply either.
            for status in [Status::New, Status::Closed] {
                let report = create!(FeedbackItem::factory() { status }).await?;
                let reply = FeedbackPreparedReply::factory()
                    .on(&report)
                    .create()
                    .await?;
                let mut now = reply.clone();
                update!(now {
                    body: "Changed meanwhile."
                })
                .await?;

                let refused = act
                    .on(&reply, &reply.fingerprint(), &omar)
                    .await
                    .unwrap_err();

                assert_eq!(refused.downcast_ref(), Some(&Problem::Changed), "{act:?}");
                let saved = reply.fresh().await?.unwrap();
                assert_eq!(saved.state, PreparedReplyState::Draft, "{act:?}");
                assert_eq!(saved.body, "Changed meanwhile.", "{act:?}");
                assert_eq!(report.fresh().await?.unwrap().status, status);
            }
        }
        assert_eq!(FeedbackComment::query().count().await?, 0);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_reply_on_a_finished_report_is_discarded() -> laravel::Result<()> {
        let disk = storage::fake("local")?;
        let omar = developer().await?;

        for act in ACTS {
            for status in [Status::Resolved, Status::Closed, Status::Declined] {
                let report = create!(FeedbackItem::factory() { status }).await?;
                disk.put("after.png", "a picture").await?;
                let reply = FeedbackPreparedReply::factory()
                    .on(&report)
                    .approved_by(&omar, Via::Board)
                    .with_image("after.png")
                    .create()
                    .await?;

                let refused = act
                    .on(&reply, &reply.fingerprint(), &omar)
                    .await
                    .unwrap_err();

                assert_eq!(refused.downcast_ref(), Some(&Problem::NotOpen), "{act:?}");
                let saved = reply.fresh().await?.unwrap();
                assert_eq!(saved.state, PreparedReplyState::Discarded, "{act:?}");
                assert_eq!(saved.image.path, None, "{act:?}");
                assert!(disk.missing("after.png").await?, "{act:?}");
                assert_eq!(report.fresh().await?.unwrap().status, status);
            }
        }
        assert_eq!(FeedbackComment::query().count().await?, 0);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn two_people_never_act_on_the_replies_of_a_report_at_once() -> laravel::Result<()> {
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .approved_by(&omar, Via::Board)
            .create()
            .await?;
        let seen = reply.fingerprint();
        let name = format!("feedback-board:prepared:{}", report.id);
        let somebody = cache::lock(&name, 1.minute())?;
        assert!(somebody.acquire().await?);

        let [approve, edit, send, release, discard] = ACTS.map(|act| act.on(&reply, &seen, &omar));
        let refused = tokio::join!(approve, edit, send, release, discard);

        for refused in [refused.0, refused.1, refused.2, refused.3, refused.4] {
            assert!(refused.unwrap_err().is::<LockTimeout>());
        }
        assert_eq!(reply.fresh().await?.unwrap().fingerprint(), seen);

        somebody.release().await?;
        Act::Send.on(&reply, &seen, &omar).await?;

        assert!(!somebody.is_locked().await?);
        assert_eq!(FeedbackComment::query().count().await?, 1);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_reply_is_read_after_its_report_is_locked() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .create()
            .await?;
        let read: Arc<Mutex<Vec<&str>>> = Arc::default();
        db::listen({
            let read = Arc::clone(&read);
            move |query| {
                let tables = ["feedback_items", "feedback_prepared_replies"];
                if let Some(table) = tables.iter().find(|table| query.sql.contains(*table)) {
                    read.lock().unwrap().push(table);
                }
            }
        });

        discard(&reply, &reply.fingerprint()).await?;

        assert_eq!(
            read.lock().unwrap()[..2],
            ["feedback_items", "feedback_prepared_replies"]
        );
        Ok(())
    }
}

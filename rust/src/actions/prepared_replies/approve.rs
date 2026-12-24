use laravel::db::Condition;
use laravel::model::update;
use laravel::time::Timestamp;

use super::{Problem, change};
use crate::actions::reports;
use crate::current_user::CurrentUser;
use crate::models::{FeedbackPreparedReply, PreparedReplyState, Status, Via};

pub async fn approve(
    reply: &FeedbackPreparedReply,
    approver: &CurrentUser,
    via: Via,
    seen: &str,
) -> laravel::Result<()> {
    change(reply, Some(seen), async |mut report, mut reply| {
        mark_approved(&mut reply, approver, via).await?;

        let is_waiting = matches!(report.status, Status::New | Status::InReview);
        if reply.outcome == Status::Resolved && is_waiting {
            reports::change_status(&mut report, Status::InProgress, approver, None).await?;
        }

        Ok(())
    })
    .await
}

pub(super) async fn mark_approved(
    reply: &mut FeedbackPreparedReply,
    approver: &CurrentUser,
    via: Via,
) -> laravel::Result<()> {
    // Nobody sees an image in a terminal.
    if via == Via::Terminal && reply.image.path.is_some() {
        Err(Problem::HasImage)?;
    }

    update!(reply {
        state: PreparedReplyState::Approved,
        approved_by_type: Some(&approver.kind),
        approved_by_id: Some(&approver.id),
        approved_via: Some(via),
        approved_at: Some(laravel::now()),
    })
    .await
}

pub async fn back_to_draft(which: Condition) -> laravel::Result<()> {
    let waiting = FeedbackPreparedReply::query().filter(FeedbackPreparedReply::waiting() & which);
    update!(waiting {
        state: PreparedReplyState::Draft,
        approved_by_type: None::<String>,
        approved_by_id: None::<String>,
        approved_via: None::<Via>,
        approved_at: None::<Timestamp>,
    })
    .await?;

    Ok(())
}

// Once the key is revoked, a person decides about the replies that wait.
pub async fn return_approvals_of_key(key_id: i64) -> laravel::Result<()> {
    back_to_draft(
        FeedbackPreparedReply::agent_key_id.eq(key_id)
            & FeedbackPreparedReply::approved_via.eq(Via::Terminal),
    )
    .await
}

#[cfg(all(test, feature = "mcp"))]
mod tests {
    use laravel::model::create;
    use laravel::{Application, event};

    use super::*;
    use crate::actions::prepared_replies::{Problem, release, send};
    use crate::events::{FeedbackReplied, FeedbackStatusChanged};
    use crate::factories::developer;
    use crate::models::{
        FeedbackActivity, FeedbackAgentKey, FeedbackItem, PreparedReplyState, Status,
    };
    use crate::support::create;

    #[laravel::test(app = create)]
    async fn an_approved_fix_puts_its_report_in_progress(app: Application) -> laravel::Result<()> {
        app.freeze_second();
        let omar = developer().await?;

        for status in [Status::New, Status::InReview] {
            let events = event::fake();
            let report = create!(FeedbackItem::factory() { status }).await?;
            let reply = FeedbackPreparedReply::factory()
                .on(&report)
                .create()
                .await?;

            approve(&reply, &omar, Via::Terminal, &reply.fingerprint()).await?;

            let saved = reply.fresh().await?.unwrap();
            assert_eq!(saved.state, PreparedReplyState::Approved);
            assert_eq!(saved.approved_by_type.as_deref(), Some("user"));
            assert_eq!(saved.approved_by_id.as_ref(), Some(&omar.id));
            assert_eq!(saved.approved_via, Some(Via::Terminal));
            assert_eq!(saved.approved_at, Some(laravel::now().timestamp()));
            assert_eq!(
                report.fresh().await?.unwrap().status,
                Status::InProgress,
                "{status:?}"
            );
            events.assert_not_dispatched::<FeedbackReplied>();
            events.assert_dispatched_where::<FeedbackStatusChanged>(|event| {
                event.report_id == report.id
                    && event.actor_id == omar.id
                    && event.reply_id.is_none()
            });
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn an_approval_moves_no_other_report() -> laravel::Result<()> {
        let omar = developer().await?;

        for (status, outcome) in [
            (Status::InProgress, Status::Resolved),
            (Status::New, Status::Declined),
            (Status::New, Status::Closed),
        ] {
            let report = create!(FeedbackItem::factory() { status }).await?;
            let reply = create!(FeedbackPreparedReply::factory().on(&report) { outcome }).await?;

            approve(&reply, &omar, Via::Board, &reply.fingerprint()).await?;

            assert_eq!(
                reply.fresh().await?.unwrap().state,
                PreparedReplyState::Approved
            );
            assert_eq!(report.fresh().await?.unwrap().status, status);
        }
        assert_eq!(FeedbackActivity::query().count().await?, 0);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_reply_with_an_image_is_approved_on_the_board_only() -> laravel::Result<()> {
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .with_image("after.png")
            .create()
            .await?;
        let seen = reply.fingerprint();

        for refused in [
            approve(&reply, &omar, Via::Terminal, &seen).await,
            send(&reply, &omar, Via::Terminal, &seen).await,
        ] {
            assert_eq!(
                refused.unwrap_err().downcast_ref(),
                Some(&Problem::HasImage)
            );
            let saved = reply.fresh().await?.unwrap();
            assert_eq!(saved.state, PreparedReplyState::Draft);
            assert_eq!(saved.approved_at, None);
            assert_eq!(report.fresh().await?.unwrap().status, Status::New);
        }

        approve(&reply, &omar, Via::Board, &seen).await?;
        // The approval on the board is enough to send the reply from anywhere.
        release(&reply, Via::Terminal).await?;

        assert_eq!(
            reply.fresh().await?.unwrap().state,
            PreparedReplyState::Sent
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn only_what_a_key_approved_waits_for_a_person_again() -> laravel::Result<()> {
        let omar = developer().await?;
        let revoked = FeedbackAgentKey::factory().create().await?;
        let other = FeedbackAgentKey::factory().create().await?;
        let report = FeedbackItem::factory().create().await?;
        let approved = async |key: &FeedbackAgentKey, via, state| {
            create!(FeedbackPreparedReply::factory().on(&report).approved_by(&omar, via) {
                agent_key_id: Some(key.id),
                state,
            })
            .await
        };
        let by_key = approved(&revoked, Via::Terminal, PreparedReplyState::Approved).await?;
        let others = [
            approved(&revoked, Via::Board, PreparedReplyState::Approved).await?,
            approved(&revoked, Via::Terminal, PreparedReplyState::Sent).await?,
            approved(&revoked, Via::Terminal, PreparedReplyState::Discarded).await?,
            approved(&other, Via::Terminal, PreparedReplyState::Approved).await?,
        ];

        return_approvals_of_key(revoked.id).await?;

        let by_key = by_key.fresh().await?.unwrap();
        assert_eq!(by_key.state, PreparedReplyState::Draft);
        assert_eq!(by_key.approved_by_type, None);
        assert_eq!(by_key.approved_by_id, None);
        assert_eq!(by_key.approved_via, None);
        assert_eq!(by_key.approved_at, None);
        for reply in others {
            let saved = reply.fresh().await?.unwrap();
            assert_eq!(saved.fingerprint(), reply.fingerprint());
        }
        Ok(())
    }
}

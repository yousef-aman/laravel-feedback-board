use laravel::db;
use laravel::model::create;

use super::{Problem, alone, discard_waiting};
use crate::models::{
    FeedbackAgentKey, FeedbackItem, FeedbackPreparedReply, PreparedReplyState, ReplyImage, Status,
};

pub struct NewReply<'a> {
    pub outcome: Status,
    pub body: &'a str,
    pub commit: Option<&'a str>,
    pub replaces_approved: bool,
}

pub async fn prepare(
    report_id: i64,
    key: &FeedbackAgentKey,
    new: NewReply<'_>,
) -> laravel::Result<FeedbackPreparedReply> {
    let prepared = alone(report_id, async || {
        db::transaction(async |_| {
            let report = FeedbackItem::locked(report_id).await?;
            if !report.status.is_open() {
                discard_waiting(report_id).await?;
                // A value, because an error would undo the discarding.
                return Ok(Err(Problem::NotOpen));
            }
            if !new.replaces_approved && has_approved(report_id).await? {
                Err(Problem::ApprovedExists)?;
            }

            discard_waiting(report_id).await?;
            create!(FeedbackPreparedReply {
                feedback_item_id: report_id,
                outcome: new.outcome,
                body: new.body,
                state: PreparedReplyState::Draft,
                commit_sha: new.commit,
                agent_key_id: Some(key.id),
                agent_key_name: &key.name,
                prepared_by_type: &key.owner_type,
                prepared_by_id: &key.owner_id,
                image: ReplyImage::default(),
            })
            .await
            .map(Ok)
        })
        .await
    })
    .await?;

    Ok(prepared?)
}

async fn has_approved(report_id: i64) -> laravel::Result<bool> {
    FeedbackPreparedReply::query()
        .filter(FeedbackPreparedReply::feedback_item_id.eq(report_id))
        .filter(FeedbackPreparedReply::state.eq(PreparedReplyState::Approved))
        .exists()
        .await
}

#[cfg(test)]
mod tests {
    use laravel::cache::{self, LockTimeout};
    use laravel::event;
    use laravel::testing::prelude::*;

    use super::*;
    use crate::actions::prepared_replies::Problem;
    use crate::events::{FeedbackReplied, FeedbackStatusChanged};
    use crate::factories::developer;
    use crate::models::{FeedbackComment, FeedbackItem, Via};
    use crate::support::create;

    const NEW: NewReply<'_> = NewReply {
        outcome: Status::Resolved,
        body: "Fixed.",
        commit: None,
        replaces_approved: false,
    };

    #[laravel::test(app = create)]
    async fn only_developers_see_a_draft() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let key = FeedbackAgentKey::factory().create().await?;
        let events = event::fake();

        let reply = prepare(
            report.id,
            &key,
            NewReply {
                outcome: Status::Declined,
                commit: Some("0f1e2d3c"),
                ..NEW
            },
        )
        .await?
        .fresh()
        .await?
        .unwrap();

        assert_eq!(reply.feedback_item_id, report.id);
        assert_eq!(reply.outcome, Status::Declined);
        assert_eq!(reply.body, "Fixed.");
        assert_eq!(reply.state, PreparedReplyState::Draft);
        assert_eq!(reply.commit_sha.as_deref(), Some("0f1e2d3c"));
        assert_eq!(reply.agent_key_id, Some(key.id));
        assert_eq!(reply.agent_key_name, "laptop");
        assert_eq!(reply.prepared_by_type, "user");
        assert_eq!(reply.prepared_by_id, "7");
        assert_eq!(reply.approved_by_id, None);

        let same = report.fresh().await?.unwrap();
        assert_eq!(same.status, Status::New);
        assert_eq!(same.reporter_activity_at, None);
        assert_eq!(FeedbackComment::query().count().await?, 0);
        events.assert_not_dispatched::<FeedbackReplied>();
        events.assert_not_dispatched::<FeedbackStatusChanged>();
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_report_has_one_waiting_reply() -> laravel::Result<()> {
        let [report, other] = [
            FeedbackItem::factory().create().await?,
            FeedbackItem::factory().create().await?,
        ];
        let key = FeedbackAgentKey::factory().create().await?;
        let elsewhere = prepare(other.id, &key, NEW).await?;

        let first = prepare(report.id, &key, NEW).await?;
        let second = prepare(report.id, &key, NEW).await?;

        assert_eq!(
            first.fresh().await?.unwrap().state,
            PreparedReplyState::Discarded
        );
        for reply in [second, elsewhere] {
            assert_eq!(
                reply.fresh().await?.unwrap().state,
                PreparedReplyState::Draft
            );
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn an_approved_reply_is_replaced_only_on_purpose() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let key = FeedbackAgentKey::factory().create().await?;
        let approved = FeedbackPreparedReply::factory()
            .on(&report)
            .approved_by(&developer().await?, Via::Board)
            .create()
            .await?;

        let refused = prepare(report.id, &key, NEW).await.unwrap_err();

        assert_eq!(refused.downcast_ref(), Some(&Problem::ApprovedExists));
        assert_eq!(
            approved.fresh().await?.unwrap().state,
            PreparedReplyState::Approved
        );

        let new = NewReply {
            replaces_approved: true,
            ..NEW
        };
        let draft = prepare(report.id, &key, new).await?;

        assert_eq!(draft.state, PreparedReplyState::Draft);
        assert_eq!(
            approved.fresh().await?.unwrap().state,
            PreparedReplyState::Discarded
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_finished_report_takes_no_reply() -> laravel::Result<()> {
        let key = FeedbackAgentKey::factory().create().await?;

        for status in [Status::Resolved, Status::Closed, Status::Declined] {
            let report = create!(FeedbackItem::factory() { status }).await?;
            let left_over = FeedbackPreparedReply::factory()
                .on(&report)
                .create()
                .await?;

            let refused = prepare(report.id, &key, NEW).await.unwrap_err();

            assert_eq!(refused.downcast_ref(), Some(&Problem::NotOpen));
            let replies = FeedbackPreparedReply::query()
                .filter(FeedbackPreparedReply::feedback_item_id.eq(report.id))
                .get()
                .await?;
            assert_eq!(replies.len(), 1);
            assert_eq!(replies[0].id, left_over.id);
            assert_eq!(replies[0].state, PreparedReplyState::Discarded);
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn nothing_is_prepared_while_somebody_acts_on_a_reply() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let key = FeedbackAgentKey::factory().create().await?;
        let name = format!("feedback-board:prepared:{}", report.id);
        assert!(cache::lock(&name, 1.minute())?.acquire().await?);

        let refused = prepare(report.id, &key, NEW).await.unwrap_err();

        assert!(refused.is::<LockTimeout>());
        assert_eq!(FeedbackPreparedReply::query().count().await?, 0);
        Ok(())
    }
}

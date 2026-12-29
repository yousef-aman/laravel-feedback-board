use laravel::model::{create, update};
use laravel::prelude::*;

use super::approve::mark_approved;
use super::{Problem, back_to_draft, change};
use crate::actions::comments::{self, NewComment};
use crate::actions::reports;
use crate::current_user::CurrentUser;
use crate::directory;
use crate::models::{
    AuthorRole, FeedbackAttachment, FeedbackComment, FeedbackItem, FeedbackPreparedReply,
    PreparedReplyState, ReplyImage, ReportPolicy, Status, TextFormat, Via,
};

pub async fn send(
    reply: &FeedbackPreparedReply,
    approver: &CurrentUser,
    via: Via,
    seen: &str,
) -> laravel::Result<()> {
    let sent = change(reply, Some(seen), async |report, mut reply| {
        mark_approved(&mut reply, approver, via).await?;

        deliver(report, reply, via).await
    })
    .await?;

    Ok(sent?)
}

// Sends what a developer approved before, as their reply.
pub async fn release(reply: &FeedbackPreparedReply, via: Via) -> laravel::Result<()> {
    let sent = change(reply, None, async |report, reply| {
        if reply.state == PreparedReplyState::Draft {
            Err(Problem::OnlyDraft(report.id))?;
        }

        deliver(report, reply, via).await
    })
    .await?;

    Ok(sent?)
}

async fn deliver(
    mut report: FeedbackItem,
    mut reply: FeedbackPreparedReply,
    via: Via,
) -> laravel::Result<Result<(), Problem>> {
    let Some(author) = approver(&reply).await? else {
        back_to_draft(FeedbackPreparedReply::id.eq(reply.id)).await?;
        // A value, because an error would undo that.
        return Ok(Err(Problem::ApproverGone));
    };

    let comment = comments::add_quietly(NewComment {
        report_id: report.id,
        author: &author,
        role: AuthorRole::Developer,
        body: &reply.body,
        format: TextFormat::Plain,
        is_internal: false,
    })
    .await?;
    attach(&reply.image, &comment).await?;
    reports::change_status(&mut report, reply.outcome, &author, Some(comment.id)).await?;

    // The same time as the resolution tells later that an agent wrote its reply.
    let sent_at = match report.resolved_at {
        Some(resolved_at) if reply.outcome == Status::Resolved => resolved_at,
        _ => laravel::now().timestamp(),
    };
    update!(reply {
        state: PreparedReplyState::Sent,
        sent_via: Some(via),
        sent_at: Some(sent_at),
        feedback_comment_id: Some(comment.id),
        image: ReplyImage::default(),
    })
    .await?;

    Ok(Ok(()))
}

// As the application knows them now, because their rights may have ended since.
async fn approver(reply: &FeedbackPreparedReply) -> laravel::Result<Option<CurrentUser>> {
    let (Some(kind), Some(id)) = (&reply.approved_by_type, &reply.approved_by_id) else {
        return Ok(None);
    };
    let Some(approver) = directory::find(kind, id).await? else {
        return Ok(None);
    };
    let may_manage = approver.can(ReportPolicy::manage, ()).await?;

    Ok(may_manage.then_some(approver))
}

async fn attach(image: &ReplyImage, comment: &FeedbackComment) -> laravel::Result<()> {
    let ReplyImage {
        disk: Some(disk),
        path: Some(path),
        name: Some(name),
        mime,
        size,
    } = image
    else {
        return Ok(());
    };

    create!(FeedbackAttachment {
        feedback_item_id: comment.feedback_item_id,
        feedback_comment_id: Some(comment.id),
        disk,
        path,
        original_name: name,
        mime: mime.as_ref(),
        size: size.unwrap_or_default(),
    })
    .await?;

    Ok(())
}

#[cfg(test)]
mod tests {
    use laravel::model::{create, update};
    use laravel::{Application, event, storage};

    use super::*;
    use crate::actions::prepared_replies::Problem;
    use crate::events::{FeedbackReplied, FeedbackStatusChanged};
    use crate::factories::developer;
    use crate::models::{
        AuthorRole, FeedbackAttachment, FeedbackComment, FeedbackItem, PreparedReplyState,
        ReplyImage, Status,
    };
    use crate::support::{User, create};

    #[laravel::test(app = create)]
    async fn a_reply_ends_its_report_with_one_comment() -> laravel::Result<()> {
        let dana = developer().await?;

        for (outcome, via) in [
            (Status::Resolved, Via::Board),
            (Status::Declined, Via::Board),
            (Status::Closed, Via::Terminal),
        ] {
            let events = event::fake();
            let report = FeedbackItem::factory().create().await?;
            let reply = create!(
                FeedbackPreparedReply::factory()
                    .on(&report)
                    .approved_by(&dana, Via::Board) { outcome }
            )
            .await?;

            release(&reply, via).await?;

            let comment =
                FeedbackComment::first_where(FeedbackComment::feedback_item_id.eq(report.id))
                    .await?
                    .unwrap();
            assert_eq!(comment.body, "Fixed.");
            assert_eq!(comment.author_role, AuthorRole::Developer);
            assert_eq!(comment.author_id.as_ref(), Some(&dana.id));
            assert!(!comment.is_internal);

            let ended = report.fresh().await?.unwrap();
            assert_eq!(ended.status, outcome);
            assert_eq!(ended.resolved_at.is_some(), outcome == Status::Resolved);

            let sent = reply.fresh().await?.unwrap();
            assert_eq!(sent.state, PreparedReplyState::Sent);
            assert_eq!(sent.feedback_comment_id, Some(comment.id));
            assert_eq!(sent.approved_by_id.as_ref(), Some(&dana.id));
            assert_eq!(sent.sent_via, Some(via));

            events.assert_dispatched_times::<FeedbackReplied>(1);
            events.assert_dispatched_where::<FeedbackReplied>(|event| {
                event.comment_id == comment.id && event.is_quiet
            });
            events.assert_dispatched_times::<FeedbackStatusChanged>(1);
            events.assert_dispatched_where::<FeedbackStatusChanged>(|event| {
                event.to == outcome
                    && event.actor_id == dana.id
                    && event.comment_id == Some(comment.id)
            });
        }
        assert_eq!(FeedbackComment::query().count().await?, 3);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn who_sends_a_reply_approves_it(app: Application) -> laravel::Result<()> {
        app.freeze_second();
        let [first, sender] = [developer().await?, developer().await?];
        let now = Some(laravel::now().timestamp());
        let draft = FeedbackPreparedReply::factory();
        let approved = FeedbackPreparedReply::factory().approved_by(&first, Via::Terminal);

        for reply in [draft, approved] {
            let report = FeedbackItem::factory().create().await?;
            let reply = reply.on(&report).create().await?;

            send(&reply, &sender, Via::Board, &reply.fingerprint()).await?;

            let sent = reply.fresh().await?.unwrap();
            assert_eq!(sent.state, PreparedReplyState::Sent);
            assert_eq!(sent.approved_by_type.as_deref(), Some("user"));
            assert_eq!(sent.approved_by_id.as_ref(), Some(&sender.id));
            assert_eq!(sent.approved_via, Some(Via::Board));
            assert_eq!(sent.approved_at, now);
            let comment = FeedbackComment::find_or_fail(sent.feedback_comment_id.unwrap()).await?;
            assert_eq!(comment.author_id.as_ref(), Some(&sender.id));
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_resolving_reply_has_the_time_of_the_resolution() -> laravel::Result<()> {
        let omar = developer().await?;

        for outcome in [Status::Resolved, Status::Declined] {
            let report = FeedbackItem::factory().create().await?;
            let reply = create!(FeedbackPreparedReply::factory().on(&report) { outcome }).await?;

            send(&reply, &omar, Via::Board, &reply.fingerprint()).await?;

            let sent = reply.fresh().await?.unwrap();
            assert!(sent.sent_at.is_some());
            if outcome == Status::Resolved {
                assert_eq!(sent.sent_at, report.fresh().await?.unwrap().resolved_at);
            }
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_draft_waits_for_an_approval() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .create()
            .await?;

        let refused = release(&reply, Via::Terminal).await.unwrap_err();

        assert_eq!(refused.downcast_ref(), Some(&Problem::OnlyDraft(report.id)));
        assert_eq!(
            refused.to_string(),
            format!(
                "The reply on report {} is a draft; a person has to approve it first.",
                report.id
            )
        );
        assert_eq!(
            reply.fresh().await?.unwrap().state,
            PreparedReplyState::Draft
        );
        assert_eq!(report.fresh().await?.unwrap().status, Status::New);
        assert_eq!(FeedbackComment::query().count().await?, 0);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn an_approval_ends_with_the_rights_of_the_approver() -> laravel::Result<()> {
        let mut demoted = User::factory().developer().create().await?;
        let deleted = User::factory().developer().create().await?;
        let gone = [
            CurrentUser::from(&demoted),
            CurrentUser::from(&deleted),
            CurrentUser {
                kind: "admin".to_owned(),
                ..developer().await?
            },
        ];
        update!(demoted {
            is_developer: false
        })
        .await?;
        deleted.delete().await?;
        let events = event::fake();

        for approver in gone {
            let report = FeedbackItem::factory().create().await?;
            let reply = FeedbackPreparedReply::factory()
                .on(&report)
                .approved_by(&approver, Via::Board)
                .create()
                .await?;

            // A request that began before this still names them as a developer.
            let refused = if approver.kind == "user" {
                send(&reply, &approver, Via::Board, &reply.fingerprint()).await
            } else {
                release(&reply, Via::Board).await
            };

            assert_eq!(
                refused.unwrap_err().downcast_ref(),
                Some(&Problem::ApproverGone)
            );
            let saved = reply.fresh().await?.unwrap();
            assert_eq!(saved.state, PreparedReplyState::Draft);
            assert_eq!(saved.approved_by_type, None);
            assert_eq!(saved.approved_by_id, None);
            assert_eq!(saved.approved_via, None);
            assert_eq!(saved.approved_at, None);
            assert_eq!(report.fresh().await?.unwrap().status, Status::New);
        }
        assert_eq!(FeedbackComment::query().count().await?, 0);
        events.assert_not_dispatched::<FeedbackReplied>();
        events.assert_not_dispatched::<FeedbackStatusChanged>();
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_reply_is_sent_once() -> laravel::Result<()> {
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .create()
            .await?;
        let seen = reply.fingerprint();

        let (first, second) = tokio::join!(
            send(&reply, &omar, Via::Board, &seen),
            send(&reply, &omar, Via::Board, &seen)
        );

        first?;
        assert_eq!(
            second.unwrap_err().downcast_ref(),
            Some(&Problem::NotWaiting)
        );
        assert_eq!(FeedbackComment::query().count().await?, 1);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn the_image_becomes_a_file_of_the_comment() -> laravel::Result<()> {
        let disk = storage::fake("local")?;
        disk.put("1/after.png", "a picture").await?;
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .with_image("1/after.png")
            .create()
            .await?;

        send(&reply, &omar, Via::Board, &reply.fingerprint()).await?;

        let sent = reply.fresh().await?.unwrap();
        assert_eq!(sent.image, ReplyImage::default());
        let files = FeedbackAttachment::all().await?;
        assert_eq!(files.len(), 1);
        assert_eq!(files[0].feedback_item_id, report.id);
        assert_eq!(files[0].feedback_comment_id, sent.feedback_comment_id);
        assert_eq!(files[0].disk, "local");
        assert_eq!(files[0].path, "1/after.png");
        assert_eq!(files[0].original_name, "after.png");
        assert_eq!(files[0].mime.as_deref(), Some("image/png"));
        assert_eq!(files[0].size, 68);
        assert!(disk.exists("1/after.png").await?);
        Ok(())
    }
}

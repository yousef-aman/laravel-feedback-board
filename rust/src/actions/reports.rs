use laravel::db;
use laravel::model::{create, update};
use serde_json::json;

use super::places::Place;
use super::prepared_replies;
use crate::current_user::CurrentUser;
use crate::events::FeedbackStatusChanged;
use crate::models::{
    ActivityAction, FeedbackActivity, FeedbackItem, Priority, ReporterAnswer, Status,
};
use crate::settings::McpSettings;

#[derive(Debug, thiserror::Error, laravel::errors::Status)]
#[error("The reporter has reopened this report.")]
#[status(409)]
pub struct ReopenedByReporter;

// `shown` is the status that the developer saw while they moved the report.
pub async fn move_to(
    report_id: i64,
    to: Status,
    shown: Status,
    user: &CurrentUser,
) -> laravel::Result<()> {
    put(report_id, to, Place::default(), shown, user).await
}

pub async fn put(
    report_id: i64,
    to: Status,
    place: Place,
    shown: Status,
    user: &CurrentUser,
) -> laravel::Result<()> {
    let ends_replies = !to.is_open() && laravel::config().section::<McpSettings>().outcomes_on();
    let save = async || {
        db::transaction(async |_| {
            let mut report = FeedbackItem::locked(report_id).await?;
            if shown == Status::Resolved
                && report.status != Status::Resolved
                && report.reporter_answer == Some(ReporterAnswer::NotFixed)
            {
                Err(ReopenedByReporter)?;
            }
            // A new place in the column that the report has left meanwhile.
            if place.is_given() && shown == to && report.status != to {
                return Ok(());
            }

            place.take(report_id, to).await?;
            change_status(&mut report, to, user, None).await?;
            if ends_replies {
                prepared_replies::discard_waiting(report_id).await?;
            }

            Ok(())
        })
        .await
    };

    if ends_replies {
        prepared_replies::alone(report_id, save).await
    } else {
        save().await
    }
}

// The transaction of the caller has locked the report.
pub async fn change_status(
    report: &mut FeedbackItem,
    to: Status,
    user: &CurrentUser,
    comment_id: Option<i64>,
) -> laravel::Result<()> {
    let from = report.status;
    if from == to {
        return Ok(());
    }

    let now = laravel::now().timestamp();
    let resolved_at = match to {
        Status::Resolved => Some(now),
        _ if to.is_open() => None,
        _ => report.resolved_at,
    };
    // An answer belongs to one resolution.
    let is_over = to == Status::Resolved || (to.is_open() && !from.is_open());
    let reporter_answer = report.reporter_answer.filter(|_| !is_over);
    let reporter_answered_at = report.reporter_answered_at.filter(|_| !is_over);
    update!(report {
        status: to,
        resolved_at,
        reporter_activity_at: Some(now),
        reporter_answer,
        reporter_answered_at,
    })
    .await?;

    create!(FeedbackActivity {
        feedback_item_id: report.id,
        actor_type: Some(&user.kind),
        actor_id: Some(&user.id),
        action: ActivityAction::StatusChanged,
        from_status: Some(from),
        to_status: Some(to),
    })
    .await?;

    FeedbackStatusChanged {
        report_id: report.id,
        from,
        to,
        actor_id: user.id.clone(),
        comment_id,
    }
    .dispatch()
    .await
}

pub async fn set_priority(
    report_id: i64,
    priority: Option<Priority>,
    user: &CurrentUser,
) -> laravel::Result<()> {
    db::transaction(async |_| {
        let mut report = FeedbackItem::locked(report_id).await?;
        let from = report.priority;
        if from == priority {
            return Ok(());
        }

        update!(report { priority }).await?;
        create!(FeedbackActivity {
            feedback_item_id: report_id,
            actor_type: Some(&user.kind),
            actor_id: Some(&user.id),
            action: ActivityAction::PriorityChanged,
            properties: Some(json!({ "from": from, "to": priority })),
        })
        .await?;

        Ok(())
    })
    .await
}

pub async fn assign(
    report_id: i64,
    assignee: Option<&CurrentUser>,
    user: &CurrentUser,
) -> laravel::Result<()> {
    let (kind, id) = assignee
        .map(|assignee| (&assignee.kind, &assignee.id))
        .unzip();

    db::transaction(async |_| {
        let mut report = FeedbackItem::locked(report_id).await?;
        update!(report {
            assignee_type: kind,
            assignee_id: id
        })
        .await?;
        create!(FeedbackActivity {
            feedback_item_id: report_id,
            actor_type: Some(&user.kind),
            actor_id: Some(&user.id),
            action: ActivityAction::Assigned,
            properties: Some(json!({ "assignee_type": kind, "assignee_id": id })),
        })
        .await?;

        Ok(())
    })
    .await
}

#[cfg(test)]
mod tests {
    use std::sync::Arc;
    use std::sync::atomic::{AtomicBool, Ordering};

    use laravel::cache::{self, LockTimeout};
    use laravel::event;
    use laravel::model::create;
    use laravel::testing::prelude::*;

    use super::*;
    use crate::events::FeedbackStatusChanged;
    use crate::factories::{developer, reporter};
    use crate::models::{
        ActivityAction, FeedbackActivity, FeedbackPreparedReply, PreparedReplyState, ReporterAnswer,
    };
    use crate::support::{create, with_agents};

    fn create_with_agents() -> Application {
        with_agents("drafts").create()
    }

    async fn history(report: &FeedbackItem) -> laravel::Result<Vec<FeedbackActivity>> {
        FeedbackActivity::query()
            .filter(FeedbackActivity::feedback_item_id.eq(report.id))
            .order_by(FeedbackActivity::id)
            .get()
            .await
    }

    #[laravel::test(app = create)]
    async fn a_new_status_is_saved_logged_and_told(app: Application) -> laravel::Result<()> {
        app.freeze_second();
        let now = Some(laravel::now().timestamp());
        let report = FeedbackItem::factory().create().await?;
        let omar = developer().await?;
        let events = event::fake();

        move_to(report.id, Status::Resolved, Status::New, &omar).await?;

        let saved = report.fresh().await?.unwrap();
        assert_eq!(saved.status, Status::Resolved);
        assert_eq!(saved.resolved_at, now);
        assert_eq!(saved.reporter_activity_at, now);

        let history = history(&report).await?;
        assert_eq!(history.len(), 1);
        assert_eq!(history[0].action, ActivityAction::StatusChanged);
        assert_eq!(history[0].from_status, Some(Status::New));
        assert_eq!(history[0].to_status, Some(Status::Resolved));
        assert_eq!(history[0].actor_type.as_deref(), Some("user"));
        assert_eq!(history[0].actor_id.as_ref(), Some(&omar.id));

        events.assert_dispatched_times::<FeedbackStatusChanged>(1);
        events.assert_dispatched_where::<FeedbackStatusChanged>(|event| {
            event.report_id == report.id
                && event.from == Status::New
                && event.to == Status::Resolved
                && event.actor_id == omar.id
                && event.comment_id.is_none()
        });
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_report_that_has_the_status_already_stays_as_it_is(
        app: Application,
    ) -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let omar = developer().await?;
        let events = event::fake();
        app.travel(1.minutes());

        move_to(report.id, Status::New, Status::New, &omar).await?;

        assert_eq!(report.fresh().await?.unwrap().updated_at, report.updated_at);
        assert!(history(&report).await?.is_empty());
        events.assert_nothing_dispatched();
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_move_starts_from_the_status_as_it_is_now() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let [omar, dana] = [developer().await?, developer().await?];

        move_to(report.id, Status::InReview, Status::New, &omar).await?;
        move_to(report.id, Status::InProgress, Status::New, &dana).await?;

        let changes: Vec<_> = history(&report)
            .await?
            .into_iter()
            .map(|change| (change.from_status, change.to_status, change.actor_id))
            .collect();
        assert_eq!(
            changes,
            [
                (Some(Status::New), Some(Status::InReview), Some(omar.id)),
                (
                    Some(Status::InReview),
                    Some(Status::InProgress),
                    Some(dana.id)
                ),
            ]
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn only_a_finished_report_has_a_time_of_its_resolution(
        app: Application,
    ) -> laravel::Result<()> {
        let omar = developer().await?;

        for (last, is_kept) in [
            (Status::Closed, true),
            (Status::Declined, true),
            (Status::InProgress, false),
        ] {
            app.freeze_second();
            let resolved_at = laravel::now().timestamp();
            let report = FeedbackItem::factory().create().await?;

            move_to(report.id, Status::Resolved, Status::New, &omar).await?;
            app.travel(1.minutes());
            move_to(report.id, last, Status::Resolved, &omar).await?;

            assert_eq!(
                report.fresh().await?.unwrap().resolved_at,
                is_kept.then_some(resolved_at),
                "{last:?}"
            );
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn an_answer_of_the_reporter_belongs_to_one_resolution() -> laravel::Result<()> {
        let omar = developer().await?;

        for (from, to, is_kept) in [
            (Status::Resolved, Status::Closed, true),
            (Status::Resolved, Status::InProgress, false),
            (Status::Closed, Status::New, false),
            (Status::InReview, Status::InProgress, true),
            (Status::InReview, Status::Closed, true),
            (Status::InReview, Status::Resolved, false),
        ] {
            let mut report = create!(FeedbackItem::factory() {
                status: from,
                reporter_answer: ReporterAnswer::NotFixed,
                reporter_answered_at: laravel::now(),
            })
            .await?;

            change_status(&mut report, to, &omar, None).await?;

            let saved = report.fresh().await?.unwrap();
            assert_eq!(saved.reporter_answer.is_some(), is_kept, "{from:?} {to:?}");
            assert_eq!(saved.reporter_answered_at.is_some(), is_kept);
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_card_that_its_reporter_reopened_isnt_moved_by_an_old_screen() -> laravel::Result<()>
    {
        let omar = developer().await?;
        let mut report = create!(FeedbackItem::factory() {
            status: Status::InReview,
            reporter_answer: ReporterAnswer::NotFixed,
        })
        .await?;
        let events = event::fake();

        let refused = move_to(report.id, Status::Closed, Status::Resolved, &omar).await;

        assert!(refused.unwrap_err().is::<ReopenedByReporter>());
        report.refresh().await?;
        assert_eq!(report.status, Status::InReview);
        assert_eq!(report.reporter_answer, Some(ReporterAnswer::NotFixed));
        assert!(history(&report).await?.is_empty());
        events.assert_nothing_dispatched();

        move_to(report.id, Status::Closed, Status::InReview, &omar).await?;

        assert_eq!(report.fresh().await?.unwrap().status, Status::Closed);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_report_that_was_resolved_again_is_moved_as_usual() -> laravel::Result<()> {
        let report = create!(FeedbackItem::factory() {
            status: Status::Resolved,
            reporter_answer: ReporterAnswer::NotFixed,
        })
        .await?;

        move_to(
            report.id,
            Status::Closed,
            Status::Resolved,
            &developer().await?,
        )
        .await?;

        assert_eq!(report.fresh().await?.unwrap().status, Status::Closed);
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = create_with_agents)]
    async fn no_reply_waits_on_a_finished_report() -> laravel::Result<()> {
        let omar = developer().await?;

        for (to, state) in [
            (Status::Resolved, PreparedReplyState::Discarded),
            (Status::Closed, PreparedReplyState::Discarded),
            (Status::Declined, PreparedReplyState::Discarded),
            (Status::InReview, PreparedReplyState::Draft),
            (Status::InProgress, PreparedReplyState::Draft),
        ] {
            let report = FeedbackItem::factory().create().await?;
            let reply = FeedbackPreparedReply::factory()
                .on(&report)
                .create()
                .await?;

            move_to(report.id, to, Status::New, &omar).await?;

            assert_eq!(report.fresh().await?.unwrap().status, to);
            assert_eq!(reply.fresh().await?.unwrap().state, state, "{to:?}");
        }
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = create_with_agents)]
    async fn a_report_is_not_finished_while_somebody_acts_on_its_reply() -> laravel::Result<()> {
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .create()
            .await?;
        let name = format!("feedback-board:prepared:{}", report.id);
        assert!(cache::lock(&name, 1.minute())?.acquire().await?);

        let refused = move_to(report.id, Status::Closed, Status::New, &omar).await;

        assert!(refused.unwrap_err().is::<LockTimeout>());
        assert_eq!(report.fresh().await?.unwrap().status, Status::New);
        assert_eq!(
            reply.fresh().await?.unwrap().state,
            PreparedReplyState::Draft
        );

        // Any other move has nothing to wait for.
        move_to(report.id, Status::InProgress, Status::New, &omar).await?;

        assert_eq!(report.fresh().await?.unwrap().status, Status::InProgress);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn replies_are_not_looked_up_while_agents_prepare_none() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let omar = developer().await?;
        let is_looked_up: Arc<AtomicBool> = Arc::default();
        db::listen({
            let is_looked_up = Arc::clone(&is_looked_up);
            move |query| {
                if query.sql.contains("feedback_prepared_replies") {
                    is_looked_up.store(true, Ordering::Relaxed);
                }
            }
        });

        move_to(report.id, Status::Closed, Status::New, &omar).await?;

        assert_eq!(report.fresh().await?.unwrap().status, Status::Closed);
        assert!(!is_looked_up.load(Ordering::Relaxed));
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_priority_is_set_and_cleared() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let omar = developer().await?;

        for priority in [Some(Priority::High), Some(Priority::High), None, None] {
            set_priority(report.id, priority, &omar).await?;
            assert_eq!(report.fresh().await?.unwrap().priority, priority);
        }

        let history = history(&report).await?;
        assert_eq!(history.len(), 2);
        assert!(
            history
                .iter()
                .all(|change| change.action == ActivityAction::PriorityChanged
                    && change.actor_id.as_ref() == Some(&omar.id))
        );
        assert_eq!(
            history[0].properties,
            Some(json!({ "from": null, "to": "high" }))
        );
        assert_eq!(
            history[1].properties,
            Some(json!({ "from": "high", "to": null }))
        );
        // Its reporter doesn't see a priority, so for them nothing happened.
        assert_eq!(report.fresh().await?.unwrap().reporter_activity_at, None);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_report_is_assigned_taken_over_and_let_go() -> laravel::Result<()> {
        let report = FeedbackItem::factory().create().await?;
        let [omar, dana] = [developer().await?, developer().await?];

        for (assignee, user) in [
            (Some(&omar), &omar),
            (Some(&dana), &dana),
            (Some(&dana), &dana),
            (None, &omar),
        ] {
            assign(report.id, assignee, user).await?;

            let saved = report.fresh().await?.unwrap();
            assert_eq!(saved.assignee_id.as_ref(), assignee.map(|user| &user.id));
            assert_eq!(saved.assignee_type.is_some(), assignee.is_some());
        }

        let history = history(&report).await?;
        assert_eq!(history.len(), 4);
        assert_eq!(history[0].action, ActivityAction::Assigned);
        assert_eq!(
            history[1].properties,
            Some(json!({ "assignee_type": "user", "assignee_id": dana.id }))
        );
        assert_eq!(
            history[3].properties,
            Some(json!({ "assignee_type": null, "assignee_id": null }))
        );
        assert_eq!(history[3].actor_id, Some(omar.id));
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_report_that_is_gone_isnt_changed() -> laravel::Result<()> {
        let lena = reporter().await?;

        for refused in [
            move_to(404, Status::Closed, Status::New, &lena).await,
            set_priority(404, Some(Priority::Low), &lena).await,
            assign(404, None, &lena).await,
        ] {
            assert_eq!(refused.unwrap_err().status(), 404);
        }
        assert_eq!(FeedbackActivity::query().count().await?, 0);
        Ok(())
    }
}

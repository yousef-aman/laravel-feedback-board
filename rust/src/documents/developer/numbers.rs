use std::collections::HashSet;

use laravel::db;
use laravel::prelude::*;
use laravel::time::Timestamp;
use serde_json::{Value, json};

use super::board::Card;
use crate::models::{
    ActivityAction, FeedbackActivity, FeedbackPreparedReply, ReporterAnswer, Status,
};
use crate::settings::McpSettings;

const DAYS: i64 = 30;

// What happened on the board in the last 30 days.
pub async fn of(cards: &[Card]) -> laravel::Result<Value> {
    let since = (laravel::now() - DAYS.days()).timestamp();
    let resolved: Vec<_> = cards
        .iter()
        .filter(|card| matches!(card.status, Status::Resolved | Status::Closed))
        .filter_map(|card| Some((card, card.resolved_at.filter(|time| *time >= since)?)))
        .collect();
    let seconds = resolved
        .iter()
        .map(|(card, time)| (time.as_second() - card.created_at.as_second()).max(0))
        .collect();
    let confirmed = resolved
        .iter()
        .filter(|(card, _)| card.reporter_answer == Some(ReporterAnswer::Fixed))
        .count();
    let by_agent = if laravel::config().section::<McpSettings>().outcomes_on() {
        let sent = sent_since(since).await?;
        let by_agent = resolved
            .iter()
            .filter(|(card, time)| sent.contains(&(card.id, *time)));

        Some(by_agent.count())
    } else {
        None
    };
    let not_yet = FeedbackActivity::query()
        .filter(FeedbackActivity::action.eq(ActivityAction::ReporterReopened))
        .filter(FeedbackActivity::created_at.ge(since))
        .count()
        .await?;

    Ok(json!({
        "median": median(seconds),
        "resolved": resolved.len(),
        "by_agent": by_agent,
        "confirmed": confirmed,
        "not_yet": not_yet,
    }))
}

// A sent reply has the time of the resolution that it made, so a later one by hand isn't taken for it.
async fn sent_since(since: Timestamp) -> laravel::Result<HashSet<(i64, Timestamp)>> {
    let sent: Vec<_> = db::table("feedback_prepared_replies")
        .select(["feedback_item_id", "sent_at"])
        .filter(FeedbackPreparedReply::outcome.eq(Status::Resolved))
        .filter(FeedbackPreparedReply::sent_at.ge(since))
        .get()
        .await?;

    Ok(sent.into_iter().collect())
}

fn median(mut seconds: Vec<i64>) -> Option<i64> {
    seconds.sort_unstable();
    let middle = seconds.len() / 2;
    let upper = *seconds.get(middle)?;

    if seconds.len().is_multiple_of(2) {
        Some(seconds[middle - 1].midpoint(upper))
    } else {
        Some(upper)
    }
}

#[cfg(test)]
mod tests {
    use laravel::model::create;

    use super::*;
    use crate::actions::{prepared_replies, reports};
    use crate::current_user::CurrentUser;
    use crate::documents::developer::board;
    use crate::factories::developer;
    use crate::models::{FeedbackItem, Via};
    use crate::support::{create, with_agents};

    fn create_with_agents() -> Application {
        with_agents("drafts").create()
    }

    async fn numbers() -> laravel::Result<Value> {
        let board = board(&developer().await?).await?;

        Ok(board["numbers"].clone())
    }

    async fn resolved_after(seconds: i64) -> laravel::Result<FeedbackItem> {
        let resolved_at = (laravel::now() - 1.hours()).timestamp();

        create!(FeedbackItem::factory() {
            status: Status::Resolved,
            resolved_at,
            created_at: resolved_at - seconds.seconds(),
        })
        .await
    }

    async fn sent_by_an_agent(
        report: &FeedbackItem,
        outcome: Status,
        omar: &CurrentUser,
    ) -> laravel::Result<()> {
        let reply = create!(FeedbackPreparedReply::factory()
            .on(report)
            .approved_by(omar, Via::Board)
        {
            outcome
        })
        .await?;

        prepared_replies::send(&reply, omar, Via::Board, &reply.fingerprint()).await
    }

    async fn move_through(report: &FeedbackItem, statuses: &[Status]) -> laravel::Result<()> {
        let omar = developer().await?;
        for to in statuses {
            let shown = FeedbackItem::find_or_fail(report.id).await?.status;
            reports::move_to(report.id, *to, shown, &omar).await?;
        }

        Ok(())
    }

    #[laravel::test(app = create)]
    async fn the_median_is_the_time_in_the_middle() -> laravel::Result<()> {
        for (seconds, expected) in [
            // Resolved before it was sent: a clock was wrong.
            (-600, 0),
            (100, 50),
            (6000, 100),
            (601, 350),
        ] {
            resolved_after(seconds).await?;
            assert_eq!(numbers().await?["median"], expected, "{seconds}");
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn only_what_is_still_resolved_or_closed_counts() -> laravel::Result<()> {
        let resolved_at = (laravel::now() - 1.hours()).timestamp();
        for (status, resolved_at, count) in [
            (Status::Declined, Some(resolved_at), 0),
            // An old time was left on it.
            (Status::InProgress, Some(resolved_at), 0),
            (Status::Closed, None, 0),
            (Status::Closed, Some(resolved_at), 1),
            (Status::Resolved, Some(resolved_at), 2),
        ] {
            create!(FeedbackItem::factory() { status, resolved_at }).await?;
            assert_eq!(numbers().await?["resolved"], count, "{status:?}");
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn the_numbers_are_those_of_the_last_30_days(app: Application) -> laravel::Result<()> {
        app.freeze_second();
        let start = (laravel::now() - 30.days()).timestamp();
        for time in [start, start - 1.seconds()] {
            let report = create!(FeedbackItem::factory() {
                status: Status::Resolved,
                resolved_at: time,
                created_at: time - 60.seconds(),
                reporter_answer: ReporterAnswer::Fixed,
            })
            .await?;
            create!(FeedbackActivity::factory().on(&report) {
                action: ActivityAction::ReporterReopened,
                created_at: time,
            })
            .await?;
        }

        assert_eq!(
            numbers().await?,
            json!({
                "median": 60,
                "resolved": 1,
                "by_agent": null,
                "confirmed": 1,
                "not_yet": 1,
            })
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn the_latest_resolution_of_a_report_counts(app: Application) -> laravel::Result<()> {
        app.freeze_second();
        let report = resolved_after(600).await?;

        move_through(&report, &[Status::InProgress]).await?;
        assert_eq!(numbers().await?["resolved"], 0);

        move_through(&report, &[Status::Resolved]).await?;
        assert_eq!(numbers().await?["resolved"], 1);
        assert_eq!(numbers().await?["median"], 4200);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn only_a_resolved_report_is_a_confirmed_one() -> laravel::Result<()> {
        for (status, answer, count) in [
            (Status::Resolved, Some(ReporterAnswer::Fixed), 1),
            (Status::Closed, Some(ReporterAnswer::Fixed), 2),
            (Status::Resolved, None, 2),
            (Status::Closed, Some(ReporterAnswer::NotFixed), 2),
            (Status::Declined, Some(ReporterAnswer::Fixed), 2),
        ] {
            create!(FeedbackItem::factory() {
                status,
                resolved_at: laravel::now(),
                reporter_answer: answer,
            })
            .await?;
            assert_eq!(
                numbers().await?["confirmed"],
                count,
                "{status:?} {answer:?}"
            );
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn every_not_yet_counts_whatever_became_of_the_report() -> laravel::Result<()> {
        let report = create!(FeedbackItem::factory() { status: Status::Closed }).await?;
        for action in [
            ActivityAction::ReporterReopened,
            ActivityAction::ReporterConfirmed,
            ActivityAction::ReporterReopened,
        ] {
            create!(FeedbackActivity::factory().on(&report) { action }).await?;
        }

        assert_eq!(numbers().await?["not_yet"], 2);
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = create_with_agents)]
    async fn a_report_that_a_prepared_reply_resolved_is_by_an_agent(
        app: Application,
    ) -> laravel::Result<()> {
        let omar = developer().await?;
        resolved_after(600).await?;
        let report = FeedbackItem::factory().create().await?;
        sent_by_an_agent(&report, Status::Resolved, &omar).await?;
        assert_eq!(numbers().await?["resolved"], 2);
        assert_eq!(numbers().await?["by_agent"], 1);

        app.travel(1.minutes());
        move_through(&report, &[Status::Closed]).await?;
        assert_eq!(numbers().await?["by_agent"], 1);

        // This time it was a person.
        move_through(&report, &[Status::InProgress, Status::Resolved]).await?;
        assert_eq!(numbers().await?["resolved"], 2);
        assert_eq!(numbers().await?["by_agent"], 0);
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = create_with_agents)]
    async fn a_report_that_agents_resolved_twice_counts_once(
        app: Application,
    ) -> laravel::Result<()> {
        app.freeze_time();
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        sent_by_an_agent(&report, Status::Resolved, &omar).await?;
        move_through(&report, &[Status::InProgress]).await?;
        sent_by_an_agent(&report, Status::Resolved, &omar).await?;

        assert_eq!(numbers().await?["by_agent"], 1);
        Ok(())
    }

    #[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
    #[laravel::test(app = create_with_agents)]
    async fn a_reply_that_declined_a_report_resolved_nothing(
        app: Application,
    ) -> laravel::Result<()> {
        app.freeze_time();
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        sent_by_an_agent(&report, Status::Declined, &omar).await?;
        // A person, at the same moment.
        move_through(&report, &[Status::InProgress, Status::Resolved]).await?;

        assert_eq!(numbers().await?["resolved"], 1);
        assert_eq!(numbers().await?["by_agent"], 0);
        Ok(())
    }
}

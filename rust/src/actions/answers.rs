use laravel::db;
use laravel::model::{create, update};
use laravel::time::Timestamp;
use serde_json::json;

use super::comments::{self, NewComment};
use super::reports;
use crate::current_user::CurrentUser;
use crate::events::FeedbackReopened;
use crate::models::{
    ActivityAction, AuthorRole, FeedbackActivity, FeedbackItem, ReporterAnswer, Status, TextFormat,
};

pub enum Answer {
    Fixed,
    // With what is still wrong.
    NotFixed(Option<String>),
}

// `asked_at` is the resolution that the reporter saw. The answer is false, and nothing changes, when
// the reporter isn't asked about it any more.
pub async fn save(
    report_id: i64,
    asked_at: Timestamp,
    answer: Answer,
    reporter: &CurrentUser,
) -> laravel::Result<bool> {
    db::transaction(async |_| {
        let mut report = FeedbackItem::locked_for(reporter, report_id).await?;
        // The reporter got the time without its fraction.
        if report.asked_at().map(Timestamp::as_second) != Some(asked_at.as_second()) {
            return Ok(false);
        }

        match answer {
            Answer::Fixed => record(&mut report, ReporterAnswer::Fixed, None, reporter).await?,
            Answer::NotFixed(note) => reopen(&mut report, note, reporter).await?,
        }

        Ok(true)
    })
    .await
}

async fn reopen(
    report: &mut FeedbackItem,
    note: Option<String>,
    reporter: &CurrentUser,
) -> laravel::Result<()> {
    let report_id = report.id;
    let comment_id = match note {
        Some(note) => {
            let reply = comments::add_quietly(NewComment {
                report_id,
                author: reporter,
                role: AuthorRole::Reporter,
                body: &note,
                format: TextFormat::Plain,
                is_internal: false,
            });
            Some(reply.await?.id)
        }
        None => None,
    };

    // It clears the answer, so the new one is saved after it.
    reports::change_status(report, Status::InReview, reporter, None).await?;
    record(report, ReporterAnswer::NotFixed, comment_id, reporter).await?;

    FeedbackReopened {
        report_id,
        comment_id,
    }
    .dispatch()
    .await
}

async fn record(
    report: &mut FeedbackItem,
    answer: ReporterAnswer,
    comment_id: Option<i64>,
    reporter: &CurrentUser,
) -> laravel::Result<()> {
    update!(report {
        reporter_answer: Some(answer),
        reporter_answered_at: Some(laravel::now()),
    })
    .await?;
    create!(FeedbackActivity {
        feedback_item_id: report.id,
        actor_type: Some(&reporter.kind),
        actor_id: Some(&reporter.id),
        action: match answer {
            ReporterAnswer::Fixed => ActivityAction::ReporterConfirmed,
            ReporterAnswer::NotFixed => ActivityAction::ReporterReopened,
        },
        properties: comment_id.map(|id| json!({ "comment_id": id })),
    })
    .await?;

    Ok(())
}

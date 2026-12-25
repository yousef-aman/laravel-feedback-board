use laravel::cache::LockTimeout;
use laravel::prelude::*;
use rmcp::model::{CallToolResult, JsonObject, MetaObject, Tool};
use serde_json::json;

use super::{Refused, said, word};
use crate::actions::prepared_replies::Problem;
use crate::models::{FeedbackItem, Status};
use crate::pages;

// The client asks a person first, whatever it is allowed to do by itself.
pub fn asked_first(tool: Tool) -> Tool {
    tool.with_meta(MetaObject(JsonObject::from_iter([(
        "anthropic/requiresUserInteraction".to_owned(),
        json!(true),
    )])))
}

pub fn board(report: &FeedbackItem) -> laravel::Result<String> {
    route!(pages::board, [("report", report.id)])
}

pub async fn sent(report: &FeedbackItem) -> laravel::Result<CallToolResult> {
    let id = report.id;
    let status = word(status_now(report).await?);

    Ok(said(format!(
        "Reply sent to the reporter; report {id} is {status}."
    )))
}

pub async fn refused(error: laravel::Error, report: &FeedbackItem) -> laravel::Error {
    let id = report.id;
    if error.is::<LockTimeout>() {
        return busy(id);
    }

    match error.downcast_ref::<Problem>() {
        Some(Problem::NotOpen) => match status_now(report).await {
            Ok(status) => Refused(format!("Report {id} is already {}.", word(status))).into(),
            Err(error) => error,
        },
        Some(problem) => Refused(problem.to_string()).into(),
        None => error,
    }
}

pub fn busy(report_id: i64) -> laravel::Error {
    Refused(format!(
        "Report {report_id} is busy; try again in a moment."
    ))
    .into()
}

async fn status_now(report: &FeedbackItem) -> laravel::Result<Status> {
    Ok(report
        .fresh()
        .await?
        .map_or(report.status, |report| report.status))
}

#[cfg(test)]
mod tests {
    use std::time::Duration;

    use laravel::Application;
    use laravel::cache;
    use laravel::testing::prelude::*;

    use tokio::time::{sleep, timeout};

    use crate::mcp::testing::{Client, with_send};
    use crate::models::{AgentLevel, FeedbackItem, FeedbackPreparedReply, Status, Via};

    #[laravel::test(app = with_send)]
    async fn an_agent_waits_while_somebody_acts_on_the_reply(
        app: Application,
    ) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Send).await?;
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .approved_by(&client.owner, Via::Board)
            .create()
            .await?;
        let name = format!("feedback-board:prepared:{}", report.id);
        let somebody = cache::lock(&name, 1.minute())?;
        assert!(somebody.acquire().await?);
        let id = json!({ "id": report.id });
        let ending = json!({ "id": report.id, "reply": "Fixed.", "replace": true });

        let (finish, release, attach) = tokio::join!(
            client.trusted("finish_report", ending),
            client.trusted("release_reply", id.clone()),
            client.trusted("attach_fix_image", id),
        );

        for said in [finish, release, attach] {
            assert_eq!(said, super::busy(report.id).to_string());
        }
        assert_eq!(
            reply.fresh().await?.unwrap().fingerprint(),
            reply.fingerprint()
        );
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn a_reply_is_sent_after_the_agent_went_away(app: Application) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Send).await?;
        let report = FeedbackItem::factory().create().await?;
        let name = format!("feedback-board:prepared:{}", report.id);
        let somebody = cache::lock(&name, 1.minute())?;
        assert!(somebody.acquire().await?);
        let ending = json!({ "id": report.id, "reply": "Fixed.", "live": true });

        let asked = client.trusted("finish_report", ending);
        assert!(timeout(Duration::from_millis(300), asked).await.is_err());
        somebody.release().await?;

        let is_finished = async {
            while report.fresh().await?.unwrap().status != Status::Resolved {
                sleep(Duration::from_millis(50)).await;
            }
            laravel::Result::Ok(())
        };
        timeout(Duration::from_secs(5), is_finished).await?
    }
}

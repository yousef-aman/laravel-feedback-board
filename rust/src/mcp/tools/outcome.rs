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

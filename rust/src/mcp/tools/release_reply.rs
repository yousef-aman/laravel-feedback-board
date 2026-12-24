use rmcp::model::{CallToolResult, Tool, ToolAnnotations};
use serde_json::json;

use super::outcome::{asked_first, board, refused, sent};
use super::{Arguments, Refused, report_id, tool};
use crate::actions::prepared_replies::{self, Problem};
use crate::models::{FeedbackPreparedReply, PreparedReplyState, Via};

pub const NAME: &str = "release_reply";

pub fn definition() -> Tool {
    asked_first(tool(
        (NAME, "Release Reply"),
        "Send the approved reply that is waiting on a report, once its fix is live. Call it only when the developer says the fix is live.",
        json!({ "id": report_id() }),
        &["id"],
        ToolAnnotations::new().destructive(true).open_world(false),
    ))
}

pub async fn run(arguments: &Arguments, may_send: bool) -> laravel::Result<CallToolResult> {
    let report = arguments.report().await?;
    let id = report.id;
    let board = board(&report)?;
    if !may_send {
        Err(Refused(format!(
            "This key or client cannot send replies. Tell the developer to press \"Fix is live\" on the card: {board}"
        )))?;
    }
    let reply = FeedbackPreparedReply::waiting_on(&report)
        .await?
        .ok_or_else(|| Refused(format!("Report {id} has no approved reply waiting.")))?;
    if reply.state == PreparedReplyState::Draft {
        Err(Refused(format!(
            "Report {id} has a draft that nobody approved yet. Tell the developer to review and send it from the board: {board}"
        )))?;
    }

    match prepared_replies::release(&reply, Via::Terminal).await {
        Ok(()) => sent(&report).await,
        Err(error) => Err(match error.downcast_ref::<Problem>() {
            Some(Problem::ApproverGone) => Refused(format!(
                "The person who approved the reply on report {id} can no longer manage the board, so it went back to a draft. Tell the developer to review and send it from the board: {board}"
            ))
            .into(),
            _ => refused(error, &report).await,
        }),
    }
}

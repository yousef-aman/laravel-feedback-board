use laravel::prelude::*;
use rmcp::model::{CallToolResult, Tool, ToolAnnotations};
use serde_json::json;

use super::outcome::refused;
use super::{Arguments, Refused, report_id, said, tool};
use crate::actions::prepared_replies::{self, Problem, TOKEN_MINUTES};
use crate::connection::secure;
use crate::mcp::fix_image;
use crate::models::FeedbackPreparedReply;
use crate::settings::Settings;

pub const NAME: &str = "attach_fix_image";

pub fn definition() -> Tool {
    tool(
        (NAME, "Attach Fix Image"),
        "Get a one-time upload command for an after screenshot on a report's prepared reply. Run the command, then tell the developer. The reply goes back to draft.",
        json!({ "id": report_id() }),
        &["id"],
        ToolAnnotations::new().destructive(false).idempotent(false),
    )
}

pub async fn run(arguments: &Arguments) -> laravel::Result<CallToolResult> {
    let report = arguments.report().await?;
    let config = laravel::config();
    if config.section::<Settings>().image_extensions().is_empty() {
        Err(Refused("This app does not accept images.".to_owned()))?;
    }

    let nothing_waits = || {
        Refused(format!(
            "Report {} has no prepared reply. Call finish_report first with live: false.",
            report.id
        ))
    };
    let reply = FeedbackPreparedReply::waiting_on(&report)
        .await?
        .ok_or_else(nothing_waits)?;
    let token = match prepared_replies::ask_for_image(&reply).await {
        Ok(token) => token,
        Err(error) if error.is::<Problem>() => Err(nothing_waits())?,
        Err(error) => return Err(refused(error, &report).await),
    };
    let address = secure(route!(fix_image::store, reply.id)?, &config.app.url);

    Ok(said(format!(
        "The developer sees the image on the board before anything is sent. The link works once and expires in {TOKEN_MINUTES} minutes.\n\ncurl -sS -F image=@FILE \"{address}?token={token}\""
    )))
}

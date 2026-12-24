use rmcp::model::{CallToolResult, Tool, ToolAnnotations};
use serde_json::json;

use super::arguments::{must, text};
use super::{Arguments, report_id, said, tool};
use crate::actions::comments::{self, NewComment};
use crate::mcp::access::Agent;
use crate::models::AuthorRole;

pub const NAME: &str = "add_note";

const LONGEST: usize = 10_000;

pub fn definition() -> Tool {
    tool(
        (NAME, "Add Note"),
        "Write an internal note on a report; only the app's developers see it.",
        json!({
            "id": report_id(),
            "body": {
                "description": "The note text.",
                "minLength": 1,
                "maxLength": LONGEST,
                "type": "string",
            },
        }),
        &["id", "body"],
        ToolAnnotations::new().destructive(false),
    )
}

pub async fn run(arguments: &Arguments, agent: &Agent) -> laravel::Result<CallToolResult> {
    let report = arguments.report().await?;
    let body = text("body", arguments.required("body")?)?;
    if body.chars().count() > LONGEST {
        let rule = format!("must not be greater than {LONGEST} characters");
        return Err(must("body", &rule).into());
    }
    // PostgreSQL can't store this character.
    if body.contains('\0') {
        return Err(must("body", "format is invalid").into());
    }
    let note = comments::add(NewComment {
        report_id: report.id,
        author: &agent.owner,
        role: AuthorRole::Ai,
        body,
        is_internal: true,
    })
    .await?;

    Ok(said(format!(
        "Note {} added to report {}.",
        note.id, report.id
    )))
}

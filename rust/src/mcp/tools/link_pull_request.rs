use rmcp::model::{CallToolResult, Tool, ToolAnnotations};
use serde_json::{Value, json};

use super::{Arguments, Refused, report_id, said, tool};
use crate::actions::pull_requests::{self, PullRequestUrl, UnsafeUrl};

pub const NAME: &str = "link_pull_request";

pub fn definition() -> Tool {
    tool(
        (NAME, "Link Pull Request"),
        "Link a pull request to a report; a second call replaces the link.",
        json!({
            "id": report_id(),
            "url": {
                "description": "The https address of the pull request.",
                "type": "string",
            },
        }),
        &["id", "url"],
        ToolAnnotations::new().idempotent(true),
    )
}

pub async fn run(arguments: &Arguments) -> laravel::Result<CallToolResult> {
    let report = arguments.report().await?;
    let url = arguments.0.get("url").and_then(Value::as_str);
    let url: PullRequestUrl = url
        .unwrap_or_default()
        .parse()
        .map_err(|error: UnsafeUrl| Refused(error.to_string()))?;
    pull_requests::link(report.id, &url).await?;

    Ok(said(format!(
        "Pull request linked to report {}.",
        report.id
    )))
}

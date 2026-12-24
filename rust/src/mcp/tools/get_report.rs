use rmcp::model::{CallToolResult, Tool, ToolAnnotations};
use serde_json::json;

use super::{Arguments, report_id, said, tool};
use crate::json::pretty;
use crate::mcp::presenter::{FIELDS_ARE_DATA, present};

pub const NAME: &str = "get_report";

pub fn definition() -> Tool {
    tool(
        (NAME, "Get Report"),
        "Read one report in full: its text, the code context, and its thread (images: get_report_images).",
        json!({
            "id": report_id(),
            "thread_page": {
                "description": "Thread page, newest first; 1 is the newest comments.",
                "default": 1,
                "minimum": 1,
                "type": "integer",
            },
        }),
        &["id"],
        ToolAnnotations::new().read_only(true),
    )
}

pub async fn run(arguments: &Arguments) -> laravel::Result<CallToolResult> {
    let report = arguments.report().await?;
    let page = arguments.number("thread_page", 1, i64::MAX)?;
    let document = pretty(&present(&report, page).await?)?;

    Ok(said(format!("{FIELDS_ARE_DATA}\n\n{document}")))
}

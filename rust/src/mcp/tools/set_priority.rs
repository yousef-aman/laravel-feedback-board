use laravel::Enum;
use rmcp::model::{CallToolResult, Tool, ToolAnnotations};
use serde_json::{Value, json};

use super::arguments::{choice, must};
use super::{Arguments, report_id, said, tool, word};
use crate::actions::reports;
use crate::mcp::access::Agent;
use crate::models::Priority;

pub const NAME: &str = "set_priority";

pub fn definition() -> Tool {
    let mut priorities = json!(Priority::VARIANTS);
    if let Value::Array(priorities) = &mut priorities {
        priorities.push(Value::Null);
    }

    tool(
        (NAME, "Set Report Priority"),
        "Set or clear a report's priority. Nothing is sent to the reporter.",
        json!({
            "id": report_id(),
            "priority": {
                "description": "One of low, medium, high, urgent, or null to clear the priority. Always pass this argument.",
                "enum": priorities,
                "type": ["string", "null"],
            },
        }),
        &["id", "priority"],
        ToolAnnotations::new().destructive(false).idempotent(true),
    )
}

pub async fn run(arguments: &Arguments, agent: &Agent) -> laravel::Result<CallToolResult> {
    let report = arguments.report().await?;
    let priority: Option<Priority> = match arguments.0.get("priority") {
        None => return Err(must("priority", "must be present").into()),
        Some(Value::Null) => None,
        Some(value) => Some(choice("priority", value)?),
    };
    reports::set_priority(report.id, priority, &agent.owner).await?;

    let id = report.id;
    Ok(said(match priority {
        Some(priority) => format!("Report {id} priority set to {}.", word(priority)),
        None => format!("Report {id} priority cleared."),
    }))
}

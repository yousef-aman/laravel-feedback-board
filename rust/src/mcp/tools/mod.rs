mod add_note;
mod arguments;
mod get_report;
mod get_report_images;
mod link_pull_request;
mod list_reports;

use std::sync::Arc;

use rmcp::model::{CallToolResult, ContentBlock, JsonObject, Tool, ToolAnnotations};
use serde::Serialize;
use serde_json::{Value, json};

use super::access::Agent;
use crate::models::AgentLevel;
use arguments::Arguments;

// What an agent reads when a tool can't do what it asked for.
#[derive(Debug, thiserror::Error)]
#[error("{0}")]
struct Refused(String);

pub fn offered(_level: AgentLevel) -> Vec<Tool> {
    vec![
        list_reports::definition(),
        get_report::definition(),
        get_report_images::definition(),
        add_note::definition(),
        link_pull_request::definition(),
    ]
}

// `None` for a tool that the agent isn't offered.
pub async fn call(name: &str, arguments: JsonObject, agent: &Agent) -> Option<CallToolResult> {
    let arguments = &Arguments(arguments);
    let done = match name {
        list_reports::NAME => list_reports::run(arguments).await,
        get_report::NAME => get_report::run(arguments).await,
        get_report_images::NAME => get_report_images::run(arguments).await,
        add_note::NAME => add_note::run(arguments, agent).await,
        link_pull_request::NAME => link_pull_request::run(arguments).await,
        _ => return None,
    };

    Some(done.unwrap_or_else(|error| CallToolResult::error(vec![ContentBlock::text(told(error))])))
}

fn told(error: laravel::Error) -> String {
    if let Some(refused) = error.downcast_ref::<Refused>() {
        return refused.to_string();
    }
    laravel::report(error);

    "The tool failed; the error was reported to the app.".to_owned()
}

fn said(text: impl Into<String>) -> CallToolResult {
    CallToolResult::success(vec![ContentBlock::text(text)])
}

fn tool(
    (name, title): (&'static str, &'static str),
    description: &'static str,
    properties: Value,
    required: &[&str],
    annotations: ToolAnnotations,
) -> Tool {
    let mut input = JsonObject::from_iter([
        ("properties".to_owned(), properties),
        ("type".to_owned(), json!("object")),
    ]);
    if !required.is_empty() {
        input.insert("required".to_owned(), json!(required));
    }
    let mut annotations = annotations;
    annotations.title = Some(title.to_owned());

    Tool::new(name, description, Arc::new(input))
        .with_title(title)
        .with_annotations(annotations)
}

fn report_id() -> Value {
    json!({ "description": "The report id.", "minimum": 1, "type": "integer" })
}

// The name of a value, as the schemas have it.
fn word(value: impl Serialize) -> String {
    match json!(value) {
        Value::String(word) => word,
        value => value.to_string(),
    }
}

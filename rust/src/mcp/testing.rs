use laravel::Application;
use laravel::db::{self, col, values};
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::actions::agent_keys;
use crate::current_user::CurrentUser;
use crate::factories::developer;
use crate::models::{AgentLevel, FeedbackAgentKey};
use crate::support::with_agents;

pub const ADDRESS: &str = "/feedback-board/mcp";

pub fn with_send() -> Application {
    with_agents("send").create()
}

// A coding agent with a key of a new developer.
pub struct Client<'a> {
    app: &'a Application,
    pub owner: CurrentUser,
    pub key: FeedbackAgentKey,
    pub plain: String,
}

impl<'a> Client<'a> {
    pub async fn new(app: &'a Application, level: AgentLevel) -> laravel::Result<Self> {
        let owner = developer().await?;
        let issued = agent_keys::issue(&owner, "laptop", level).await?;

        Ok(Self {
            app,
            owner,
            key: issued.key,
            plain: issued.plain,
        })
    }

    pub async fn send(&self, message: Value) -> TestResponse {
        self.app
            .post(ADDRESS)
            .header("Accept", "application/json, text/event-stream")
            .token(&self.plain)
            .json(message)
            .await
    }

    pub async fn tools(&self) -> Vec<String> {
        let message = json!({ "jsonrpc": "2.0", "id": 1, "method": "tools/list" });
        let answer = self.send(message).await.json();
        let tools = answer["result"]["tools"].as_array().unwrap().iter();

        tools
            .map(|tool| tool["name"].as_str().unwrap().to_owned())
            .collect()
    }

    // The server answers as if there were no such tool.
    pub async fn lacks(&self, tool: &str) -> bool {
        let params = json!({ "name": tool, "arguments": { "id": 1 } });
        let answer = self
            .send(json!({ "jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": params }))
            .await;

        answer.json()["error"]["message"] == format!("Tool [{tool}] not found.")
    }

    pub async fn call(&self, tool: &str, arguments: Value) -> Value {
        self.result(json!({ "name": tool, "arguments": arguments }))
            .await
    }

    pub async fn says(&self, tool: &str, arguments: Value) -> String {
        first_text(&self.call(tool, arguments).await)
    }

    // As a client that asks its person before it sends something.
    pub async fn trusted(&self, tool: &str, arguments: Value) -> String {
        let client = json!({ "name": "claude-code", "version": "2.1.353" });
        let result = self
            .result(json!({
                "name": tool,
                "arguments": arguments,
                "_meta": { "io.modelcontextprotocol/clientInfo": client },
            }))
            .await;

        first_text(&result)
    }

    async fn result(&self, params: Value) -> Value {
        let message =
            json!({ "jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": params });
        let answer = self.send(message).await;
        answer.assert_ok();

        answer.json()["result"].clone()
    }
}

pub fn first_text(result: &Value) -> String {
    result["content"][0]["text"].as_str().unwrap().to_owned()
}

pub async fn takes_the_board_from(owner: &CurrentUser) -> laravel::Result<()> {
    db::table("users")
        .filter(col("id").eq(owner.id.parse::<i64>()?))
        .update(values! { is_developer: false })
        .await?;

    Ok(())
}

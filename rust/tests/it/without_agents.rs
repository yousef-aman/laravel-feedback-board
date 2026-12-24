use laravel::Application;
use laravel::db::{self, values};
use laravel::testing::prelude::*;

use crate::support::{User, with_agents};

const KEYS: &str = "/feedback-board/api/v1/agent-keys";

// A build without the server ignores the setting.
fn without_agents() -> Application {
    let enabled = if cfg!(feature = "mcp") {
        "false"
    } else {
        "true"
    };

    with_agents("send")
        .with_envs([("FEEDBACK_BOARD_MCP", enabled)])
        .create()
}

#[laravel::test(app = without_agents)]
async fn a_developer_has_no_keys(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;
    let id = db::table("feedback_agent_keys")
        .insert_get_id(
            values! {
                owner_type: "user",
                owner_id: omar.id.to_string(),
                name: "laptop",
                key_hash: "0".repeat(64),
            },
            "id",
        )
        .await?;

    app.get(KEYS).acting_as(&omar).await.assert_not_found();
    app.post(KEYS)
        .acting_as(&omar)
        .json(json!({ "name": "phone", "level": "notes" }))
        .await
        .assert_not_found();
    app.post(format!("{KEYS}/{id}/revoke"))
        .acting_as(&omar)
        .await
        .assert_not_found();

    app.assert_database_count("feedback_agent_keys", 1).await;
    Ok(())
}

#[laravel::test(app = without_agents)]
async fn the_command_says_what_is_missing(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;

    app.command_args(["feedback-board:agent-key", &omar.id.to_string()])
        .await
        .assert_exit_code(1)
        .assert_error_output_contains(
            "The MCP server needs the feature `mcp` of laravel-feedback-board and \
             FEEDBACK_BOARD_MCP=true.",
        );

    app.assert_database_count("feedback_agent_keys", 0).await;
    Ok(())
}

#[laravel::test(app = without_agents)]
async fn there_is_no_server(app: Application) -> laravel::Result<()> {
    let message = json!({ "jsonrpc": "2.0", "id": 1, "method": "ping" });

    app.post("/feedback-board/mcp")
        .token("fbk_1")
        .json(message)
        .await
        .assert_not_found();
    app.post("/feedback-board/mcp/fix-image/1?token=a")
        .await
        .assert_not_found();
    Ok(())
}

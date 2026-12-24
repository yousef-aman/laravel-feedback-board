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

#[cfg(test)]
mod tests {
    use laravel::Application;

    use super::*;
    use crate::actions::agent_keys::hash;
    use crate::mcp::testing::{Client, with_send};
    use crate::models::{AgentLevel, FeedbackItem, PreparedReplyState, Via};
    use crate::support::with_agents;

    fn behind_a_proxy() -> Application {
        with_agents("drafts")
            .with_envs([("APP_URL", "https://app.test")])
            .create()
    }

    fn without_images() -> Application {
        with_agents("send")
            .with_config(|config, _| {
                config.section_mut::<Settings>().extensions = vec!["pdf".to_owned()];
            })
            .create()
    }

    #[laravel::test(app = with_send)]
    async fn only_the_hash_of_the_token_is_kept(app: Application) -> laravel::Result<()> {
        app.freeze_time();
        let client = Client::new(&app, AgentLevel::Drafts).await?;
        let report = FeedbackItem::factory().create().await?;
        let reply = FeedbackPreparedReply::factory()
            .on(&report)
            .approved_by(&client.owner, Via::Board)
            .create()
            .await?;

        let said = client.says(NAME, json!({ "id": report.id })).await;

        let (_, token) = said.trim_end_matches('"').split_once("?token=").unwrap();
        assert_eq!(token.len(), 40);
        let reply = reply.fresh().await?.unwrap();
        assert_eq!(reply.upload_token_hash, Some(hash(token)));
        assert_eq!(reply.state, PreparedReplyState::Draft);

        app.travel(599.seconds());
        assert!(prepared_replies::takes_image(&reply, token));
        app.travel(1.seconds());
        assert!(!prepared_replies::takes_image(&reply, token));
        Ok(())
    }

    #[laravel::test(app = behind_a_proxy)]
    async fn the_address_is_as_safe_as_the_application(app: Application) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Drafts).await?;
        let report = FeedbackItem::factory().create().await?;
        FeedbackPreparedReply::factory()
            .on(&report)
            .create()
            .await?;

        let said = client.says(NAME, json!({ "id": report.id })).await;

        assert!(said.contains(" \"https://"), "{said}");
        Ok(())
    }

    #[laravel::test(app = without_images)]
    async fn an_application_may_take_no_images(app: Application) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Drafts).await?;
        let report = FeedbackItem::factory().create().await?;

        assert_eq!(
            client.says(NAME, json!({ "id": report.id })).await,
            "This app does not accept images."
        );
        Ok(())
    }
}

use laravel::axum::Extension;
use laravel::config::Section;
use laravel::http::middleware::Throttle;
use laravel::http::{Method, Next, StatusCode, header, middleware};
use laravel::model::update;
use laravel::prelude::*;
use laravel::time::Timestamp;
use serde_json::json;

use crate::actions::agent_keys::hash;
use crate::current_user::CurrentUser;
use crate::directory;
use crate::models::{AgentLevel, FeedbackAgentKey, ReportPolicy};
use crate::settings::McpSettings;

const CHALLENGE: &str = r#"Bearer realm="mcp", error="invalid_token""#;

#[derive(Clone, Debug)]
pub struct Agent {
    pub key: FeedbackAgentKey,
    pub owner: CurrentUser,
    // What the key may do, and never more than the application allows.
    pub level: AgentLevel,
}

#[middleware]
pub async fn never_shared(request: Request, next: Next) -> Response {
    next.run(request)
        .await
        .with_header(header::CACHE_CONTROL, "no-cache, private")
}

#[middleware]
pub async fn authenticate(mcp: Section<McpSettings>, mut request: Request, next: Next) -> Response {
    let agent = identify(&request, mcp.highest_level())
        .await
        .unwrap_or_else(|error| {
            laravel::report(error);
            None
        });
    let Some(agent) = agent else {
        return unauthenticated(request.method());
    };
    request.extensions_mut().insert(agent);

    next.run(request).await
}

#[middleware]
pub async fn limit(
    mcp: Section<McpSettings>,
    Extension(agent): Extension<Agent>,
    request: Request,
    next: Next,
) -> laravel::Result<Response> {
    Throttle::per_minute(mcp.requests_per_minute.max(1))
        .bucket("feedback-board.mcp")
        .by(agent.key.id.to_string())
        .handle(request, next)
        .await
}

async fn identify(request: &Request, highest: AgentLevel) -> laravel::Result<Option<Agent>> {
    let Some(plain) = request.bearer_token() else {
        return Ok(None);
    };
    let Some(mut key) = FeedbackAgentKey::query()
        .filter(FeedbackAgentKey::key_hash.eq(hash(plain)))
        .first()
        .await?
    else {
        return Ok(None);
    };
    let Some(owner) = directory::find(&key.owner_type, &key.owner_id).await? else {
        return Ok(None);
    };
    if !owner.can(ReportPolicy::manage, ()).await? {
        return Ok(None);
    }
    remember_use(&mut key).await?;

    Ok(Some(Agent {
        level: key.level.min(highest),
        key,
        owner,
    }))
}

// Once a minute is enough for the list of keys.
async fn remember_use(key: &mut FeedbackAgentKey) -> laravel::Result<()> {
    let now: Timestamp = laravel::now().into();
    if key.last_used_at.is_none_or(|used| used <= now - 1.minute()) {
        update!(key {
            last_used_at: Some(now),
        })
        .await?;
    }

    Ok(())
}

fn unauthenticated(method: &Method) -> Response {
    let response = (
        StatusCode::UNAUTHORIZED,
        Json(json!({ "message": "Unauthenticated." })),
    )
        .into_response();

    match *method {
        Method::POST => response.with_header(header::WWW_AUTHENTICATE, CHALLENGE),
        _ => response,
    }
}

#[cfg(test)]
mod tests {
    use laravel::Application;
    use laravel::db::{self, col, values};
    use laravel::testing::prelude::*;

    use super::*;
    use crate::actions::agent_keys;
    use crate::mcp::testing::{ADDRESS, Client, takes_the_board_from, with_send};
    use crate::support::with_agents;

    const OUTCOMES: [&str; 4] = [
        "finish_report",
        "release_reply",
        "set_priority",
        "attach_fix_image",
    ];

    fn ping() -> serde_json::Value {
        json!({ "jsonrpc": "2.0", "id": 1, "method": "ping" })
    }

    fn two_a_minute() -> Application {
        with_agents("send")
            .with_config(|config, _| config.section_mut::<McpSettings>().requests_per_minute = 2)
            .create()
    }

    #[laravel::test(app = with_send)]
    async fn a_key_ends_with_the_rights_of_its_owner(app: Application) -> laravel::Result<()> {
        let [revoked, demoted, deleted, other] = [
            Client::new(&app, AgentLevel::Send).await?,
            Client::new(&app, AgentLevel::Send).await?,
            Client::new(&app, AgentLevel::Send).await?,
            Client::new(&app, AgentLevel::Send).await?,
        ];
        for client in [&revoked, &demoted, &deleted, &other] {
            client.send(ping()).await.assert_ok();
        }

        agent_keys::revoke(&revoked.owner, revoked.key.id).await?;
        takes_the_board_from(&demoted.owner).await?;
        db::table("users")
            .filter(col("id").eq(deleted.owner.id.parse::<i64>()?))
            .delete()
            .await?;
        db::table("feedback_agent_keys")
            .filter(col("id").eq(other.key.id))
            .update(values! { owner_type: "admin" })
            .await?;

        for client in [&revoked, &demoted, &deleted, &other] {
            client
                .send(ping())
                .await
                .assert_unauthorized()
                .assert_exact_json(json!({ "message": "Unauthenticated." }))
                .assert_header("www-authenticate", CHALLENGE);
        }
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn only_the_whole_key_opens_the_server(app: Application) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Send).await?;
        let plain = &client.plain;
        let altered = format!("{}!", &plain[..plain.len() - 1]);

        for wrong in ["", "fbk_", &altered, &plain[..20], &client.key.key_hash] {
            app.post(ADDRESS)
                .token(wrong)
                .json(ping())
                .await
                .assert_unauthorized();
        }
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn a_request_has_a_largest_size(app: Application) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Send).await?;
        let message = json!({ "jsonrpc": "2.0", "id": 1, "method": "a".repeat(3 << 20) });

        client.send(message).await.assert_status(413);
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn the_last_use_is_written_once_a_minute(app: Application) -> laravel::Result<()> {
        app.freeze_time();
        let client = Client::new(&app, AgentLevel::Notes).await?;
        let used =
            async || -> laravel::Result<_> { Ok(client.key.fresh().await?.unwrap().last_used_at) };
        assert_eq!(used().await?, None);

        client.send(ping()).await;
        let first = used().await?;
        assert!(first.is_some());

        app.travel(30.seconds());
        client.send(ping()).await;
        assert_eq!(used().await?, first);

        app.travel(31.seconds());
        client.send(ping()).await;
        assert!(used().await? > first);
        Ok(())
    }

    #[laravel::test(app = two_a_minute)]
    async fn each_key_has_a_limit_of_its_own(app: Application) -> laravel::Result<()> {
        app.freeze_time();
        let [first, second] = [
            Client::new(&app, AgentLevel::Notes).await?,
            Client::new(&app, AgentLevel::Notes).await?,
        ];

        for status in [200, 200, 429] {
            first.send(ping()).await.assert_status(status);
        }
        second.send(ping()).await.assert_ok();
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn a_failed_check_lets_nobody_in(app: Application) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Send).await?;
        db::table("feedback_agent_keys")
            .filter(col("id").eq(client.key.id))
            .update(values! { level: "no-such-level" })
            .await?;

        client
            .send(ping())
            .await
            .assert_unauthorized()
            .assert_exact_json(json!({ "message": "Unauthenticated." }))
            .assert_reported::<db::DatabaseError>();
        Ok(())
    }

    fn without_outcomes() -> Application {
        with_agents("off").create()
    }

    #[laravel::test(app = without_outcomes)]
    async fn the_application_decides_the_most_that_a_key_may_do(
        app: Application,
    ) -> laravel::Result<()> {
        let client = Client::new(&app, AgentLevel::Send).await?;

        assert_eq!(client.tools().await.len(), 5);
        for tool in OUTCOMES {
            assert!(client.lacks(tool).await, "{tool}");
        }
        Ok(())
    }

    #[laravel::test(app = with_send)]
    async fn a_key_is_offered_what_its_level_allows(app: Application) -> laravel::Result<()> {
        let notes = Client::new(&app, AgentLevel::Notes).await?;
        assert_eq!(notes.tools().await.len(), 5);
        for tool in OUTCOMES {
            assert!(notes.lacks(tool).await, "{tool}");
        }

        for level in [AgentLevel::Drafts, AgentLevel::Send] {
            let client = Client::new(&app, level).await?;
            assert_eq!(client.tools().await[5..], OUTCOMES);
            for tool in OUTCOMES {
                assert!(!client.lacks(tool).await, "{tool}");
            }
        }
        Ok(())
    }
}

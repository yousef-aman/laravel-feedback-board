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

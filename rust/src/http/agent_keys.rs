use laravel::axum::Extension;
use laravel::config::Section;
use laravel::http::StatusCode;
use laravel::prelude::*;
use laravel::validation::{Rule, Rules};
use serde_json::{Value, json};

use super::refusal::Refusal;
use crate::actions::agent_keys::{self, NotIssued};
use crate::connection::Connection;
use crate::current_user::CurrentUser;
use crate::models::{AgentLevel, FeedbackAgentKey, ReportPolicy};
use crate::settings::McpSettings;
use crate::texts::{Texts, Words};
use crate::time::iso;

#[laravel::input]
#[validate(anyone, rules = Self::rules)]
pub struct NewKey {
    #[validate(required, not_regex(r"\x00"), max_length(60))]
    name: String,
    #[validate(required)]
    level: AgentLevel,
}

impl NewKey {
    async fn rules(&self, _request: &Request, rules: Rules) -> laravel::Result<Rules> {
        let levels = laravel::config().section::<McpSettings>().levels();

        Ok(rules.field("level", [Rule::one_of(levels)]))
    }
}

pub async fn index(
    Extension(user): Extension<CurrentUser>,
    mcp: Section<McpSettings>,
) -> laravel::Result<Json<Value>> {
    authorize(&user, &mcp).await?;

    keys(&user).await
}

pub async fn store(
    Extension(user): Extension<CurrentUser>,
    mcp: Section<McpSettings>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<(StatusCode, Json<Value>)> {
    authorize(&user, &mcp).await?;
    let input: NewKey = request.validate().await?;

    let issued = agent_keys::issue(&user, &input.name, input.level)
        .await
        .map_err(|error| refused(error, &texts.current()))?;
    let connection = Connection::new(&laravel::config());

    Ok((
        StatusCode::CREATED,
        Json(json!({
            "data": {
                "key": document(&issued.key),
                "plain": issued.plain,
                "command": connection.command(&issued.plain),
                "json": connection.json(&issued.plain)?,
            },
        })),
    ))
}

pub async fn revoke(
    Params(id): Params<i64>,
    Extension(user): Extension<CurrentUser>,
    mcp: Section<McpSettings>,
) -> laravel::Result<Json<Value>> {
    authorize(&user, &mcp).await?;
    agent_keys::revoke(&user, id).await?;

    keys(&user).await
}

async fn authorize(user: &CurrentUser, mcp: &McpSettings) -> laravel::Result<()> {
    if !mcp.is_available() {
        laravel::abort!(404);
    }

    user.authorize(ReportPolicy::manage, ()).await
}

async fn keys(user: &CurrentUser) -> laravel::Result<Json<Value>> {
    let keys = FeedbackAgentKey::query()
        .filter(FeedbackAgentKey::owned_by(user))
        .order_by(FeedbackAgentKey::created_at.desc())
        .order_by(FeedbackAgentKey::id.desc())
        .get()
        .await?;

    Ok(Json(json!({
        "data": keys.iter().map(document).collect::<Vec<_>>(),
    })))
}

fn document(key: &FeedbackAgentKey) -> Value {
    json!({
        "id": key.id,
        "name": key.name,
        "level": key.level,
        "created_at": iso(key.created_at),
        "last_used_at": key.last_used_at.map(iso),
    })
}

fn refused(error: laravel::Error, words: &Words) -> laravel::Error {
    match error.downcast_ref() {
        Some(NotIssued::TooMany) => Refusal::new("limit", words.get("agents.limit")).into(),
        Some(NotIssued::Busy) => Refusal::new("busy", words.get("agents.busy")).into(),
        None => error,
    }
}

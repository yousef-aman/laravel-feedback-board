use laravel::axum::Extension;
use laravel::cache::LockTimeout;
use laravel::prelude::*;
use laravel::validation::{Rule, Rules};
use serde_json::Value;

use super::reports::{changed, document};
use crate::actions::prepared_replies::{self, Problem};
use crate::current_user::CurrentUser;
use crate::http::Refusal;
use crate::models::{FeedbackItem, FeedbackPreparedReply, Via};
use crate::settings::McpSettings;
use crate::texts::{Texts, Words};

#[laravel::input]
#[validate(anyone)]
pub struct Decision {
    // Of the reply as the screen showed it.
    #[validate(required)]
    fingerprint: String,
}

#[laravel::input]
#[validate(anyone, rules = Self::rules)]
pub struct NewText {
    #[validate(required)]
    fingerprint: String,
    // PostgreSQL refuses a text that has a NUL in it.
    #[validate(required, not_regex(r"\x00"))]
    body: String,
}

impl NewText {
    async fn rules(&self, _request: &Request, rules: Rules) -> laravel::Result<Rules> {
        let most = laravel::config().section::<McpSettings>().reply_max_chars;

        Ok(rules.field("body", [Rule::max_length(most)]))
    }
}

pub async fn send(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: Decision = request.validate().await?;

    let sent = async {
        let reply = waiting_on(&report).await?;
        prepared_replies::send(&reply, &user, Via::Board, &input.fingerprint).await
    };

    answer(sent.await, report.id, &user, &texts.current()).await
}

pub async fn approve(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: Decision = request.validate().await?;

    let approved = async {
        let reply = waiting_on(&report).await?;
        prepared_replies::approve(&reply, &user, Via::Board, &input.fingerprint).await
    };

    answer(approved.await, report.id, &user, &texts.current()).await
}

pub async fn edit(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: NewText = request.validate().await?;

    let edited = async {
        let reply = waiting_on(&report).await?;
        prepared_replies::edit(&reply, &input.body, &user, &input.fingerprint).await
    };

    answer(edited.await, report.id, &user, &texts.current()).await
}

pub async fn discard(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: Decision = request.validate().await?;

    let discarded = async {
        let reply = waiting_on(&report).await?;
        prepared_replies::discard(&reply, &input.fingerprint).await
    };

    answer(discarded.await, report.id, &user, &texts.current()).await
}

async fn waiting_on(report: &FeedbackItem) -> laravel::Result<FeedbackPreparedReply> {
    let reply = FeedbackPreparedReply::waiting_on(report).await?;

    Ok(reply.ok_or(Problem::NotWaiting)?)
}

async fn answer(
    done: laravel::Result<()>,
    report_id: i64,
    user: &CurrentUser,
    words: &Words,
) -> laravel::Result<Json<Value>> {
    let Err(error) = done else {
        return changed(report_id, user).await;
    };

    let code = match error.downcast_ref::<Problem>() {
        Some(Problem::Changed) => "changed",
        Some(Problem::ApproverGone) => "approver_gone",
        Some(_) => "gone",
        None if error.is::<LockTimeout>() => "busy",
        None => return Err(error),
    };
    let refusal = Refusal::new(code, words.get(&format!("outcomes.{code}")));

    Err(refusal.with(document(report_id, user).await?).into())
}

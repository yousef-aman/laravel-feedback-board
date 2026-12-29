use laravel::axum::Extension;
use laravel::prelude::*;
use laravel::resolve;
use laravel::validation::{Rule, Rules};
use serde_json::{Value, json};

use super::Refusal;
use crate::actions::texts::{self, Edit, NotEdited};
use crate::current_user::CurrentUser;
use crate::documents::text;
use crate::models::{
    AuthorRole, FeedbackAttachment, FeedbackComment, FeedbackItem, ReportPolicy, TextFormat,
};
use crate::texts::{Texts, Words};

const LONGEST_TEXT: usize = 16_000;

#[laravel::input]
#[validate(anyone, rules = Self::rules)]
pub struct EditedReport {
    // PostgreSQL refuses a text that has a NUL in it.
    #[validate(required, not_regex(r"\x00"), max_length(255))]
    title: String,
    // `null` takes it away. A request that forgets it changes nothing.
    #[validate(present, not_regex(r"\x00"))]
    description: Option<String>,
    #[validate(required)]
    format: TextFormat,
    // Of the text that the author started from.
    #[validate(present)]
    edited_at: Option<String>,
}

impl EditedReport {
    async fn rules(&self, request: &Request, rules: Rules) -> laravel::Result<Rules> {
        let report: FeedbackItem = request.bound().await?;
        let stored = report.description.unwrap_or_default();

        Ok(rules.field("description", [no_longer_than(&stored)]))
    }
}

#[laravel::input]
#[validate(anyone, rules = Self::rules)]
pub struct EditedComment {
    #[validate(not_regex(r"\x00"))]
    body: Option<String>,
    #[validate(required)]
    format: TextFormat,
    #[validate(present)]
    edited_at: Option<String>,
}

impl EditedComment {
    async fn rules(&self, request: &Request, rules: Rules) -> laravel::Result<Rules> {
        let comment: FeedbackComment = request.bound().await?;
        let text = if has_a_file_beside(comment.id).await? {
            Rule::present()
        } else {
            let words = resolve::<Texts>().await?.current();
            Rule::required().message(words.get("composer.empty"))
        };

        Ok(rules.field("body", [text, no_longer_than(&comment.body)]))
    }
}

pub async fn report(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    user.authorize(ReportPolicy::follow, &report).await?;
    let input: EditedReport = request.validate().await?;

    let description = Edit {
        text: input.description.as_deref(),
        format: input.format,
        seen: input.edited_at.as_deref(),
    };
    let edited = texts::edit_report(report.id, &input.title, description, &user).await;

    answer(edited, text::report(report.id).await?, &texts.current())
}

pub async fn comment(
    comment: FeedbackComment,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    if comment.author_role == AuthorRole::Ai || !comment.is_written_by(&user) {
        laravel::abort!(403);
    }
    comment.authorize(&user).await?;

    let input: EditedComment = request.validate().await?;

    let body = Edit {
        text: input.body.as_deref(),
        format: input.format,
        seen: input.edited_at.as_deref(),
    };
    let edited = texts::edit_comment(comment.id, comment.feedback_item_id, body, &user).await;

    answer(edited, text::comment(comment.id).await?, &texts.current())
}

// A text that was saved without this address can be longer, and has to stay editable.
fn no_longer_than(stored: &str) -> Rule {
    Rule::max_length(LONGEST_TEXT.max(stored.chars().count()))
}

// A file between the lines goes with the text.
async fn has_a_file_beside(comment_id: i64) -> laravel::Result<bool> {
    FeedbackAttachment::query()
        .filter(FeedbackAttachment::feedback_comment_id.eq(comment_id))
        .filter(FeedbackAttachment::inline_key.is_null())
        .exists()
        .await
}

// The text as it is now, also when it was refused.
fn answer(
    edited: laravel::Result<()>,
    document: Value,
    words: &Words,
) -> laravel::Result<Json<Value>> {
    let Err(error) = edited else {
        return Ok(Json(json!({ "data": document })));
    };

    let refusal = match error.downcast_ref::<NotEdited>() {
        Some(NotEdited::Closed) => Refusal::new("closed", words.get("edit.closed")),
        Some(NotEdited::Changed) => Refusal::new("changed", words.get("edit.changed")),
        None => return Err(error),
    };

    Err(refusal.with(document).into())
}

use laravel::axum::Extension;
use laravel::prelude::*;
use laravel::time::Timestamp;
use serde_json::{Value, json};

use super::Refusal;
use crate::actions::answers::{self, Answer};
use crate::current_user::CurrentUser;
use crate::documents::reporter;
use crate::models::{FeedbackItem, ReportPolicy};
use crate::texts::Texts;

#[laravel::input]
#[validate(anyone)]
pub struct NewAnswer {
    #[validate(required)]
    fixed: bool,
    #[validate(required)]
    asked_at: Timestamp,
    // PostgreSQL refuses a text that has a NUL in it.
    #[validate(not_regex(r"\x00"), max_length(16_000))]
    note: Option<String>,
}

pub async fn store(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    user.authorize(ReportPolicy::follow, &report).await?;
    let input: NewAnswer = request.validate().await?;

    let answer = match input.fixed {
        true => Answer::Fixed,
        false => Answer::NotFixed(input.note),
    };
    let is_saved = answers::save(report.id, input.asked_at, answer, &user).await?;
    let report = FeedbackItem::find_or_fail(report.id).await?;
    let document = reporter::report(report, &user).await?;
    if !is_saved {
        let refusal = Refusal::new("late", texts.current().get("answer.late"));
        return Err(refusal.with(document).into());
    }

    Ok(Json(json!({ "data": document })))
}

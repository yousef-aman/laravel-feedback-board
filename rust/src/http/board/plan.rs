use laravel::axum::Extension;
use laravel::prelude::*;
use laravel::time::civil::{Date, date};
use laravel::validation::{Field, RuleError, ValidationRule};
use serde_json::{Value, json};

use super::reports::document;
use crate::actions::plan::{Gone, due_date, labels, members};
use crate::current_user::CurrentUser;
use crate::documents::developer;
use crate::http::Refusal;
use crate::models::FeedbackItem;
use crate::texts::{Texts, Words};

const FIRST_DAY: Date = date(2000, 1, 1);

// A date field gives the year 26 for "26".
struct OfThisAge;

impl ValidationRule for OfThisAge {
    async fn validate(&self, field: &Field<'_>) -> Result<(), RuleError> {
        let day = field.value.and_then(|day| day.as_str()?.parse().ok());

        match day.is_none_or(|day: Date| day >= FIRST_DAY) {
            true => Ok(()),
            false => Err(field.reject(format!(
                "The :attribute field must be a date after or equal to {FIRST_DAY}."
            ))),
        }
    }
}

#[laravel::input]
#[validate(anyone)]
pub struct DueDate {
    #[validate(present, date, OfThisAge)]
    due_on: Option<Date>,
}

#[laravel::input]
#[validate(anyone)]
pub struct LabelOnReport {
    #[validate(required)]
    label: i64,
    #[validate(required)]
    on: bool,
}

#[laravel::input]
#[validate(anyone)]
pub struct MemberOfReport {
    // Of the team.
    #[validate(required)]
    member: String,
    #[validate(required)]
    on: bool,
}

pub async fn team(Extension(user): Extension<CurrentUser>) -> laravel::Result<Json<Value>> {
    Ok(Json(json!({ "data": developer::team(&user).await? })))
}

pub async fn due_date(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: DueDate = request.validate().await?;

    let changed = due_date::set(report.id, input.due_on, &user).await;

    answer(changed, report.id, &user, &texts.current()).await
}

pub async fn label(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: LabelOnReport = request.validate().await?;

    let changed = match input.on {
        true => labels::put_on(report.id, input.label).await,
        false => labels::take_off(report.id, input.label).await,
    };

    answer(changed, report.id, &user, &texts.current()).await
}

pub async fn member(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: MemberOfReport = request.validate().await?;

    let changed = match input.on {
        true => members::add(report.id, &input.member, &user).await,
        false => members::remove(report.id, &input.member, &user).await,
    };

    answer(changed, report.id, &user, &texts.current()).await
}

// The report as it is now, also when what was to change is gone.
pub async fn answer(
    changed: laravel::Result<()>,
    report_id: i64,
    user: &CurrentUser,
    words: &Words,
) -> laravel::Result<Json<Value>> {
    match changed {
        Err(error) if error.is::<Gone>() => {
            let refusal = Refusal::new("gone", words.get("plan.gone"));

            Err(refusal.with(document(report_id, user).await?).into())
        }
        changed => {
            changed?;

            super::reports::changed(report_id, user).await
        }
    }
}

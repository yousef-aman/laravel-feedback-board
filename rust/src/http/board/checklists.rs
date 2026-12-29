use laravel::axum::Extension;
use laravel::http::Created;
use laravel::prelude::*;
use laravel::validation::Sometimes;
use serde::Deserialize;
use serde_json::Value;

use super::PlanId;
use super::plan::answer;
use crate::actions::plan::checklists::{self, TaskChange, TaskPlace};
use crate::current_user::CurrentUser;
use crate::models::FeedbackItem;
use crate::texts::Texts;

#[derive(Deserialize)]
pub struct OfChecklist {
    checklist: PlanId,
}

#[derive(Deserialize)]
pub struct OfTask {
    task: PlanId,
}

#[laravel::input]
#[validate(anyone)]
pub struct Checklist {
    // PostgreSQL refuses a text that has a NUL in it.
    #[validate(required, not_regex(r"\x00"), max_length(120))]
    title: String,
}

#[laravel::input]
#[validate(anyone)]
pub struct NewTask {
    #[validate(required, not_regex(r"\x00"), max_length(500))]
    text: String,
}

#[laravel::input]
#[validate(anyone)]
pub struct ChangedTask {
    #[validate(required, not_regex(r"\x00"), max_length(500))]
    text: Sometimes<String>,
    #[validate(required)]
    done: Sometimes<bool>,
}

#[laravel::input]
#[validate(anyone)]
pub struct MovedTask {
    #[validate(required)]
    checklist: i64,
    // The tasks that it was dropped between.
    above: Option<i64>,
    below: Option<i64>,
}

pub async fn store(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Created<Value>> {
    let input: Checklist = request.validate().await?;

    let added = checklists::add(report.id, &input.title).await;
    let Json(document) = answer(added, report.id, &user, &texts.current()).await?;

    Ok(Created(document))
}

pub async fn update(
    report: FeedbackItem,
    Params(of): Params<OfChecklist>,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: Checklist = request.validate().await?;

    let renamed = checklists::rename(report.id, of.checklist.0, &input.title).await;

    answer(renamed, report.id, &user, &texts.current()).await
}

pub async fn delete(
    report: FeedbackItem,
    Params(of): Params<OfChecklist>,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
) -> laravel::Result<Json<Value>> {
    let deleted = checklists::delete(report.id, of.checklist.0).await;

    answer(deleted, report.id, &user, &texts.current()).await
}

pub async fn store_task(
    report: FeedbackItem,
    Params(of): Params<OfChecklist>,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Created<Value>> {
    let input: NewTask = request.validate().await?;

    let added = checklists::add_task(report.id, of.checklist.0, &input.text).await;
    let Json(document) = answer(added, report.id, &user, &texts.current()).await?;

    Ok(Created(document))
}

pub async fn update_task(
    report: FeedbackItem,
    Params(of): Params<OfTask>,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: ChangedTask = request.validate().await?;

    let change = TaskChange {
        text: input.text.present().map(String::as_str),
        done: input.done.present().copied(),
    };
    let changed = checklists::change_task(report.id, of.task.0, change).await;

    answer(changed, report.id, &user, &texts.current()).await
}

pub async fn move_task(
    report: FeedbackItem,
    Params(of): Params<OfTask>,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: MovedTask = request.validate().await?;

    let place = TaskPlace {
        checklist: input.checklist,
        above: input.above,
        below: input.below,
    };
    let moved = checklists::move_task(report.id, of.task.0, place).await;

    answer(moved, report.id, &user, &texts.current()).await
}

pub async fn delete_task(
    report: FeedbackItem,
    Params(of): Params<OfTask>,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
) -> laravel::Result<Json<Value>> {
    let deleted = checklists::delete_task(report.id, of.task.0).await;

    answer(deleted, report.id, &user, &texts.current()).await
}

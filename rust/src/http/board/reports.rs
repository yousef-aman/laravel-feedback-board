use laravel::axum::Extension;
use laravel::http::{Created, UploadedFile};
use laravel::prelude::*;
use serde_json::{Value, json};

use super::refused_move;
use crate::actions::reports;
use crate::current_user::CurrentUser;
use crate::documents::developer;
use crate::http::new_comment::NewComment;
use crate::models::{AuthorRole, FeedbackItem, Priority, Status, TextFormat};
use crate::texts::Texts;

#[laravel::input]
#[validate(anyone)]
pub struct NewStatus {
    #[validate(required)]
    status: Status,
    // The status that the screen showed.
    #[validate(required)]
    shown: Status,
}

#[laravel::input]
#[validate(anyone)]
pub struct NewPriority {
    #[validate(present)]
    priority: Option<Priority>,
}

#[laravel::input]
#[validate(anyone)]
pub struct NewAssignee {
    #[validate(present, one_of(["me"]))]
    assignee: Option<String>,
}

#[laravel::input]
#[validate(anyone)]
pub struct Comment {
    // PostgreSQL refuses a text that has a NUL in it.
    #[validate(not_regex(r"\x00"), max_length(16_000))]
    body: Option<String>,
    format: Option<TextFormat>,
    #[validate(required)]
    internal: bool,
    file: Option<UploadedFile>,
    #[validate(regex(r"^[a-z0-9]{8,32}$"))]
    key: Option<String>,
}

pub async fn show(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
) -> laravel::Result<Json<Value>> {
    Ok(Json(
        json!({ "data": developer::report(report, &user).await? }),
    ))
}

pub async fn status(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: NewStatus = request.validate().await?;

    let moved = reports::move_to(report.id, input.status, input.shown, &user).await;
    if let Err(error) = moved {
        let refusal = refused_move(error, report.id, "outcomes.busy", &texts.current())?;
        Err(refusal.with(document(report.id, &user).await?))?;
    }

    changed(report.id, &user).await
}

pub async fn priority(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: NewPriority = request.validate().await?;

    reports::set_priority(report.id, input.priority, &user).await?;

    changed(report.id, &user).await
}

pub async fn assignee(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: NewAssignee = request.validate().await?;

    // It can only be the developer who asks.
    let assignee = input.assignee.map(|_| &user);
    reports::assign(report.id, assignee, &user).await?;

    changed(report.id, &user).await
}

pub async fn comment(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Created<Value>> {
    let input: Comment = request.validate().await?;

    let comment = NewComment {
        report_id: report.id,
        role: AuthorRole::Developer,
        is_internal: input.internal,
        body: input.body,
        format: input.format,
        file: input.file,
        key: input.key,
    };
    let id = comment
        .save(request.headers(), &user, &texts.current())
        .await?;

    Ok(Created(json!({
        "data": { "comment_id": id, "report": document(report.id, &user).await? },
    })))
}

pub async fn changed(report_id: i64, user: &CurrentUser) -> laravel::Result<Json<Value>> {
    Ok(Json(json!({ "data": document(report_id, user).await? })))
}

// The report as it is now.
pub async fn document(report_id: i64, user: &CurrentUser) -> laravel::Result<Value> {
    developer::report(FeedbackItem::find_or_fail(report_id).await?, user).await
}

use laravel::axum::Extension;
use laravel::prelude::*;
use serde_json::{Value, json};

use crate::current_user::CurrentUser;
use crate::documents::reporter;
use crate::models::{FeedbackItem, ReportPolicy};

pub async fn index(Extension(user): Extension<CurrentUser>) -> laravel::Result<Json<Value>> {
    if user.access().await?.is_none() {
        laravel::abort!(403);
    }

    Ok(Json(json!({ "data": reporter::reports(&user).await? })))
}

pub async fn show(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
) -> laravel::Result<Json<Value>> {
    user.authorize(ReportPolicy::follow, &report).await?;

    Ok(Json(
        json!({ "data": reporter::report(report, &user).await? }),
    ))
}

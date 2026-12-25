use laravel::axum::Extension;
use laravel::prelude::*;
use serde_json::{Value, json};

use super::refused_move;
use crate::actions::reports;
use crate::current_user::CurrentUser;
use crate::documents::developer;
use crate::models::Status;
use crate::texts::Texts;

#[laravel::input]
#[validate(anyone)]
pub struct Place {
    #[validate(required)]
    report: i64,
    #[validate(required)]
    status: Status,
    // The column that the card was in on the screen.
    #[validate(required)]
    shown: Status,
}

pub async fn index(Extension(user): Extension<CurrentUser>) -> laravel::Result<Json<Value>> {
    Ok(Json(json!({ "data": developer::board(&user).await? })))
}

pub async fn place(
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: Place = request.validate().await?;

    let moved = reports::move_to(input.report, input.status, input.shown, &user).await;
    // The board as it is now, after a refusal too.
    if let Err(error) = moved {
        let refusal = refused_move(error, input.report, "agents.busy", &texts.current())?;
        Err(refusal.with(developer::board(&user).await?))?;
    }

    index(Extension(user)).await
}

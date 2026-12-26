use laravel::axum::Extension;
use laravel::prelude::*;
use serde_json::{Value, json};

use super::refused_move;
use crate::actions::places::Place;
use crate::actions::reports;
use crate::current_user::CurrentUser;
use crate::documents::developer;
use crate::models::Status;
use crate::texts::Texts;

#[laravel::input]
#[validate(anyone)]
pub struct Move {
    #[validate(required)]
    report: i64,
    #[validate(required)]
    status: Status,
    // The column that the card was in on the screen.
    #[validate(required)]
    shown: Status,
    // The cards that it was dropped between.
    above: Option<i64>,
    below: Option<i64>,
}

pub async fn index(Extension(user): Extension<CurrentUser>) -> laravel::Result<Json<Value>> {
    Ok(Json(json!({ "data": developer::board(&user).await? })))
}

pub async fn place(
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: Move = request.validate().await?;

    let place = Place {
        above: input.above,
        below: input.below,
    };
    let moved = reports::put(input.report, input.status, place, input.shown, &user).await;
    // The board as it is now, after a refusal too.
    if let Err(error) = moved {
        let refusal = refused_move(error, input.report, "agents.busy", &texts.current())?;
        Err(refusal.with(developer::board(&user).await?))?;
    }

    index(Extension(user)).await
}

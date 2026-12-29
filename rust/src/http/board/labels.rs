use laravel::http::Created;
use laravel::prelude::*;
use serde_json::{Value, json};

use super::PlanId;
use crate::actions::plan::{Gone, labels};
use crate::documents::developer;
use crate::http::Refusal;
use crate::models::LabelColor;
use crate::texts::Texts;

#[laravel::input]
#[validate(anyone)]
pub struct Label {
    // PostgreSQL refuses a text that has a NUL in it.
    #[validate(required, not_regex(r"\x00"), max_length(50))]
    name: String,
    #[validate(required)]
    color: LabelColor,
}

pub async fn store(request: Request) -> laravel::Result<Created<Value>> {
    let input: Label = request.validate().await?;

    let label = labels::add(&input.name, input.color).await?;

    Ok(Created(json!({
        "data": { "id": label.id, "labels": developer::labels().await? },
    })))
}

pub async fn update(
    Params(PlanId(id)): Params<PlanId>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Json<Value>> {
    let input: Label = request.validate().await?;

    match labels::change(id, &input.name, input.color).await {
        Err(error) if error.is::<Gone>() => {
            let refusal = Refusal::new("gone", texts.current().get("plan.gone"));

            Err(refusal.with(developer::labels().await?.into()).into())
        }
        changed => {
            changed?;

            every_label().await
        }
    }
}

pub async fn delete(Params(PlanId(id)): Params<PlanId>) -> laravel::Result<Json<Value>> {
    labels::delete(id).await?;

    every_label().await
}

async fn every_label() -> laravel::Result<Json<Value>> {
    Ok(Json(json!({ "data": developer::labels().await? })))
}

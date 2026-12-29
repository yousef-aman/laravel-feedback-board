mod cards;
mod checklists;
mod labels;
mod plan;
mod prepared_replies;
mod reports;

use laravel::axum::Extension;
use laravel::cache::LockTimeout;
use laravel::http::{Next, Response, middleware};
use laravel::prelude::*;
use laravel::routing::Router;
use serde::Deserialize;

use super::middleware::to_the_end;
use super::{Refusal, uploads};
use crate::actions::reports::ReopenedByReporter;
use crate::current_user::CurrentUser;
use crate::models::ReportPolicy;
use crate::settings::Settings;
use crate::texts::Words;

pub fn routes(route: &mut Router, settings: &Settings) {
    route
        .prefix("/board")
        .middleware(only_developers)
        .group(|route| {
            route.get("/", cards::index);
            route.get("/reports/{feedback_item}", reports::show);
            route.get("/team", plan::team);

            route.middleware(to_the_end).group(|route| {
                route.post("/moves", cards::place);
                route.post("/labels", labels::store);
                route.post("/labels/{label}", labels::update);
                route.post("/labels/{label}/delete", labels::delete);

                route.prefix("/reports/{feedback_item}").group(|route| {
                    route.post("/status", reports::status);
                    route.post("/priority", reports::priority);
                    route.post("/assignee", reports::assignee);
                    route
                        .post("/comments", reports::comment)
                        .middleware(uploads(settings));

                    route.post("/due", plan::due_date);
                    route.post("/labels", plan::label);
                    route.post("/members", plan::member);
                    route.post("/checklists", checklists::store);
                    route.post("/checklists/{checklist}", checklists::update);
                    route.post("/checklists/{checklist}/delete", checklists::delete);
                    route.post("/checklists/{checklist}/tasks", checklists::store_task);
                    route.post("/tasks/{task}", checklists::update_task);
                    route.post("/tasks/{task}/move", checklists::move_task);
                    route.post("/tasks/{task}/delete", checklists::delete_task);

                    route.post("/prepared/send", prepared_replies::send);
                    route.post("/prepared/approve", prepared_replies::approve);
                    route.post("/prepared/edit", prepared_replies::edit);
                    route.post("/prepared/discard", prepared_replies::discard);
                });
            });
        });
}

// Of a label, a checklist or a task. A number that is too large only names nothing.
#[derive(Deserialize)]
#[serde(try_from = "String")]
pub struct PlanId(i64);

impl TryFrom<String> for PlanId {
    type Error = &'static str;

    fn try_from(id: String) -> Result<Self, Self::Error> {
        if id.bytes().all(|byte| byte.is_ascii_digit()) {
            Ok(Self(id.parse().unwrap_or(i64::MAX)))
        } else {
            Err("not a number")
        }
    }
}

#[middleware]
async fn only_developers(
    Extension(user): Extension<CurrentUser>,
    request: Request,
    next: Next,
) -> laravel::Result<Response> {
    user.authorize(ReportPolicy::manage, ()).await?;

    Ok(next.run(request).await)
}

fn refused_move(
    error: laravel::Error,
    report_id: i64,
    busy: &str,
    words: &Words,
) -> laravel::Result<Refusal> {
    if error.is::<ReopenedByReporter>() {
        let id = report_id.to_string();

        Ok(Refusal::new(
            "reopened",
            words.fill("answer.move_refused", &[("id", &id)]),
        ))
    } else if error.is::<LockTimeout>() {
        Ok(Refusal::new("busy", words.get(busy)))
    } else {
        Err(error)
    }
}

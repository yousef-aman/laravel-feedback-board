mod cards;
mod prepared_replies;
mod reports;

use laravel::axum::Extension;
use laravel::cache::LockTimeout;
use laravel::http::{Next, Response, middleware};
use laravel::prelude::*;
use laravel::routing::Router;
use laravel::task;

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

            route.middleware(to_the_end).group(|route| {
                route.post("/moves", cards::place);

                route.prefix("/reports/{feedback_item}").group(|route| {
                    route.post("/status", reports::status);
                    route.post("/priority", reports::priority);
                    route.post("/assignee", reports::assignee);
                    route
                        .post("/comments", reports::comment)
                        .middleware(uploads(settings));

                    route.post("/prepared/send", prepared_replies::send);
                    route.post("/prepared/approve", prepared_replies::approve);
                    route.post("/prepared/edit", prepared_replies::edit);
                    route.post("/prepared/discard", prepared_replies::discard);
                });
            });
        });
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

// A browser that goes away stops its request. A change would then be saved without anyone hearing
// of it.
#[middleware]
async fn to_the_end(request: Request, next: Next) -> laravel::Result<Response> {
    Ok(task::spawn(async move { next.run(request).await }).await?)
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

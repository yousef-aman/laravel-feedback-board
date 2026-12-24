mod cards;

use laravel::axum::Extension;
use laravel::cache::LockTimeout;
use laravel::http::{Next, Response, middleware};
use laravel::prelude::*;
use laravel::routing::Router;
use laravel::task;

use super::Refusal;
use crate::actions::reports::ReopenedByReporter;
use crate::current_user::CurrentUser;
use crate::models::ReportPolicy;
use crate::texts::Words;

pub fn routes(route: &mut Router) {
    route.middleware(only_developers).group(|route| {
        route.get("/board", cards::index);

        route.middleware(to_the_end).group(|route| {
            route.post("/board/moves", cards::place);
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

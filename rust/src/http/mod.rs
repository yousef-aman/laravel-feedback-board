pub mod attachments;
pub mod config;
pub mod pages;
pub mod reports;

mod middleware;
mod refusal;

use laravel::auth::Authenticate;
use laravel::http::middleware::{LimitUploads, Throttle};
use laravel::routing::Router;

use crate::NAMESPACE;
use crate::settings::Settings;
pub use middleware::answer_as_api;
use middleware::{identify, read_signed_query};
pub use refusal::Refusal;

/// The most bytes of an upload that the framework lets in, and the room for a form around a file.
const USUAL_UPLOAD: u64 = 16 * 1024 * 1024;
const FORM: u64 = 1024 * 1024;

pub fn routes(route: &mut Router, settings: &Settings) {
    route.prefix(&settings.route_prefix).group(|route| {
        route.middleware((Authenticate, identify)).group(|route| {
            route.get("/feedback", pages::reports);
            route.get("/feedback/board", pages::board);
            route.get("/attachments/{feedback_attachment}", attachments::show);
        });

        route
            .prefix("/api/v1")
            .middleware((read_signed_query, Authenticate, identify))
            .group(|route| {
                route.get("/config", config::show);
                route
                    .post("/reports", reports::store)
                    .middleware(limit("reports", settings.rate_limit));
                route
                    .post("/reports/{feedback_item}/attachments", attachments::store)
                    .middleware((limit("files", attachments::PER_MINUTE), uploads(settings)));
            });
    });
}

/// A limit for one user, whatever they sign in from.
fn limit(name: &str, per_minute: u32) -> Throttle {
    Throttle::per_minute(per_minute.max(1)).bucket(format!("{NAMESPACE}.{name}"))
}

/// Lets in a file that is a little too large, so that the answer can name it.
fn uploads(settings: &Settings) -> LimitUploads {
    let bytes = settings.max_bytes().saturating_add(FORM).max(USUAL_UPLOAD);

    LimitUploads::bytes(usize::try_from(bytes).unwrap_or(usize::MAX))
}

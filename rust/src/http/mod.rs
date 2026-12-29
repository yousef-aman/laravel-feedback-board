pub mod agent_keys;
pub mod answers;
pub mod attachments;
pub mod config;
pub mod edits;
pub mod my_reports;
pub mod prepared_images;
pub mod replies;
pub mod reports;

mod board;
mod middleware;
mod new_comment;
mod once;
mod refusal;

use laravel::auth::Authenticate;
use laravel::http::middleware::{
    ConvertEmptyStringsToNull, LimitUploads, Throttle, Timeout, TrimStrings,
};
use laravel::routing::Router;
use laravel::time::ToSpan;

use crate::settings::Settings;
use crate::{NAMESPACE, pages};
pub use middleware::{answer_as_api, never_stored, to_the_end};
use middleware::{identify, read_signed_query};
pub use refusal::Refusal;

const FRAMEWORK_LIMIT: u64 = 16 * 1024 * 1024;
const FORM_AROUND_A_FILE: u64 = 1024 * 1024;
const UPLOAD_MINUTES: i64 = 5;

pub fn routes(route: &mut Router, settings: &Settings) {
    route.prefix(&settings.route_prefix).group(|route| {
        route.middleware((Authenticate, identify)).group(|route| {
            route.get("/feedback", pages::reports);
            route.get("/feedback/board", pages::board);
            route.get("/attachments/{feedback_attachment}", attachments::show);
            route.get("/prepared-replies/{id}/image", prepared_images::show);
        });

        route
            .prefix("/api/v1")
            // An application that only has panels of Filament for Rust takes these two out.
            .middleware((TrimStrings::default(), ConvertEmptyStringsToNull::default()))
            .middleware((read_signed_query, Authenticate, identify))
            .group(|route| {
                route.get("/config", config::show);
                route.get("/reports", my_reports::index);
                route.get("/reports/{feedback_item}", my_reports::show);
                route.get("/agent-keys", agent_keys::index);

                route.middleware(to_the_end).group(|route| {
                    route
                        .post("/reports", reports::store)
                        .middleware(limit("reports", settings.reports_per_minute));
                    route
                        .post("/reports/{feedback_item}/attachments", attachments::store)
                        .middleware((limit("files", attachments::PER_MINUTE), uploads(settings)));
                    route
                        .post("/reports/{feedback_item}/replies", replies::store)
                        .middleware((limit("replies", replies::PER_MINUTE), uploads(settings)));
                    route
                        .post("/reports/{feedback_item}/answer", answers::store)
                        .middleware(limit("replies", replies::PER_MINUTE));
                    route
                        .post(
                            "/comments/{feedback_comment}/attachments",
                            attachments::store_on_comment,
                        )
                        .middleware((limit("files", attachments::PER_MINUTE), uploads(settings)));
                    route
                        .post("/reports/{feedback_item}/edit", edits::report)
                        .middleware(limit("replies", replies::PER_MINUTE));
                    route
                        .post("/comments/{feedback_comment}/edit", edits::comment)
                        .middleware(limit("replies", replies::PER_MINUTE));
                    route.post("/agent-keys", agent_keys::store);
                    route.post("/agent-keys/{id}/revoke", agent_keys::revoke);
                });

                board::routes(route, settings);
            });
    });
}

fn limit(name: &str, per_minute: u32) -> Throttle {
    Throttle::per_minute(per_minute).bucket(format!("{NAMESPACE}.{name}"))
}

// A file that is a little too large is let in, so that the answer can name it. A slow connection has
// time to send one.
pub fn uploads(settings: &Settings) -> (LimitUploads, Timeout) {
    let bytes = settings
        .max_bytes()
        .saturating_add(FORM_AROUND_A_FILE)
        .max(FRAMEWORK_LIMIT);

    (
        LimitUploads::bytes(usize::try_from(bytes).unwrap_or(usize::MAX)),
        Timeout::after(UPLOAD_MINUTES.minutes()),
    )
}

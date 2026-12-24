pub mod agent_keys;
pub mod attachments;
pub mod config;
pub mod reports;

mod middleware;
mod refusal;

use laravel::auth::Authenticate;
use laravel::http::middleware::{LimitUploads, Throttle};
use laravel::routing::Router;

use crate::settings::Settings;
use crate::{NAMESPACE, pages};
pub use middleware::{answer_as_api, never_stored};
use middleware::{identify, read_signed_query};
pub use refusal::Refusal;

const FRAMEWORK_LIMIT: u64 = 16 * 1024 * 1024;
const FORM_AROUND_A_FILE: u64 = 1024 * 1024;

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
                    .middleware(limit("reports", settings.reports_per_minute));
                route
                    .post("/reports/{feedback_item}/attachments", attachments::store)
                    .middleware((limit("files", attachments::PER_MINUTE), uploads(settings)));
                route.get("/agent-keys", agent_keys::index);
                route.post("/agent-keys", agent_keys::store);
                route.post("/agent-keys/{id}/revoke", agent_keys::revoke);
            });
    });
}

fn limit(name: &str, per_minute: u32) -> Throttle {
    Throttle::per_minute(per_minute.max(1)).bucket(format!("{NAMESPACE}.{name}"))
}

// A file that is a little too large is let in, so that the answer can name it.
fn uploads(settings: &Settings) -> LimitUploads {
    let bytes = settings
        .max_bytes()
        .saturating_add(FORM_AROUND_A_FILE)
        .max(FRAMEWORK_LIMIT);

    LimitUploads::bytes(usize::try_from(bytes).unwrap_or(usize::MAX))
}

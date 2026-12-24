mod access;
mod client;
mod endpoint;
mod fix_image;
mod images;
mod message;
mod origin;
mod presenter;
mod prompt;
mod protocol;
mod reply_text;
mod server;
mod skill;
#[cfg(test)]
mod testing;
mod tools;

use laravel::http::Method;
use laravel::http::middleware::Throttle;
use laravel::routing::Router;

use crate::NAMESPACE;
use crate::connection::PATH;
use crate::http::{to_the_end, uploads};
use crate::settings::Settings;

// An agent has a key instead of a session, so these routes are in no group of the application.
pub fn routes(route: &mut Router, settings: &Settings) {
    route
        .prefix(&settings.route_prefix)
        .middleware(access::never_shared)
        .group(|route| {
            route
                .middleware((
                    access::authenticate,
                    access::limit,
                    origin::check,
                    to_the_end,
                ))
                .group(|route| {
                    route.post(PATH, endpoint::receive);
                    route.on(&[Method::GET, Method::DELETE], PATH, endpoint::refuse);
                });
            route
                .post(&format!("{PATH}/fix-image/{{id}}"), fix_image::store)
                .middleware((
                    to_the_end,
                    Throttle::per_minute(10).bucket(format!("{NAMESPACE}.fix-image")),
                    uploads(settings),
                ));
        });
}

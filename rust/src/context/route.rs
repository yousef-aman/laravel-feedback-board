use laravel::http::Request;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

const MAX_PATH: usize = 255;

// Only the request for a page knows its route, so the address that its form sends to carries it.
#[derive(Clone, Deserialize, Serialize)]
pub struct PageRoute {
    path: String,
    uri: String,
    handler: String,
}

impl PageRoute {
    pub fn of(request: &Request) -> Option<Self> {
        let path = request.uri().path();
        let route = request.current_route()?;

        (path.len() <= MAX_PATH).then(|| Self {
            path: path.to_owned(),
            uri: route.uri().to_owned(),
            handler: route.handler().to_owned(),
        })
    }

    // A page can change its address without asking the server.
    pub fn is_of(&self, path: &str) -> bool {
        self.path == path
    }

    pub fn uri(&self) -> &str {
        match self.uri.trim_start_matches('/') {
            "" => "/",
            uri => uri,
        }
    }

    pub fn handler(&self) -> Option<Value> {
        // A route without a function of its own is "Closure", "view about" or "app::routes::{{closure}}".
        let is_function = self.handler.contains("::") && !self.handler.contains([' ', '{']);
        // The package's own page is where the reporter happened to be, not what the report is about.
        let is_own = self
            .handler
            .starts_with(concat!(env!("CARGO_CRATE_NAME"), "::"));

        (is_function && !is_own).then(|| json!({ "kind": "function", "class": self.handler }))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_a_function_of_the_application_is_the_handler() {
        for (handler, expected) in [
            ("app::http::handlers::orders::show", true),
            ("feedback_board::pages::reports", false),
            ("Closure", false),
            ("filament::profile::routes<User>::{{closure}}", false),
            ("view about", false),
            ("redirect 302 Found → https://app.test/a::b", false),
        ] {
            let route = PageRoute {
                path: "/orders/15".to_owned(),
                uri: "/orders/{order}".to_owned(),
                handler: handler.to_owned(),
            };

            assert_eq!(route.handler().is_some(), expected, "{handler}");
        }
    }
}

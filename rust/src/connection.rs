use laravel::axum::http::Uri;
use laravel::axum::http::uri::Scheme;
use laravel::config::Config;
use laravel::prelude::*;
use laravel::url;
use serde_json::json;

use crate::json::pretty;
use crate::settings::Settings;

pub const PATH: &str = "/mcp";

// How the agent of a developer finds this application.
pub struct Connection {
    name: String,
    address: String,
}

impl Connection {
    pub fn new(config: &Config) -> Self {
        let prefix = &config.section::<Settings>().route_prefix;
        let address = url::to(&format!("{}{PATH}", prefix.trim_matches('/')));

        Self {
            name: name(&config.app.name),
            address: secure(address, &config.app.url),
        }
    }

    pub fn command(&self, key: &str) -> String {
        format!(
            "claude mcp add --transport http {} {} --header \"Authorization: Bearer {key}\"",
            self.name, self.address
        )
    }

    pub fn json(&self, key: &str) -> laravel::Result<String> {
        pretty(&json!({
            "mcpServers": {
                (&*self.name): {
                    "type": "http",
                    "url": self.address,
                    "headers": { "Authorization": format!("Bearer {key}") },
                },
            },
        }))
    }
}

fn name(application: &str) -> String {
    match application.ascii().slug() {
        slug if slug.is_empty() => "feedback-board".to_owned(),
        slug => format!("feedback-{slug}"),
    }
}

// Behind a proxy that ends TLS and isn't trusted, a request seems to come over plain HTTP.
pub fn secure(address: String, application: &str) -> String {
    let (Ok(uri), Ok(application)) = (address.parse::<Uri>(), application.parse::<Uri>()) else {
        return address;
    };
    let (Some(authority), Some(path)) = (application.authority(), uri.path_and_query()) else {
        return address;
    };
    if uri.scheme() != Some(&Scheme::HTTP)
        || application.scheme() != Some(&Scheme::HTTPS)
        || uri.host() != Some(authority.host())
    {
        return address;
    }

    format!("https://{authority}{path}")
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_connection_is_named_after_the_application() {
        for (application, connection) in [
            ("My Shop", "feedback-my-shop"),
            ("Café", "feedback-cafe"),
            ("", "feedback-board"),
            ("!!!", "feedback-board"),
        ] {
            assert_eq!(name(application), connection, "{application}");
        }
        assert!(name("متجر الرياض").is_ascii());
    }

    #[test]
    fn an_address_is_as_secure_as_the_application() {
        for (address, application, secured) in [
            (
                "http://app.test/mcp?token=1",
                "https://app.test",
                "https://app.test/mcp?token=1",
            ),
            (
                "http://app.test:8080/mcp",
                "https://app.test:8443/base",
                "https://app.test:8443/mcp",
            ),
            (
                "http://app.test/mcp",
                "http://app.test",
                "http://app.test/mcp",
            ),
            (
                "http://other.test/mcp",
                "https://app.test",
                "http://other.test/mcp",
            ),
            (
                "https://app.test/mcp",
                "https://app.test:1",
                "https://app.test/mcp",
            ),
            ("http://app.test/mcp", "", "http://app.test/mcp"),
        ] {
            assert_eq!(secure(address.to_owned(), application), secured);
        }
    }
}

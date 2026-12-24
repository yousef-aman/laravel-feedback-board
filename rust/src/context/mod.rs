mod commit;
mod inertia;

use std::path::PathBuf;

use laravel::config::app::App;
use serde_json::{Map, Value, json};

const MAX_VERSION: usize = 64;

/// Tells the developers of a report which code it is about.
pub struct Context {
    root: PathBuf,
    app: Value,
}

impl Context {
    /// The version is read once: a later checkout is not the code that this process runs.
    pub fn new(app: &App, version: Option<&str>) -> Self {
        let version = version
            .map(str::trim)
            .filter(|version| !version.is_empty())
            .map(|version| version.chars().take(MAX_VERSION).collect())
            .or_else(|| commit::current(&app.base_path));
        let mut about = json!({
            "environment": app.env.as_str(),
            "stack": {
                "language": "rust",
                "framework": "laravel",
                "framework_version": laravel::VERSION,
            },
        });
        if let Some(version) = version {
            about["version"] = version.into();
        }

        Self {
            root: app.base_path.clone(),
            app: about,
        }
    }

    /// The context of a page, from its address and the name of its Inertia component. Both come
    /// from the browser. What can't be worked out is left out.
    pub async fn of_page(&self, address: Option<&str>, component: Option<&str>) -> Value {
        let mut page = Map::new();
        if let Some(path) = address.and_then(path) {
            page.insert("path".to_owned(), path.into());
        }
        if let Some(component) = component
            && let Some(file) = inertia::page_file(&self.root, component).await
        {
            page.insert(
                "inertia".to_owned(),
                json!({ "component": component, "file": file }),
            );
        }

        let mut context = json!({ "v": 1, "app": self.app });
        if !page.is_empty() {
            context["page"] = page.into();
        }

        context
    }
}

/// The path of a web address, without its query.
fn path(address: &str) -> Option<String> {
    let (scheme, rest) = address.split_once("://")?;
    if !["http", "https"]
        .iter()
        .any(|web| scheme.eq_ignore_ascii_case(web))
    {
        return None;
    }

    let rest = rest.split(['?', '#']).next().unwrap_or_default();
    let (host, path) = rest.split_once('/').unwrap_or((rest, ""));

    (!host.is_empty()).then(|| format!("/{}", path.trim_start_matches('/')))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_the_path_of_a_web_address_is_kept() {
        for (address, expected) in [
            (
                "https://app.test/orders/15/edit?token=secret#total",
                Some("/orders/15/edit"),
            ),
            ("HTTP://app.test:8080//orders", Some("/orders")),
            ("https://app.test", Some("/")),
            ("https://app.test?token=secret", Some("/")),
            ("https:///orders", None),
            ("/orders", None),
            ("file:///etc/passwd", None),
            ("javascript:alert(1)", None),
            ("", None),
        ] {
            assert_eq!(path(address).as_deref(), expected, "{address}");
        }
    }

    #[tokio::test]
    async fn a_context_names_the_version_that_the_application_sets() {
        let app = App::default();

        for (version, expected) in [
            (Some("  2.4.1  "), Some("2.4.1".to_owned())),
            (Some(&*"é".repeat(100)), Some("é".repeat(64))),
            (Some(" "), None),
            (None, None),
        ] {
            let context = Context::new(&app, version).of_page(None, None).await;

            assert_eq!(
                context["app"].get("version").and_then(Value::as_str),
                expected.as_deref()
            );
            assert_eq!(context["app"]["stack"]["language"], "rust");
            assert!(context.get("page").is_none());
        }
    }
}

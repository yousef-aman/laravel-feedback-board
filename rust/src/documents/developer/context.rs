use serde_json::{Value, json};

use crate::models::FeedbackItem;

// Where the reporter was, and with what: only what is known.
pub fn context(report: &FeedbackItem) -> Vec<Value> {
    let Some(meta) = &report.meta else {
        return Vec::new();
    };
    let route = text(meta, "/context/page/route/name")
        .filter(|name| !name.is_empty())
        .or_else(|| text(meta, "/context/page/route/uri"));
    let code = meta.pointer("/context/page/handler").and_then(code);

    [
        ("page_url", text(meta, "/url")),
        ("browser", text(meta, "/user_agent")),
        ("locale", text(meta, "/locale")),
        ("route", route),
        ("code", code.as_deref()),
        ("frontend_file", text(meta, "/context/page/inertia/file")),
        ("app_version", text(meta, "/context/app/version")),
    ]
    .into_iter()
    .filter_map(|(field, value)| Some((field, value.filter(|value| !value.trim().is_empty())?)))
    .map(|(field, value)| {
        let href = web_link(value).filter(|_| field == "page_url");

        json!({ "field": field, "value": value, "href": href })
    })
    .collect()
}

// The browser of the reporter sends the address, and `javascript:` in a link would run.
pub fn web_link(address: &str) -> Option<&str> {
    let (scheme, _) = address.split_once("://")?;
    let is_web = ["http", "https"]
        .iter()
        .any(|web| scheme.eq_ignore_ascii_case(web));

    is_web.then_some(address)
}

fn code(handler: &Value) -> Option<String> {
    let text = |name| text(handler, name).filter(|text| !text.is_empty());

    if let Some(file) = text("/file") {
        return Some(match handler["line"].as_i64() {
            Some(line) => format!("{file}:{line}"),
            None => file.to_owned(),
        });
    }

    let class = text("/class")?;
    Some(match text("/method") {
        Some(method) => format!("{class}@{method}"),
        None => class.to_owned(),
    })
}

fn text<'a>(value: &'a Value, path: &str) -> Option<&'a str> {
    value.pointer(path)?.as_str()
}

#[cfg(test)]
mod tests {
    use laravel::model::create;

    use super::*;
    use crate::support::create;

    async fn context_of(meta: Value) -> laravel::Result<Vec<(String, String, Value)>> {
        let report = create!(FeedbackItem::factory() { meta }).await?;

        Ok(context(&report)
            .iter()
            .map(|row| {
                let text = |name: &str| row[name].as_str().unwrap().to_owned();

                (text("field"), text("value"), row["href"].clone())
            })
            .collect())
    }

    #[laravel::test(app = create)]
    async fn the_context_is_a_list_of_what_is_known() -> laravel::Result<()> {
        let page = json!({
            "route": { "name": "orders.show", "uri": "orders/{order}" },
            "handler": { "file": "src/orders.rs", "line": 12, "class": "Orders" },
            "inertia": { "file": "resources/js/pages/orders/show.tsx" },
        });

        let rows = context_of(json!({
            "url": "https://app.test/orders/7",
            "user_agent": "Mozilla/5.0",
            "locale": "ar",
            "context": { "page": page, "app": { "version": "4f2a9c1" } },
        }))
        .await?;

        assert_eq!(
            rows,
            [
                (
                    "page_url",
                    "https://app.test/orders/7",
                    json!("https://app.test/orders/7")
                ),
                ("browser", "Mozilla/5.0", json!(null)),
                ("locale", "ar", json!(null)),
                ("route", "orders.show", json!(null)),
                ("code", "src/orders.rs:12", json!(null)),
                (
                    "frontend_file",
                    "resources/js/pages/orders/show.tsx",
                    json!(null)
                ),
                ("app_version", "4f2a9c1", json!(null)),
            ]
            .map(|(field, value, href)| (field.to_owned(), value.to_owned(), href))
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn what_is_unknown_is_left_out() -> laravel::Result<()> {
        for meta in [
            json!(null),
            json!({}),
            json!({ "url": null, "user_agent": 7, "locale": "  ", "context": "none" }),
            json!({ "context": { "page": { "route": null, "handler": {} }, "app": [] } }),
        ] {
            assert_eq!(context_of(meta).await?, []);
        }
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_route_without_a_name_and_code_without_a_file_are_named_by_the_rest()
    -> laravel::Result<()> {
        for (page, value) in [
            (
                json!({ "route": { "name": "", "uri": "orders" } }),
                "orders",
            ),
            (json!({ "handler": { "file": "a.rs" } }), "a.rs"),
            (
                json!({ "handler": { "class": "Orders", "method": "show" } }),
                "Orders@show",
            ),
            (json!({ "handler": { "class": "Orders" } }), "Orders"),
        ] {
            let rows = context_of(json!({ "context": { "page": page } })).await?;

            assert_eq!(rows.len(), 1, "{value}");
            assert_eq!(rows[0].1, value);
        }
        Ok(())
    }

    #[test]
    fn only_an_address_of_the_web_becomes_a_link() {
        for (address, is_link) in [
            ("https://app.test/orders/7", true),
            ("HTTP://app.test", true),
            ("javascript:alert(1)", false),
            ("javascript://app.test/%0Aalert(1)", false),
            ("data:text/html,x", false),
            ("/orders/7", false),
            ("", false),
        ] {
            assert_eq!(web_link(address), is_link.then_some(address));
        }
    }
}

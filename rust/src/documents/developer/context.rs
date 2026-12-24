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

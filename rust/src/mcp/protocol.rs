use std::borrow::Cow;

use base64::Engine;
use base64::engine::general_purpose::STANDARD;
use laravel::http::HeaderMap;
use rmcp::model::{ErrorCode, ErrorData, ProtocolVersion, RequestMetaObject};
use serde_json::json;

use super::message::Message;

// A client agrees on one of these in `initialize`, best first.
pub const AGREED_VERSIONS: [ProtocolVersion; 3] = [
    ProtocolVersion::V_2025_11_25,
    ProtocolVersion::V_2025_06_18,
    ProtocolVersion::V_2025_03_26,
];
// Its requests need no `initialize`.
pub const LATEST_VERSION: ProtocolVersion = ProtocolVersion::V_2026_07_28;

const VERSION: &str = "MCP-Protocol-Version";
const METHOD: &str = "Mcp-Method";
const NAME: &str = "Mcp-Name";

// What a proxy reads in the headers has to be what the server reads in the body.
pub fn check(message: &Message, headers: &HeaderMap) -> Result<(), ErrorData> {
    let name = match message.method.as_str() {
        "tools/call" | "prompts/get" => message.params.get("name"),
        "resources/read" => message.params.get("uri"),
        _ => None,
    };
    let name = name.and_then(|name| name.as_str());

    if !message.describes_its_client() {
        check_agreed_version(headers)?;
        check_header(headers, METHOD, Some(&message.method))?;
        return check_header(headers, NAME, name);
    }

    let version = message.meta.protocol_version();
    check_required_header(
        headers,
        VERSION,
        version.as_ref().map(ProtocolVersion::as_str),
    )?;
    check_required_header(headers, METHOD, Some(&message.method))?;
    if name.is_some() {
        check_required_header(headers, NAME, name)?;
    }

    check_client(&message.meta)
}

fn check_agreed_version(headers: &HeaderMap) -> Result<(), ErrorData> {
    match value(headers, VERSION)? {
        None => Ok(()),
        Some(version)
            if AGREED_VERSIONS
                .iter()
                .any(|known| known.as_str() == version) =>
        {
            Ok(())
        }
        Some(version) if version == LATEST_VERSION.as_str() => {
            Err(missing(RequestMetaObject::DRAFT_REQUIRED_KEYS[0]))
        }
        Some(version) => Err(unsupported(&version, &AGREED_VERSIONS)),
    }
}

fn check_client(meta: &RequestMetaObject) -> Result<(), ErrorData> {
    if let Some(key) = meta.missing_required_keys(&LATEST_VERSION).first() {
        return Err(missing(key));
    }

    match meta.protocol_version() {
        Some(version) if version != LATEST_VERSION => {
            Err(unsupported(version.as_str(), &[LATEST_VERSION]))
        }
        _ => Ok(()),
    }
}

fn check_required_header(
    headers: &HeaderMap,
    name: &str,
    expected: Option<&str>,
) -> Result<(), ErrorData> {
    if value(headers, name)?.is_none() {
        return Err(mismatch(format!("The [{name}] header is required.")));
    }

    check_header(headers, name, expected)
}

fn check_header(headers: &HeaderMap, name: &str, expected: Option<&str>) -> Result<(), ErrorData> {
    match (value(headers, name)?, expected) {
        (Some(value), Some(expected)) if value != expected => Err(mismatch(format!(
            "The [{name}] header value [{value}] does not match the request body value [{expected}]."
        ))),
        _ => Ok(()),
    }
}

// `None` for a header that is missing or empty.
fn value<'a>(headers: &'a HeaderMap, name: &str) -> Result<Option<Cow<'a, str>>, ErrorData> {
    let Some(value) = headers.get(name) else {
        return Ok(None);
    };
    let value = value.to_str().map_err(|_| {
        mismatch(format!(
            "The [{name}] header value contains invalid characters."
        ))
    })?;

    Ok(match value.trim() {
        "" => None,
        value => Some(decoded(value).map_or(Cow::Borrowed(value), Cow::Owned)),
    })
}

// A client writes a value in Base64 when a header can't carry it as it is.
fn decoded(value: &str) -> Option<String> {
    let encoded = value.strip_prefix("=?base64?")?.strip_suffix("?=")?;

    String::from_utf8(STANDARD.decode(encoded).ok()?).ok()
}

fn mismatch(problem: String) -> ErrorData {
    ErrorData::header_mismatch(format!("Header mismatch: {problem}"), None)
}

fn missing(key: &str) -> ErrorData {
    let problem =
        format!("Invalid params: The request [_meta] is missing the required [{key}] member.");

    ErrorData::invalid_params(problem, None)
}

fn unsupported(version: &str, supported: &[ProtocolVersion]) -> ErrorData {
    ErrorData::new(
        ErrorCode::UNSUPPORTED_PROTOCOL_VERSION,
        "Unsupported protocol version",
        Some(json!({ "supported": supported, "requested": version })),
    )
}

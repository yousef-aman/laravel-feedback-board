use laravel::axum::Extension;
use laravel::axum::body::Bytes;
use laravel::http::{HeaderMap, StatusCode, header};
use laravel::prelude::*;
use rmcp::model::{ErrorCode, JsonRpcError, JsonRpcResponse, JsonRpcVersion2_0};

use super::access::Agent;
use super::message::Message;
use super::server;

pub async fn receive(
    Extension(agent): Extension<Agent>,
    headers: HeaderMap,
    body: Bytes,
) -> Response {
    let message = match Message::read(&body) {
        Ok(message) => message,
        Err(error) => return failed(*error),
    };
    let Some(id) = message.id.clone() else {
        return StatusCode::ACCEPTED.into_response();
    };

    match server::answer(message, &headers, &agent).await {
        Ok(result) => Json(JsonRpcResponse {
            jsonrpc: JsonRpcVersion2_0,
            id,
            result,
        })
        .into_response(),
        Err(error) => failed(JsonRpcError::new(Some(id), error)),
    }
}

// The server starts no conversation of its own and keeps no session, so there is nothing to listen
// to or to end.
pub async fn refuse() -> Response {
    StatusCode::METHOD_NOT_ALLOWED
        .into_response()
        .with_header(header::ALLOW, "POST")
}

fn failed(error: JsonRpcError) -> Response {
    let status = match error.error.code {
        ErrorCode::METHOD_NOT_FOUND => StatusCode::NOT_FOUND,
        _ => StatusCode::BAD_REQUEST,
    };

    (status, Json(error)).into_response()
}

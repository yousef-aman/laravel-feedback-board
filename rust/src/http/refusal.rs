use laravel::errors::Status;
use laravel::http::{Response, StatusCode};
use laravel::prelude::*;
use serde_json::json;

/// A refusal that the screens word themselves, by its code.
#[derive(Debug, thiserror::Error, Status)]
#[error("{message}")]
#[status(409)]
pub struct Refusal {
    code: &'static str,
    message: &'static str,
}

impl Refusal {
    pub const fn new(code: &'static str, message: &'static str) -> Self {
        Self { code, message }
    }

    pub fn to_response(&self, status: StatusCode) -> Response {
        (
            status,
            Json(json!({ "message": self.message, "code": self.code })),
        )
            .into_response()
    }
}

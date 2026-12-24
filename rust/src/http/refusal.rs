use laravel::errors::Status;
use laravel::http::{Response, StatusCode};
use laravel::prelude::*;
use serde_json::{Value, json};

// The screens word a refusal themselves, by its code.
#[derive(Debug, thiserror::Error, Status)]
#[error("{message}")]
#[status(409)]
pub struct Refusal {
    code: &'static str,
    message: String,
    data: Option<Value>,
}

impl Refusal {
    pub fn new(code: &'static str, message: impl Into<String>) -> Self {
        Self {
            code,
            message: message.into(),
            data: None,
        }
    }

    #[allow(
        dead_code,
        reason = "the refusals that carry a document come with their routes"
    )]
    pub fn with(mut self, document: Value) -> Self {
        self.data = Some(document);
        self
    }

    pub fn to_response(&self, status: StatusCode) -> Response {
        let mut answer = json!({ "message": self.message, "code": self.code });
        if let Some(document) = &self.data {
            answer["data"] = document.clone();
        }

        (status, Json(answer)).into_response()
    }
}

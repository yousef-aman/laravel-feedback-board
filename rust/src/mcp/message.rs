use rmcp::model::{ErrorData, JsonObject, JsonRpcError, RequestId, RequestMetaObject};
use serde_json::Value;

#[derive(Debug)]
pub struct Message {
    // A notification has none, and gets no answer.
    pub id: Option<RequestId>,
    pub method: String,
    pub params: JsonObject,
    pub meta: RequestMetaObject,
}

impl Message {
    pub fn read(body: &[u8]) -> Result<Self, Box<JsonRpcError>> {
        let body = serde_json::from_slice(body).map_err(|_| {
            let problem = "Parse error: Invalid JSON was received by the server.";
            answer(None, ErrorData::parse_error(problem, None))
        })?;
        let mut members = object(body)
            .ok_or_else(|| answer(None, invalid_request("The request must be a JSON object.")))?;
        let id = members
            .remove("id")
            .map(serde_json::from_value::<RequestId>)
            .transpose()
            .map_err(|_| {
                answer(
                    None,
                    invalid_request("The [id] member must be a string, number."),
                )
            })?;

        Self::with_id(id.clone(), members).map_err(|error| answer(id, error))
    }

    fn with_id(id: Option<RequestId>, mut members: JsonObject) -> Result<Self, ErrorData> {
        if members.get("jsonrpc").and_then(Value::as_str) != Some("2.0") {
            return Err(invalid_request(
                "The [jsonrpc] member must be exactly [2.0].",
            ));
        }
        let Some(Value::String(method)) = members.remove("method") else {
            return Err(invalid_request(
                "The [method] member is required and must be a string.",
            ));
        };
        let params = take_object(&mut members, "params")?;
        let meta = params.get("_meta").cloned();

        Ok(Self {
            id,
            method,
            params,
            meta: meta
                .and_then(|meta| serde_json::from_value(meta).ok())
                .unwrap_or_default(),
        })
    }

    // Since 2026-07-28 every request says what its client is. Before, a client said it once, in
    // `initialize`.
    pub fn describes_its_client(&self) -> bool {
        RequestMetaObject::DRAFT_REQUIRED_KEYS
            .iter()
            .any(|key| self.meta.contains_key(*key))
    }
}

pub fn take_object(members: &mut JsonObject, name: &str) -> Result<JsonObject, ErrorData> {
    let Some(value) = members.remove(name) else {
        return Ok(JsonObject::new());
    };

    object(value).ok_or_else(|| {
        let problem = format!("Invalid params: The [{name}] member must be an object.");
        ErrorData::invalid_params(problem, None)
    })
}

// Some clients write an empty object as an empty list.
fn object(value: Value) -> Option<JsonObject> {
    match value {
        Value::Object(members) => Some(members),
        Value::Array(items) if items.is_empty() => Some(JsonObject::new()),
        _ => None,
    }
}

fn answer(id: Option<RequestId>, error: ErrorData) -> Box<JsonRpcError> {
    Box::new(JsonRpcError::new(id, error))
}

fn invalid_request(problem: &str) -> ErrorData {
    ErrorData::invalid_request(format!("Invalid Request: {problem}"), None)
}

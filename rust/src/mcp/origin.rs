use laravel::axum::http::Uri;
use laravel::http::{Next, StatusCode, header, middleware};
use laravel::prelude::*;
use rmcp::model::{ErrorData, JsonRpcError};

// A page of another site must not reach the server through the browser of a developer.
#[middleware]
pub async fn check(request: Request, next: Next) -> Response {
    let sites = request.headers().get_all(header::ORIGIN);
    let application = Site::of(&laravel::config().app.url);
    if sites.iter().all(|site| {
        site.to_str()
            .ok()
            .and_then(Site::of)
            .is_some_and(|site| site.is_local() || Some(&site) == application.as_ref())
    }) {
        return next.run(request).await;
    }

    let problem = "Forbidden: The request origin is not allowed.";
    let error = JsonRpcError::new(None, ErrorData::invalid_request(problem, None));

    (StatusCode::FORBIDDEN, Json(error)).into_response()
}

#[derive(Debug, PartialEq, Eq)]
struct Site {
    scheme: String,
    host: String,
    port: u16,
}

impl Site {
    fn of(address: &str) -> Option<Self> {
        let uri: Uri = address.trim().to_lowercase().parse().ok()?;
        let scheme = uri.scheme_str()?;
        let port = match scheme {
            "http" => 80,
            "https" => 443,
            _ => return None,
        };

        Some(Self {
            scheme: scheme.to_owned(),
            host: uri.host()?.to_owned(),
            port: uri.port_u16().unwrap_or(port),
        })
    }

    fn is_local(&self) -> bool {
        ["localhost", "127.0.0.1", "[::1]"].contains(&&*self.host)
    }
}

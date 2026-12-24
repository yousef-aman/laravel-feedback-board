use laravel::cache::LockTimeout;
use laravel::config::Section;
use laravel::http::{StatusCode, UploadedFile};
use laravel::prelude::*;
use laravel::validation::ValidationError;
use serde_json::json;

use crate::actions::prepared_replies::{self, Problem};
use crate::files::Upload;
use crate::models::FeedbackPreparedReply;
use crate::settings::{McpSettings, Settings};

#[laravel::query]
struct Ticket {
    token: Option<String>,
}

#[laravel::input]
#[validate(anyone)]
struct NewImage {
    #[validate(required)]
    image: UploadedFile,
}

// There is no session and no key. The token is the only permission, and nobody learns what is wrong with it.
pub async fn store(
    Params(id): Params<String>,
    settings: Section<Settings>,
    mcp: Section<McpSettings>,
    request: Request,
) -> laravel::Result<Response> {
    let refused = || Ok(StatusCode::NOT_FOUND.into_response());
    let ticket: Ticket = request.query().await?;
    let Some((id, token)) = id.parse::<i64>().ok().zip(ticket.token) else {
        return refused();
    };
    if !mcp.outcomes_on() {
        return refused();
    }
    let Some(reply) = FeedbackPreparedReply::find(id)
        .await?
        .filter(|reply| prepared_replies::takes_image(reply, &token))
    else {
        return refused();
    };

    let input: NewImage = match request.validate().await {
        Ok(input) => input,
        Err(ValidationError::Invalid(invalid)) => {
            let problems = invalid.errors().values().flatten().cloned().collect();
            return Ok(wrong(problems));
        }
        Err(ValidationError::Failed(error)) => return Err(error),
    };
    let extensions = settings.image_extensions();
    let Some(upload) = Upload::of_type(input.image, &extensions).await? else {
        let extensions = extensions.join(", ");
        let problem = format!("The image field must be a file of type: {extensions}.");
        return Ok(wrong(vec![problem]));
    };
    if upload.size() > settings.max_bytes() {
        let most = settings.max_kb;
        let problem = format!("The image field must not be greater than {most} kilobytes.");
        return Ok(wrong(vec![problem]));
    }

    match prepared_replies::add_image(&reply, token, upload).await {
        Ok(()) => Ok(Json(json!({ "stored": true })).into_response()),
        Err(error) if error.is::<Problem>() => refused(),
        Err(error) if error.is::<LockTimeout>() => {
            Ok(StatusCode::SERVICE_UNAVAILABLE.into_response())
        }
        Err(error) => Err(error),
    }
}

fn wrong(problems: Vec<String>) -> Response {
    let answer = Json(json!({ "errors": problems }));

    (StatusCode::UNPROCESSABLE_ENTITY, answer).into_response()
}

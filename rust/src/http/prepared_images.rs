use laravel::axum::Extension;
use laravel::config::Section;
use laravel::http::header;
use laravel::prelude::*;
use laravel::storage;

use super::attachments::PICTURE_POLICY;
use crate::current_user::CurrentUser;
use crate::files;
use crate::models::{FeedbackPreparedReply, ReplyImage, ReportPolicy};
use crate::settings::McpSettings;

// The image that comes with a prepared reply. It is part of the comment once the reply is sent.
pub async fn show(
    Params(id): Params<i64>,
    Extension(user): Extension<CurrentUser>,
    settings: Section<McpSettings>,
) -> laravel::Result<Response> {
    laravel::abort_if(!settings.outcomes_on(), 404)?;
    user.authorize(ReportPolicy::manage, ()).await?;

    let reply = FeedbackPreparedReply::find_or_fail(id).await?;
    let ReplyImage {
        disk: Some(disk),
        path: Some(path),
        name: Some(name),
        mime: Some(mime),
        ..
    } = reply.image
    else {
        laravel::abort!(404);
    };
    laravel::abort_if(!files::is_image(Some(&mime), &name), 404)?;
    let disk = storage::disk(&disk)?;
    laravel::abort_if(disk.missing(&path).await?, 404)?;

    Ok(disk
        .response(&path)?
        .name(&name)
        .content_type(mime.to_lowercase())
        .into_response()
        .with_header(header::CONTENT_SECURITY_POLICY, PICTURE_POLICY)
        .with_header(header::CACHE_CONTROL, "private, no-store"))
}

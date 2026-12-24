use laravel::axum::Extension;
use laravel::http::{StatusCode, UploadedFile, header};
use laravel::prelude::*;
use laravel::storage;
use laravel::time::Timestamp;
use serde_json::{Value, json};

use super::refusal::Refusal;
use crate::current_user::CurrentUser;
use crate::files::{self, Upload};
use crate::models::{FeedbackAttachment, FeedbackComment, FeedbackItem, ReportPolicy};
use crate::texts::Texts;

/// The files that one user may add a minute.
pub const PER_MINUTE: u32 = 60;

/// A picture opens in the browser, where nothing in it can run.
const PICTURE_POLICY: &str =
    "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox";

#[laravel::input]
#[validate(anyone)]
pub struct NewFile {
    #[validate(required)]
    file: UploadedFile,
}

/// Adds a file to a report that was sent a moment ago.
pub async fn store(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<(StatusCode, Json<Value>)> {
    user.authorize(ReportPolicy::add_file, &report).await?;
    if laravel::now().timestamp() > open_until(&report) {
        Err(Refusal::new(
            "expired",
            "The window for adding files to this report has closed.",
        ))?;
    }

    let words = texts.current();
    let input: NewFile = request.validate().await?;
    let upload = Upload::check(input.file, &words).await?;
    let file = files::add_to_report(&report, upload, words).await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({ "data": { "id": file.id, "name": file.original_name, "size": file.size } })),
    ))
}

/// When a report stops taking files.
pub fn open_until(report: &FeedbackItem) -> Timestamp {
    report.created_at + 30.minutes()
}

/// Opens a file for the reporter and the developers. The files of a note are the developers' own.
pub async fn show(
    file: FeedbackAttachment,
    Extension(user): Extension<CurrentUser>,
) -> laravel::Result<Response> {
    let report = FeedbackItem::find_or_fail(file.feedback_item_id).await?;
    user.authorize(ReportPolicy::view, &report).await?;
    if is_internal(&file).await? {
        user.authorize(ReportPolicy::manage, ()).await?;
    }

    let disk = storage::disk(&file.disk)?;
    if disk.missing(&file.path).await? {
        laravel::abort!(404);
    }
    let Some(mime) = file.mime.as_ref().filter(|_| file.is_image()) else {
        return Ok(disk
            .download(&file.path)?
            .name(&file.original_name)
            .into_response());
    };

    Ok(disk
        .response(&file.path)?
        .name(&file.original_name)
        .content_type(mime.to_lowercase())
        .into_response()
        .with_header(header::CONTENT_SECURITY_POLICY, PICTURE_POLICY)
        .with_header(header::CACHE_CONTROL, "private, max-age=3600"))
}

/// Whether a file belongs to a note. A comment that isn't there any more could have been one.
async fn is_internal(file: &FeedbackAttachment) -> laravel::Result<bool> {
    let Some(id) = file.feedback_comment_id else {
        return Ok(false);
    };

    Ok(FeedbackComment::find(id)
        .await?
        .is_none_or(|comment| comment.is_internal))
}

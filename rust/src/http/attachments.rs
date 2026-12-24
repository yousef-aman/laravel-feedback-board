use laravel::axum::Extension;
use laravel::config::Section;
use laravel::http::{Created, StatusCode, UploadedFile, header};
use laravel::prelude::*;
use laravel::storage;
use laravel::time::Timestamp;
use serde_json::{Value, json};

use super::refusal::Refusal;
use crate::current_user::CurrentUser;
use crate::documents::attachment::attachment;
use crate::files::{self, Upload};
use crate::models::{AuthorRole, FeedbackAttachment, FeedbackComment, FeedbackItem, ReportPolicy};
use crate::settings::Settings;
use crate::texts::Texts;

pub const PER_MINUTE: u32 = 60;

// A picture opens in the browser, where nothing in it may run.
pub const PICTURE_POLICY: &str =
    "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox";

#[laravel::input]
#[validate(anyone)]
pub struct NewFile {
    #[validate(required)]
    file: UploadedFile,
}

pub async fn store(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    settings: Section<Settings>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<(StatusCode, Json<Value>)> {
    user.authorize(ReportPolicy::follow, &report).await?;
    if laravel::now().timestamp() > open_until(report.created_at) {
        Err(Refusal::new(
            "expired",
            "The window for adding files to this report has closed.",
        ))?;
    }

    let words = texts.current();
    let input: NewFile = request.validate().await?;
    let upload = Upload::check(input.file, &settings.allowed_extensions(), &words).await?;
    let file = files::add(report.id, None, Some(user), upload, words).await?;

    Ok((
        StatusCode::CREATED,
        Json(json!({ "data": { "id": file.id, "name": file.original_name, "size": file.size } })),
    ))
}

pub async fn store_on_comment(
    comment: FeedbackComment,
    Extension(user): Extension<CurrentUser>,
    settings: Section<Settings>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Created<Value>> {
    if !comment.is_written_by(&user) {
        laravel::abort!(403);
    }
    // What the comment itself was allowed by.
    let is_reporter = comment.author_role == AuthorRole::Reporter;
    if is_reporter {
        let report = FeedbackItem::find_or_fail(comment.feedback_item_id).await?;
        user.authorize(ReportPolicy::follow, &report).await?;
    } else {
        user.authorize(ReportPolicy::manage, ()).await?;
    }

    let words = texts.current();
    if laravel::now().timestamp() > open_until(comment.created_at) {
        Err(Refusal::new("expired", words.get("composer.images_failed")))?;
    }

    let input: NewFile = request.validate().await?;
    let upload = Upload::check(input.file, &settings.image_extensions(), &words).await?;
    let file = files::add(
        comment.feedback_item_id,
        Some(comment.id),
        is_reporter.then_some(user),
        upload,
        words,
    )
    .await?;

    Ok(Created(json!({ "data": attachment(&file)? })))
}

pub fn open_until(created_at: Timestamp) -> Timestamp {
    created_at + 30.minutes()
}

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

async fn is_internal(file: &FeedbackAttachment) -> laravel::Result<bool> {
    let Some(id) = file.feedback_comment_id else {
        return Ok(false);
    };

    // A comment that isn't there any more could have been a note.
    Ok(FeedbackComment::find(id)
        .await?
        .is_none_or(|comment| comment.is_internal))
}

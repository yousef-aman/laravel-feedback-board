use laravel::axum::Extension;
use laravel::http::{Created, UploadedFile};
use laravel::prelude::*;
use serde_json::{Value, json};

use super::new_comment::NewComment;
use crate::current_user::CurrentUser;
use crate::documents::reporter;
use crate::models::{AuthorRole, FeedbackItem, ReportPolicy, TextFormat};
use crate::texts::Texts;

// Together with the answers to "Did this fix the problem?".
pub const PER_MINUTE: u32 = 20;

#[laravel::input]
#[validate(anyone)]
pub struct NewReply {
    // PostgreSQL refuses a text that has a NUL in it.
    #[validate(not_regex(r"\x00"), max_length(16_000))]
    body: Option<String>,
    format: Option<TextFormat>,
    file: Option<UploadedFile>,
    #[validate(regex(r"^[a-z0-9]{8,32}$"))]
    key: Option<String>,
}

pub async fn store(
    report: FeedbackItem,
    Extension(user): Extension<CurrentUser>,
    texts: Inject<Texts>,
    request: Request,
) -> laravel::Result<Created<Value>> {
    user.authorize(ReportPolicy::follow, &report).await?;
    let input: NewReply = request.validate().await?;

    let reply = NewComment {
        report_id: report.id,
        role: AuthorRole::Reporter,
        is_internal: false,
        body: input.body,
        format: input.format,
        file: input.file,
        key: input.key,
    };
    let id = reply
        .save(request.headers(), &user, &texts.current())
        .await?;
    let report = FeedbackItem::find_or_fail(report.id).await?;

    Ok(Created(json!({
        "data": { "comment_id": id, "report": reporter::report(report, &user).await? },
    })))
}

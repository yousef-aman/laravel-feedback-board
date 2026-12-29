use laravel::db::{self, col, values};
use laravel::time::Timestamp;

use super::User;

// What the team writes, without its routes.
pub async fn comment_by(
    author: &User,
    role: &str,
    report_id: i64,
    is_internal: bool,
) -> laravel::Result<i64> {
    let now = laravel::now();

    db::table("feedback_comments")
        .insert_get_id(
            values! {
                feedback_item_id: report_id,
                author_type: "user",
                author_id: author.id.to_string(),
                author_role: role,
                body: format!("Written by {}", author.name),
                is_internal: is_internal,
                created_at: &now,
                updated_at: &now,
            },
            "id",
        )
        .await
}

pub async fn file_of(report_id: i64, comment_id: Option<i64>, name: &str) -> laravel::Result<i64> {
    file_with(report_id, comment_id, name, None).await
}

// One without a key stands beside the text.
pub async fn file_with(
    report_id: i64,
    comment_id: Option<i64>,
    name: &str,
    key: Option<&str>,
) -> laravel::Result<i64> {
    let now = laravel::now();

    db::table("feedback_attachments")
        .insert_get_id(
            values! {
                feedback_item_id: report_id,
                feedback_comment_id: comment_id,
                disk: "local",
                path: format!("feedback-board/{report_id}/{name}"),
                original_name: name,
                mime: "image/png",
                size: 9,
                inline_key: key,
                created_at: &now,
                updated_at: &now,
            },
            "id",
        )
        .await
}

pub async fn time_of(report_id: i64, column: &str) -> laravel::Result<Option<Timestamp>> {
    db::table("feedback_items")
        .filter(col("id").eq(report_id))
        .value(column)
        .await
}

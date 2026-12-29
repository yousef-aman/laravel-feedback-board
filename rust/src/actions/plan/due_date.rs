use laravel::db;
use laravel::model::{create, update};
use laravel::time::civil::Date;
use serde_json::json;

use crate::current_user::CurrentUser;
use crate::models::{ActivityAction, FeedbackActivity, FeedbackItem};

pub async fn set(report_id: i64, due_on: Option<Date>, user: &CurrentUser) -> laravel::Result<()> {
    db::transaction(async |_| {
        let mut report = FeedbackItem::locked(report_id).await?;
        let from = report.due_on;
        if from == due_on {
            return Ok(());
        }

        update!(report { due_on }).await?;
        create!(FeedbackActivity {
            feedback_item_id: report_id,
            actor_type: Some(&user.kind),
            actor_id: Some(&user.id),
            action: ActivityAction::DueChanged,
            properties: Some(json!({ "from": from, "to": due_on })),
        })
        .await?;

        Ok(())
    })
    .await
}

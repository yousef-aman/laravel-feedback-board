use laravel::db;
use laravel::model::{create, update};

use super::Gone;
use crate::models::{FeedbackItem, FeedbackLabel, LabelColor};

pub async fn add(name: &str, color: LabelColor) -> laravel::Result<FeedbackLabel> {
    create!(FeedbackLabel { name, color }).await
}

pub async fn change(id: i64, name: &str, color: LabelColor) -> laravel::Result<()> {
    let mut label = FeedbackLabel::find(id).await?.ok_or(Gone)?;

    update!(label { name, color }).await
}

// The database takes it off every report.
pub async fn delete(id: i64) -> laravel::Result<()> {
    FeedbackLabel::query()
        .filter(FeedbackLabel::id.eq(id))
        .delete()
        .await?;

    Ok(())
}

pub async fn put_on(report_id: i64, id: i64) -> laravel::Result<()> {
    db::transaction(async |_| {
        let report = FeedbackItem::locked(report_id).await?;
        // It can't be deleted before it is on the report.
        let label = FeedbackLabel::query().shared_lock().find(id).await?;
        let label = label.ok_or(Gone)?;
        report.labels().attach_missing([label.id]).await?;

        Ok(())
    })
    .await
}

pub async fn take_off(report_id: i64, id: i64) -> laravel::Result<()> {
    db::transaction(async |_| {
        let report = FeedbackItem::locked(report_id).await?;
        report.labels().detach(id).await?;

        Ok(())
    })
    .await
}

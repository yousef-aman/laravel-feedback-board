use std::iter;

use laravel::db;
use laravel::model::{create, update};

use super::Gone;
use crate::models::{FeedbackChecklist, FeedbackItem, FeedbackTask};

#[derive(Default)]
pub struct TaskChange<'a> {
    pub text: Option<&'a str>,
    pub done: Option<bool>,
}

// Below the one task of the list, or above the other one, or last.
pub struct TaskPlace {
    pub checklist: i64,
    pub above: Option<i64>,
    pub below: Option<i64>,
}

pub async fn add(report_id: i64, title: &str) -> laravel::Result<()> {
    db::transaction(async |_| {
        FeedbackItem::locked(report_id).await?;
        create!(FeedbackChecklist {
            feedback_item_id: report_id,
            title
        })
        .await?;

        Ok(())
    })
    .await
}

pub async fn rename(report_id: i64, id: i64, title: &str) -> laravel::Result<()> {
    db::transaction(async |_| {
        FeedbackItem::locked(report_id).await?;
        let mut checklist = checklist(report_id, id).await?.ok_or(Gone)?;

        update!(checklist { title }).await
    })
    .await
}

pub async fn delete(report_id: i64, id: i64) -> laravel::Result<()> {
    db::transaction(async |_| {
        FeedbackItem::locked(report_id).await?;
        if let Some(checklist) = checklist(report_id, id).await? {
            checklist.delete().await?;
        }

        Ok(())
    })
    .await
}

pub async fn add_task(report_id: i64, checklist_id: i64, text: &str) -> laravel::Result<()> {
    db::transaction(async |_| {
        FeedbackItem::locked(report_id).await?;
        let checklist = checklist(report_id, checklist_id).await?.ok_or(Gone)?;
        let last = checklist.tasks().max(FeedbackTask::position).await?;
        create!(FeedbackTask {
            feedback_checklist_id: checklist.id,
            text,
            position: last.unwrap_or(0) + 1,
        })
        .await?;

        Ok(())
    })
    .await
}

pub async fn change_task(report_id: i64, id: i64, change: TaskChange<'_>) -> laravel::Result<()> {
    db::transaction(async |_| {
        FeedbackItem::locked(report_id).await?;
        let mut task = task(report_id, id).await?.ok_or(Gone)?;
        let text = change.text.unwrap_or(&task.text).to_owned();
        let done = change.done.unwrap_or(task.done);

        update!(task { text, done }).await
    })
    .await
}

pub async fn move_task(report_id: i64, id: i64, place: TaskPlace) -> laravel::Result<()> {
    db::transaction(async |_| {
        FeedbackItem::locked(report_id).await?;
        let task = task(report_id, id).await?.ok_or(Gone)?;
        let checklist = checklist(report_id, place.checklist).await?.ok_or(Gone)?;
        let mut tasks = checklist
            .tasks()
            .filter(FeedbackTask::id.ne(id))
            .order_by(FeedbackTask::position)
            .order_by(FeedbackTask::id)
            .get()
            .await?;

        let index_of = |id: Option<i64>| tasks.iter().position(|task| Some(task.id) == id);
        let index = index_of(place.above)
            .map(|above| above + 1)
            .or_else(|| index_of(place.below))
            .unwrap_or(tasks.len());
        tasks.insert(index, task);
        for (position, task) in iter::zip(1.., &mut tasks) {
            update!(task {
                feedback_checklist_id: checklist.id,
                position
            })
            .await?;
        }

        Ok(())
    })
    .await
}

pub async fn delete_task(report_id: i64, id: i64) -> laravel::Result<()> {
    db::transaction(async |_| {
        FeedbackItem::locked(report_id).await?;
        if let Some(task) = task(report_id, id).await? {
            task.delete().await?;
        }

        Ok(())
    })
    .await
}

async fn checklist(report_id: i64, id: i64) -> laravel::Result<Option<FeedbackChecklist>> {
    FeedbackChecklist::query()
        .filter(FeedbackChecklist::feedback_item_id.eq(report_id))
        .find(id)
        .await
}

async fn task(report_id: i64, id: i64) -> laravel::Result<Option<FeedbackTask>> {
    let checklists = db::table("feedback_checklists")
        .select(["id"])
        .filter(FeedbackChecklist::feedback_item_id.eq(report_id));

    FeedbackTask::query()
        .filter(FeedbackTask::feedback_checklist_id.is_in(checklists))
        .find(id)
        .await
}

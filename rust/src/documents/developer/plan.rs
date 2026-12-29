use std::collections::HashMap;

use laravel::db;
use serde_json::{Value, json};

use crate::current_user::CurrentUser;
use crate::models::{FeedbackChecklist, FeedbackItem, FeedbackLabel, FeedbackMember};
use crate::names::Names;
use crate::team;

pub async fn labels() -> laravel::Result<Vec<Value>> {
    let labels = FeedbackLabel::query()
        .order_by(FeedbackLabel::id)
        .get()
        .await?;

    Ok(labels
        .iter()
        .map(|label| json!({ "id": label.id, "name": label.name, "color": label.color }))
        .collect())
}

pub async fn team(developer: &CurrentUser) -> laravel::Result<Vec<Value>> {
    let team = team::team(developer).await?;

    Ok(team
        .iter()
        .map(|teammate| json!({ "key": teammate.key, "name": teammate.name }))
        .collect())
}

pub fn members(report: &FeedbackItem, names: &Names) -> Vec<Value> {
    report
        .members
        .iter()
        .map(|member| json!({ "key": member.key(), "name": names.get(member.as_someone()) }))
        .collect()
}

pub fn checklist(checklist: &FeedbackChecklist) -> Value {
    let tasks: Vec<_> = checklist
        .tasks
        .iter()
        .map(|task| json!({ "id": task.id, "text": task.text, "done": task.done }))
        .collect();

    json!({ "id": checklist.id, "title": checklist.title, "tasks": tasks })
}

pub async fn labels_of_every_report() -> laravel::Result<HashMap<i64, Vec<i64>>> {
    let rows: Vec<(i64, i64)> = db::table("feedback_item_label")
        .select(["feedback_item_id", "feedback_label_id"])
        .order_by("feedback_label_id")
        .get()
        .await?;

    Ok(by_report(rows))
}

pub async fn members_of_every_report() -> laravel::Result<HashMap<i64, Vec<FeedbackMember>>> {
    let members = FeedbackMember::query()
        .order_by(FeedbackMember::id)
        .get()
        .await?;

    Ok(by_report(
        members
            .into_iter()
            .map(|member| (member.feedback_item_id, member)),
    ))
}

fn by_report<T>(rows: impl IntoIterator<Item = (i64, T)>) -> HashMap<i64, Vec<T>> {
    let mut reports: HashMap<i64, Vec<T>> = HashMap::new();
    for (report_id, row) in rows {
        reports.entry(report_id).or_default().push(row);
    }

    reports
}

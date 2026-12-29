use laravel::Application;
use laravel::db::{self, values};
use laravel::model::create;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::BOARD;
use crate::support::{User, send_report};

// Two developers, and a report that a reporter has just sent.
pub struct Desk<'a> {
    pub app: &'a Application,
    pub lena: User,
    pub omar: User,
    pub dana: User,
    pub report: i64,
}

impl<'a> Desk<'a> {
    pub async fn new(app: &'a Application) -> laravel::Result<Self> {
        let lena = create!(User::factory() { name: "Lena" }).await?;
        let omar = create!(User::factory().developer() { name: "Omar" }).await?;
        let dana = create!(User::factory().developer() { name: "Dana" }).await?;
        let report = send_report(app, &lena).await["id"].as_i64().unwrap();

        Ok(Self {
            app,
            lena,
            omar,
            dana,
            report,
        })
    }

    pub fn address(&self, path: &str) -> String {
        format!("{BOARD}/reports/{}{path}", self.report)
    }

    pub async fn open(&self) -> Value {
        let answer = self
            .app
            .get(self.address(""))
            .acting_as(&self.omar)
            .await
            .assert_ok()
            .json();

        answer["data"].clone()
    }

    pub async fn change(&self, path: &str, body: Value) -> TestResponse {
        self.app
            .post(self.address(path))
            .acting_as(&self.omar)
            .json(body)
            .await
    }

    // The id of the checklist, and those of its tasks.
    pub async fn add_checklist(&self, title: &str, tasks: &[&str]) -> (i64, Vec<i64>) {
        let added = self.change("/checklists", json!({ "title": title })).await;
        let mut report = added.assert_status(201).json();
        let last = |report: &Value| {
            let lists = report["data"]["checklists"].as_array().unwrap();
            lists.last().unwrap().clone()
        };
        let id = last(&report)["id"].as_i64().unwrap();
        for text in tasks {
            let path = format!("/checklists/{id}/tasks");
            let added = self.change(&path, json!({ "text": text })).await;
            report = added.assert_status(201).json();
        }

        (id, ids_of_tasks(&last(&report)))
    }

    #[cfg(feature = "mcp")]
    pub async fn finish(&self) -> laravel::Result<()> {
        db::table("feedback_items")
            .filter(db::col("id").eq(self.report))
            .update(values! { status: "closed" })
            .await?;

        Ok(())
    }

    // As an agent leaves it with the key of Dana.
    pub async fn prepare(&self, body: &str) -> laravel::Result<i64> {
        let now = laravel::now();

        db::table("feedback_prepared_replies")
            .insert_get_id(
                values! {
                    feedback_item_id: self.report,
                    outcome: "resolved",
                    body: body,
                    state: "draft",
                    agent_key_name: "laptop",
                    prepared_by_type: "user",
                    prepared_by_id: self.dana.id.to_string(),
                    created_at: &now,
                    updated_at: &now,
                },
                "id",
            )
            .await
    }
}

pub fn ids_of_tasks(checklist: &Value) -> Vec<i64> {
    let tasks = checklist["tasks"].as_array().unwrap();

    tasks
        .iter()
        .map(|task| task["id"].as_i64().unwrap())
        .collect()
}

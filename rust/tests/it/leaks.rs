use laravel::Application;
use laravel::db::{self, col, values};
use laravel::http::client::Attachment;
use laravel::storage;
use laravel::testing::prelude::*;
use serde_json::Value;

use crate::support::pictures::PNG;
use crate::support::{REPORTS, User, comment_by, create, document, file_of, report, send_report};

const API: &str = "/feedback-board/api/v1";

// A part of every value that only the developers or another reporter may see.
const HIDDEN: &str = "HIDDEN";

const INTERNAL: [&str; 18] = [
    "priority",
    "assignee",
    "internal",
    "reporter_",
    "author",
    "actor",
    "context",
    "external",
    "prepared",
    "agent",
    "meta",
    "labels",
    "due_",
    "member",
    "team",
    "checklist",
    "task",
    "planning",
];

async fn person(name: &'static str, is_developer: bool) -> laravel::Result<User> {
    User::factory()
        .state(move |user, _| {
            user.name(name)
                .email(format!("{name}@app.test"))
                .is_developer(is_developer)
        })
        .create()
        .await
}

async fn sent_by(app: &Application, user: &User) -> i64 {
    send_report(app, user).await["id"].as_i64().unwrap()
}

// All that a report has beside what its reporter wrote and reads.
async fn work_on(report: i64, team: &User) -> laravel::Result<()> {
    let now = laravel::now();
    let team_id = team.id.to_string();

    db::table("feedback_items")
        .filter(col("id").eq(report))
        .update(values! {
            project: "HIDDEN project",
            priority: "urgent",
            assignee_type: "user",
            assignee_id: &team_id,
            meta: json!({
                "url": "https://app.test/orders",
                "user_agent": "HIDDEN browser",
                "locale": "HIDDEN",
                "context": {
                    "v": 1,
                    "page": {
                        "inertia": { "component": "HIDDEN", "file": "resources/js/HIDDEN.vue" },
                    },
                    "app": { "version": "HIDDEN" },
                },
            }),
            external_refs: json!({ "pr_url": "https://git.test/HIDDEN/pull/7" }),
            ai_state: json!({ "triage": { "summary": "HIDDEN summary" } }),
            due_on: "2031-12-24",
            updated_at: &now,
        })
        .await?;
    let note = comment_by(team, "developer", report, true).await?;
    comment_by(team, "ai", report, true).await?;
    file_of(report, Some(note), "HIDDEN.png").await?;
    db::table("feedback_activities")
        .insert(values! {
            feedback_item_id: report,
            actor_type: "user",
            actor_id: &team_id,
            action: "priority_changed",
            properties: json!({ "to": "HIDDEN" }),
            created_at: &now,
        })
        .await?;
    plan_for(report, team).await?;
    let key = db::table("feedback_agent_keys")
        .insert_get_id(
            values! {
                owner_type: "user",
                owner_id: &team_id,
                name: "HIDDEN laptop",
                level: "send",
                key_hash: format!("HIDDEN {report}"),
                created_at: &now,
                updated_at: &now,
            },
            "id",
        )
        .await?;
    db::table("feedback_prepared_replies")
        .insert(values! {
            feedback_item_id: report,
            outcome: "resolved",
            body: "HIDDEN reply",
            state: "approved",
            agent_key_id: key,
            agent_key_name: "HIDDEN laptop",
            prepared_by_type: "user",
            prepared_by_id: &team_id,
            approved_by_type: "user",
            approved_by_id: &team_id,
            approved_via: "board",
            approved_at: &now,
            image_disk: "local",
            image_path: "HIDDEN/fix.png",
            image_name: "HIDDEN-fix.png",
            image_mime: "image/png",
            image_size: 9,
            created_at: &now,
            updated_at: &now,
        })
        .await?;

    Ok(())
}

async fn plan_for(report: i64, team: &User) -> laravel::Result<()> {
    let now = laravel::now();
    let team_id = team.id.to_string();
    let label = db::table("feedback_labels")
        .insert_get_id(
            values! { name: "HIDDEN label", color: "red", created_at: &now, updated_at: &now },
            "id",
        )
        .await?;
    db::table("feedback_item_label")
        .insert(values! { feedback_item_id: report, feedback_label_id: label })
        .await?;
    db::table("feedback_item_members")
        .insert(values! { feedback_item_id: report, member_type: "user", member_id: &team_id })
        .await?;
    let checklist = db::table("feedback_checklists")
        .insert_get_id(
            values! {
                feedback_item_id: report,
                title: "HIDDEN checklist",
                created_at: &now,
                updated_at: &now,
            },
            "id",
        )
        .await?;
    db::table("feedback_tasks")
        .insert(values! {
            feedback_checklist_id: checklist,
            text: "HIDDEN task",
            position: 1,
            created_at: &now,
            updated_at: &now,
        })
        .await?;
    for (action, properties) in [
        ("due_changed", json!({ "from": null, "to": "2031-12-24" })),
        (
            "member_added",
            json!({ "assignee_type": "user", "assignee_id": team_id }),
        ),
    ] {
        db::table("feedback_activities")
            .insert(values! {
                feedback_item_id: report,
                actor_type: "user",
                actor_id: &team_id,
                action: action,
                properties: properties,
                created_at: &now,
            })
            .await?;
    }

    Ok(())
}

// The texts of a screen are for everyone, whatever they are called.
fn names<'a>(document: &'a Value, found: &mut Vec<&'a str>) {
    match document {
        Value::Object(parts) => {
            for (name, part) in parts.iter().filter(|(name, _)| *name != "strings") {
                found.push(name);
                names(part, found);
            }
        }
        Value::Array(items) => items.iter().for_each(|item| names(item, found)),
        _ => {}
    }
}

#[laravel::test(app = create)]
async fn a_reporter_reads_nothing_that_is_not_for_them(app: Application) -> laravel::Result<()> {
    let _disk = storage::fake("local")?;
    app.freeze_second();
    let lena = person("Lena", false).await?;
    let yara = person("HIDDEN reporter", false).await?;
    let team = person("HIDDEN team", true).await?;
    let other = sent_by(&app, &yara).await;
    db::table("feedback_items")
        .filter(col("id").eq(other))
        .update(values! { title: "HIDDEN title", description: "HIDDEN description" })
        .await?;
    let id = sent_by(&app, &lena).await;
    work_on(id, &team).await?;
    let public = comment_by(&team, "developer", id, false).await?;
    file_of(id, Some(public), "after.png").await?;
    db::table("feedback_comments")
        .filter(col("id").eq(public))
        .update(values! { body: "Try it again now." })
        .await?;
    let resolved_at = laravel::now().timestamp();
    db::table("feedback_items")
        .filter(col("id").eq(id))
        .update(values! { status: "resolved", resolved_at: resolved_at })
        .await?;
    let get = |path: &str| app.get(path).acting_as(&lena);
    let post =
        |path: String, body: Value| app.post(format!("{API}{path}")).acting_as(&lena).json(body);
    let edit = || {
        json!({
            "title": "Save fails",
            "description": "In **both** tabs.",
            "body": "Now **fixed**.",
            "format": "markdown",
            "edited_at": null,
        })
    };
    let mut answers = Vec::new();

    for page in ["/page", "/feedback-board/feedback"] {
        let page = get(page).await;
        page.assert_ok()
            .assert_dont_see(HIDDEN)
            .assert_dont_see("2031-12-24");
        answers.push((200, document(&page.text()).unwrap()));
    }
    let reply = post(format!("/reports/{id}/replies"), json!({ "body": "Hello" })).await;
    let mine = reply.json()["data"]["comment_id"].clone();
    for (status, answer) in [
        (200, get(&format!("{API}/config")).await),
        (200, get(REPORTS).await),
        (200, get(&format!("{REPORTS}/{id}")).await),
        (201, post("/reports".to_owned(), report()).await),
        (201, reply),
        (
            201,
            app.post(format!("{API}/comments/{mine}/attachments"))
                .acting_as(&lena)
                .attach("file", Attachment::from_data(PNG, "a.png"))
                .await,
        ),
        (
            201,
            app.post(format!("{REPORTS}/{id}/attachments"))
                .acting_as(&lena)
                .attach("file", Attachment::from_data(PNG, "a.png"))
                .await,
        ),
        (
            409,
            post(
                format!("/reports/{id}/answer"),
                json!({ "fixed": true, "asked_at": resolved_at - 1.hours() }),
            )
            .await,
        ),
        (
            200,
            post(
                format!("/reports/{id}/answer"),
                json!({ "fixed": false, "note": "No", "asked_at": resolved_at }),
            )
            .await,
        ),
        (200, post(format!("/reports/{id}/edit"), edit()).await),
        (409, post(format!("/reports/{id}/edit"), edit()).await),
        (200, post(format!("/comments/{mine}/edit"), edit()).await),
        (409, post(format!("/comments/{mine}/edit"), edit()).await),
    ] {
        answer.assert_status(status);
        answers.push((status, answer.json()));
    }

    let shown = answers.iter().filter(|(_, answer)| {
        let text = answer.to_string();
        text.contains("Try it again now.") && text.contains("after.png")
    });
    assert_eq!(shown.count(), 4);
    for (status, answer) in &answers {
        let text = answer.to_string();
        assert!(!text.contains(HIDDEN), "{status}: {text}");
        for hidden in ["urgent", "2031-12-24"] {
            assert!(!text.contains(hidden), "{status}: {text}");
        }
        let mut found = Vec::new();
        names(answer, &mut found);
        found.retain(|name| INTERNAL.iter().any(|part| name.contains(part)));
        assert!(found.is_empty(), "{found:?} in {text}");
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn what_the_team_does_among_itself_changes_nothing(app: Application) -> laravel::Result<()> {
    app.freeze_second();
    let lena = person("Lena", false).await?;
    let team = person("HIDDEN team", true).await?;
    let first = sent_by(&app, &lena).await;
    let second = sent_by(&app, &lena).await;
    db::table("feedback_items")
        .update(values! { meta: json!({ "url": "https://app.test/orders" }) })
        .await?;
    let read = async || {
        let mut answers = Vec::new();
        for path in [
            REPORTS.to_owned(),
            format!("{REPORTS}/{first}"),
            format!("{REPORTS}/{second}"),
            REPORTS.to_owned(),
        ] {
            answers.push(app.get(path).acting_as(&lena).await.json());
        }
        answers
    };
    let before = read().await;

    app.travel(1.hours());
    work_on(first, &team).await?;

    assert_eq!(read().await, before);
    Ok(())
}

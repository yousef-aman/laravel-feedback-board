use laravel::testing::TestRequest;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::BOARD;
use super::desk::Desk;
use crate::support::{User, with_agents};

fn create_with_agents() -> Application {
    with_agents("drafts").create()
}

const MOVE: &str = "/moves";

fn every_address() -> [(&'static str, Option<Value>, u16); 25] {
    let seen = || json!({ "fingerprint": "seen" });
    let label = || json!({ "name": "Phones", "color": "red" });

    [
        ("", None, 200),
        (
            MOVE,
            Some(json!({ "status": "in_progress", "shown": "new" })),
            200,
        ),
        ("/reports/{id}", None, 200),
        (
            "/reports/{id}/status",
            Some(json!({ "status": "in_progress", "shown": "new" })),
            200,
        ),
        (
            "/reports/{id}/priority",
            Some(json!({ "priority": "high" })),
            200,
        ),
        (
            "/reports/{id}/assignee",
            Some(json!({ "assignee": "me" })),
            200,
        ),
        (
            "/reports/{id}/comments",
            Some(json!({ "body": "Looking into it.", "internal": "0" })),
            201,
        ),
        ("/reports/{id}/prepared/send", Some(seen()), 409),
        ("/reports/{id}/prepared/approve", Some(seen()), 409),
        (
            "/reports/{id}/prepared/edit",
            Some(json!({ "fingerprint": "seen", "body": "Fixed." })),
            409,
        ),
        ("/reports/{id}/prepared/discard", Some(seen()), 409),
        ("/team", None, 200),
        ("/labels", Some(label()), 201),
        ("/labels/999999", Some(label()), 409),
        ("/labels/999999/delete", Some(json!({})), 200),
        (
            "/reports/{id}/due",
            Some(json!({ "due_on": "2026-11-05" })),
            200,
        ),
        (
            "/reports/{id}/labels",
            Some(json!({ "label": 999_999, "on": "1" })),
            409,
        ),
        (
            "/reports/{id}/members",
            Some(json!({ "member": "nobody", "on": "1" })),
            409,
        ),
        (
            "/reports/{id}/checklists",
            Some(json!({ "title": "Now" })),
            201,
        ),
        (
            "/reports/{id}/checklists/999999",
            Some(json!({ "title": "Now" })),
            409,
        ),
        (
            "/reports/{id}/checklists/999999/delete",
            Some(json!({})),
            200,
        ),
        (
            "/reports/{id}/checklists/999999/tasks",
            Some(json!({ "text": "Ask" })),
            409,
        ),
        (
            "/reports/{id}/tasks/999999",
            Some(json!({ "done": "1" })),
            409,
        ),
        (
            "/reports/{id}/tasks/999999/move",
            Some(json!({ "checklist": 999_999 })),
            409,
        ),
        ("/reports/{id}/tasks/999999/delete", Some(json!({})), 200),
    ]
}

fn ask(app: &Application, path: &str, body: Option<Value>, report: &str) -> TestRequest {
    let address = format!("{BOARD}{}", path.replace("{id}", report));

    match body {
        Some(mut body) => {
            if path == MOVE {
                body["report"] = json!(report);
            }
            // A form, because the answer is JSON for whoever asks.
            app.post(address).form(body)
        }
        None => app.get(address),
    }
}

async fn assert_untouched(desk: &Desk<'_>) {
    let app = desk.app;
    app.assert_database_has(
        "feedback_items",
        json!({
            "id": desk.report,
            "status": "new",
            "priority": null,
            "assignee_id": null,
            "due_on": null,
        }),
    )
    .await;
    // That it was sent.
    app.assert_database_count("feedback_activities", 1).await;
    for table in [
        "feedback_comments",
        "feedback_reads",
        "feedback_labels",
        "feedback_item_members",
        "feedback_checklists",
    ] {
        app.assert_database_empty(table).await;
    }
}

#[laravel::test(app = create_with_agents)]
async fn only_developers_get_any_of_it(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let id = desk.report.to_string();

    for (path, body, _) in every_address() {
        let guest = ask(&app, path, body.clone(), &id).await;
        guest.assert_unauthorized();
        assert_eq!(guest.json(), json!({ "message": "Unauthenticated." }));

        // Their own report, and still not the side of the developers.
        let reporter = ask(&app, path, body, &id).acting_as(&desk.lena).await;
        reporter
            .assert_forbidden()
            .assert_header("cache-control", "no-store, private");
        assert!(reporter.json()["message"].is_string(), "{path}");
        assert!(reporter.json().get("data").is_none(), "{path}");
    }

    assert_untouched(&desk).await;
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn a_developer_gets_all_of_it(app: Application) -> laravel::Result<()> {
    for (path, body, status) in every_address() {
        let desk = Desk::new(&app).await?;
        let answer = ask(&app, path, body, &desk.report.to_string())
            .acting_as(&desk.omar)
            .await;

        answer
            .assert_status(status)
            .assert_header("cache-control", "no-store, private");
        assert!(!answer.json()["data"].is_null(), "{path}");
    }
    Ok(())
}

#[laravel::test(app = create_with_agents)]
async fn a_report_that_is_not_there_is_not_found(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;

    for id in ["999999", "latest"] {
        for (path, body, _) in every_address() {
            // A move names its report in the body, where a word is no number.
            let names_a_report = path.contains("{id}") || (path == MOVE && id != "latest");
            if !names_a_report {
                continue;
            }

            let answer = ask(&app, path, body, id).acting_as(&omar).await;

            answer.assert_not_found();
            assert!(answer.json()["message"].is_string(), "{path}");
        }
    }

    app.assert_database_empty("feedback_reads").await;
    Ok(())
}

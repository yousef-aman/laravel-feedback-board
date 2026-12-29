use feedback_board::{FeedbackBoard, delete_report};
use laravel::db::{self, col};
use laravel::model::create;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::Value;
use sha2::{Digest, Sha256};

use super::BOARD;
use super::desk::Desk;
use crate::support::{Statements, User, assert_locks_a_report, configure, create, host};

fn with_a_team() -> Application {
    host(FeedbackBoard::<User>::new().notify_developers(|| {
        User::query()
            .filter(User::name.is_in(["Lena", "Omar", "Dana"]))
            .get()
    }))
    .create()
}

fn with_addresses() -> Application {
    configure()
        .with_envs([(
            "FEEDBACK_BOARD_DEVELOPER_EMAIL",
            "dana@app.test, team@app.test",
        )])
        .create()
}

fn key(user: &User) -> String {
    hex::encode(Sha256::digest(format!("user:{}", user.id)))
}

async fn label(desk: &Desk<'_>, path: &str, body: Value) -> TestResponse {
    desk.app
        .post(format!("{BOARD}/labels{path}"))
        .acting_as(&desk.omar)
        .json(body)
        .await
}

async fn add_label(desk: &Desk<'_>, name: &str) -> i64 {
    let added = label(desk, "", json!({ "name": name, "color": "red" })).await;

    added.assert_status(201).json()["data"]["id"]
        .as_i64()
        .unwrap()
}

async fn team(desk: &Desk<'_>) -> Vec<Value> {
    let answer = desk.app.get(format!("{BOARD}/team")).acting_as(&desk.omar);
    let answer = answer.await.assert_ok().json();

    answer["data"].as_array().unwrap().clone()
}

// What the activity tells after the report was sent, oldest first.
async fn activity() -> laravel::Result<Vec<String>> {
    let actions: Vec<String> = db::table("feedback_activities")
        .order_by("id")
        .pluck("action")
        .await?;
    assert_eq!(actions[0], "created");

    Ok(actions[1..].to_vec())
}

#[laravel::test(app = create)]
async fn a_due_date_is_set_changed_and_removed(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    let days = [json!("2026-11-05"), json!("2027-01-31"), json!(null)];
    for due_on in &days {
        // The second time it is no change.
        for _ in 0..2 {
            let answer = desk.change("/due", json!({ "due_on": due_on })).await;

            answer.assert_ok().assert_json_path("data.due_on", due_on);
            let line = &answer.json()["data"]["feed"][0];
            assert_eq!(line["action"], "due_changed");
            assert_eq!(line["actor"], "Omar");
            assert_eq!(&line["to"], due_on);
        }
    }
    assert_eq!(activity().await?, ["due_changed"; 3]);
    let changes: Vec<Value> = db::table("feedback_activities")
        .filter(col("action").eq("due_changed"))
        .order_by("id")
        .pluck("properties")
        .await?;
    assert_eq!(
        changes,
        [
            json!({ "from": null, "to": days[0] }),
            json!({ "from": days[0], "to": days[1] }),
            json!({ "from": days[1], "to": null }),
        ]
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn a_due_date_is_a_day_and_never_left_out(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.change("/due", json!({ "due_on": "2026-11-05" }))
        .await
        .assert_ok();

    for body in [
        json!({}),
        json!({ "due_on": "tomorrow" }),
        json!({ "due_on": "2026-02-30" }),
        json!({ "due_on": "2026-11-05T10:00:00Z" }),
        json!({ "due_on": "0026-11-05" }),
        json!({ "due_on": "0000-00-00" }),
        json!({ "due_on": ["2026-11-05"] }),
        json!({ "due_on": 20_261_105 }),
    ] {
        desk.change("/due", body).await.assert_invalid(&["due_on"]);
    }

    assert_eq!(desk.open().await["due_on"], "2026-11-05");
    Ok(())
}

#[laravel::test(app = create)]
async fn a_label_belongs_to_every_report(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let id = add_label(&desk, "Phones").await;
    let on = json!({ "label": id, "on": true });
    for _ in 0..2 {
        desk.change("/labels", on.clone())
            .await
            .assert_ok()
            .assert_json_path("data.labels", [id]);
    }

    let changed = json!({ "name": "Tablets", "color": "blue" });
    let labels = json!([{ "id": id, "name": "Tablets", "color": "blue" }]);
    label(&desk, &format!("/{id}"), changed)
        .await
        .assert_ok()
        .assert_exact_json(json!({ "data": labels }));
    let board = app.get(BOARD).acting_as(&desk.omar).await.json();
    assert_eq!(board["data"]["labels"], labels);
    assert_eq!(board["data"]["reports"][0]["labels"], json!([id]));

    for _ in 0..2 {
        label(&desk, &format!("/{id}/delete"), json!({}))
            .await
            .assert_ok()
            .assert_exact_json(json!({ "data": [] }));
    }
    assert_eq!(desk.open().await["labels"], json!([]));
    assert!(activity().await?.is_empty());
    Ok(())
}

#[laravel::test(app = create)]
async fn a_label_comes_off_one_report_only(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let mut other = Desk::new(&app).await?;
    let id = add_label(&desk, "Phones").await;
    let second = add_label(&desk, "Tablets").await;
    for (desk, id) in [(&desk, second), (&desk, id), (&other, id)] {
        desk.change("/labels", json!({ "label": id, "on": true }))
            .await
            .assert_ok();
    }
    assert_eq!(desk.open().await["labels"], json!([id, second]));

    for _ in 0..2 {
        desk.change("/labels", json!({ "label": id, "on": false }))
            .await
            .assert_ok()
            .assert_json_path("data.labels", [second]);
    }

    other.omar = desk.omar;
    assert_eq!(other.open().await["labels"], json!([id]));
    Ok(())
}

#[laravel::test(app = create)]
async fn a_label_needs_a_name_and_one_of_the_colours(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let id = add_label(&desk, "Phones").await;

    for path in [String::new(), format!("/{id}")] {
        for (body, field) in [
            (json!({ "color": "red" }), "name"),
            (json!({ "name": " ", "color": "red" }), "name"),
            (json!({ "name": "a".repeat(51), "color": "red" }), "name"),
            (json!({ "name": "a\0b", "color": "red" }), "name"),
            (json!({ "name": "Tablets", "color": "#ff0000" }), "color"),
            (json!({ "name": "Tablets" }), "color"),
        ] {
            label(&desk, &path, body).await.assert_invalid(&[field]);
        }
    }
    for body in [json!({ "on": true }), json!({ "label": "x", "on": true })] {
        desk.change("/labels", body)
            .await
            .assert_invalid(&["label"]);
    }
    desk.change("/labels", json!({ "label": id }))
        .await
        .assert_invalid(&["on"]);

    app.assert_database_count("feedback_labels", 1).await;
    app.assert_database_has("feedback_labels", json!({ "name": "Phones" }))
        .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_label_that_is_gone_is_answered_with_what_is_there(
    app: Application,
) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let id = add_label(&desk, "Phones").await;
    let gone = id + 1;

    let refused = desk
        .change("/labels", json!({ "label": gone, "on": true }))
        .await;
    refused
        .assert_status(409)
        .assert_json_path("code", "gone")
        .assert_json_path("data.id", desk.report)
        .assert_json_path("data.labels", json!([]));
    let changed = json!({ "name": "Tablets", "color": "blue" });
    label(&desk, &format!("/{gone}"), changed)
        .await
        .assert_status(409)
        .assert_json_path("code", "gone")
        .assert_json_path("data.0.name", "Phones");

    desk.change("/labels", json!({ "label": gone, "on": false }))
        .await
        .assert_ok();
    for none in [&gone.to_string(), "99999999999999999999"] {
        label(&desk, &format!("/{none}/delete"), json!({}))
            .await
            .assert_ok()
            .assert_json_path("data.0.name", "Phones");
    }
    label(&desk, "/latest/delete", json!({}))
        .await
        .assert_not_found();
    Ok(())
}

#[laravel::test(app = with_a_team)]
async fn the_team_is_who_hears_of_reports_or_opened_the_board(
    app: Application,
) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let sara = create!(User::factory().developer() { name: "sara" }).await?;
    let left = create!(User::factory().developer() { name: "Left" }).await?;
    create!(User::factory().developer() { name: "Unseen" }).await?;
    for visitor in [&sara, &left] {
        app.get(BOARD).acting_as(visitor).await.assert_ok();
    }
    left.delete().await?;

    // Lena hears of reports too, but she is no developer.
    assert_eq!(
        json!(team(&desk).await),
        json!([
            { "key": key(&desk.dana), "name": "Dana" },
            { "key": key(&desk.omar), "name": "Omar" },
            { "key": key(&sara), "name": "sara" },
        ])
    );
    Ok(())
}

#[laravel::test(app = with_addresses)]
async fn an_address_alone_names_nobody(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    let team = team(&desk).await;

    assert_eq!(team, [json!({ "key": key(&desk.omar), "name": "Omar" })]);
    Ok(())
}

#[laravel::test(app = with_a_team)]
async fn a_member_is_put_on_and_taken_off_once(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let dana = key(&desk.dana);

    for (on, action, members) in [
        (
            true,
            "member_added",
            json!([{ "key": dana, "name": "Dana" }]),
        ),
        (false, "member_removed", json!([])),
    ] {
        for _ in 0..2 {
            let answer = desk
                .change("/members", json!({ "member": dana, "on": on }))
                .await;

            answer
                .assert_ok()
                .assert_json_path("data.members", &members);
            let line = &answer.json()["data"]["feed"][0];
            assert_eq!(line["action"], action);
            assert_eq!(line["actor"], "Omar");
            assert_eq!(line["assignee"], "Dana");
        }
    }
    assert_eq!(activity().await?, ["member_added", "member_removed"]);
    app.assert_database_has("feedback_items", json!({ "assignee_id": null }))
        .await;
    Ok(())
}

#[laravel::test(app = with_a_team)]
async fn a_member_without_an_account_can_be_taken_off(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let member = key(&desk.dana);
    desk.change("/members", json!({ "member": member, "on": true }))
        .await
        .assert_ok();
    let name = format!("#{}", desk.dana.id);
    db::table("users")
        .filter(col("id").eq(desk.dana.id))
        .delete()
        .await?;

    let members = desk.open().await["members"].clone();
    assert_eq!(members, json!([{ "key": member, "name": name }]));
    desk.change("/members", json!({ "member": member, "on": false }))
        .await
        .assert_ok()
        .assert_json_path("data.members", json!([]));
    Ok(())
}

#[laravel::test(app = with_a_team)]
async fn nobody_from_outside_the_team_becomes_a_member(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let unseen = User::factory().developer().create().await?;

    for member in [
        key(&desk.lena),
        key(&unseen),
        format!("user:{}", desk.dana.id),
        desk.dana.id.to_string(),
    ] {
        desk.change("/members", json!({ "member": member, "on": true }))
            .await
            .assert_status(409)
            .assert_json_path("code", "gone")
            .assert_json_path("data.members", json!([]));
    }
    for (body, field) in [
        (json!({ "on": true }), "member"),
        (json!({ "member": key(&desk.dana) }), "on"),
    ] {
        desk.change("/members", body).await.assert_invalid(&[field]);
    }

    app.assert_database_empty("feedback_item_members").await;
    assert!(activity().await?.is_empty());
    Ok(())
}

#[laravel::test(app = with_a_team)]
async fn changes_of_a_plan_wait_for_each_other(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let label = add_label(&desk, "Phones").await;
    let dana = key(&desk.dana);
    let (list, tasks) = desk.add_checklist("Now", &["Ask"]).await;
    let (list_path, task_path) = (
        format!("/checklists/{list}"),
        format!("/tasks/{}", tasks[0]),
    );
    let statements = Statements::listen();

    for (path, body) in [
        ("/due", json!({ "due_on": "2026-11-05" })),
        ("/labels", json!({ "label": label, "on": true })),
        ("/labels", json!({ "label": label, "on": false })),
        ("/members", json!({ "member": dana, "on": true })),
        ("/members", json!({ "member": dana, "on": false })),
        ("/checklists", json!({ "title": "Later" })),
        (&list_path, json!({ "title": "First" })),
        (&format!("{list_path}/tasks"), json!({ "text": "Fix" })),
        (&task_path, json!({ "done": true })),
        (&format!("{task_path}/move"), json!({ "checklist": list })),
        (&format!("{task_path}/delete"), json!({})),
        (&format!("{list_path}/delete"), json!({})),
    ] {
        desk.change(path, body).await.assert_successful();

        assert_locks_a_report(&statements.of_the_transaction()[0]);
    }
    Ok(())
}

#[laravel::test(app = with_a_team)]
async fn a_plan_goes_with_its_report(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let label = add_label(&desk, "Phones").await;
    let dana = key(&desk.dana);
    for (path, body) in [
        ("/labels", json!({ "label": label, "on": true })),
        ("/members", json!({ "member": dana, "on": true })),
    ] {
        desk.change(path, body).await.assert_ok();
    }
    desk.add_checklist("Now", &["Ask"]).await;

    delete_report(desk.report).await?;

    for table in [
        "feedback_item_label",
        "feedback_item_members",
        "feedback_checklists",
        "feedback_tasks",
    ] {
        app.assert_database_empty(table).await;
    }
    app.assert_database_count("feedback_labels", 1).await;
    Ok(())
}

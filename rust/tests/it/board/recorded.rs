use laravel::http::client::Attachment;
use laravel::testing::prelude::*;
use serde_json::Value;
use sha2::{Digest, Sha256};

use super::BOARD;
use crate::support::{Scenario, assert_recorded, create_recorded, pictures};

async fn assert_change(
    app: &Application,
    recording: &str,
    status: u16,
    path: &str,
    body: Value,
) -> laravel::Result<()> {
    let scenario = Scenario::insert(app).await?;

    let answer = app
        .post(format!("{BOARD}/{path}"))
        .acting_as(scenario.person("omar"))
        .json(body)
        .await;

    answer.assert_status(status);
    assert_recorded(recording, &answer.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn the_board(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    let answer = app.get(BOARD).acting_as(scenario.person("omar")).await;

    answer.assert_ok();
    assert_recorded("board", &answer.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn a_moved_card(app: Application) -> laravel::Result<()> {
    let body = json!({ "report": 10, "status": "in_review", "shown": "new" });

    assert_change(&app, "board-moved", 200, "moves", body).await
}

#[laravel::test(app = create_recorded)]
async fn a_move_of_a_card_that_was_reopened(app: Application) -> laravel::Result<()> {
    let body = json!({ "report": 4, "status": "closed", "shown": "resolved" });

    assert_change(&app, "board-refused-move", 409, "moves", body).await
}

#[laravel::test(app = create_recorded)]
async fn the_reports(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    for (id, name) in [
        (3, "confirmed"),
        (4, "reopened"),
        (5, "conversation"),
        (7, "suggestion"),
        (8, "asking"),
        (9, "anonymous"),
        (10, "waiting"),
    ] {
        let answer = app
            .get(format!("{BOARD}/reports/{id}"))
            .acting_as(scenario.person("omar"))
            .await;

        answer.assert_ok();
        assert_recorded(&format!("board-report-{name}"), &answer.json());
    }
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn a_changed_status(app: Application) -> laravel::Result<()> {
    let body = json!({ "status": "in_progress", "shown": "new" });

    assert_change(&app, "board-report-status", 200, "reports/10/status", body).await
}

#[laravel::test(app = create_recorded)]
async fn a_status_of_a_report_that_was_reopened(app: Application) -> laravel::Result<()> {
    let body = json!({ "status": "closed", "shown": "resolved" });

    assert_change(
        &app,
        "board-report-refused-status",
        409,
        "reports/4/status",
        body,
    )
    .await
}

#[laravel::test(app = create_recorded)]
async fn a_changed_priority(app: Application) -> laravel::Result<()> {
    let body = json!({ "priority": "high" });

    assert_change(
        &app,
        "board-report-priority",
        200,
        "reports/10/priority",
        body,
    )
    .await
}

#[laravel::test(app = create_recorded)]
async fn a_changed_assignee(app: Application) -> laravel::Result<()> {
    let body = json!({ "assignee": "me" });

    assert_change(
        &app,
        "board-report-assignee",
        200,
        "reports/10/assignee",
        body,
    )
    .await
}

#[laravel::test(app = create_recorded)]
async fn a_comment_with_an_image(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    let answer = app
        .post(format!("{BOARD}/reports/10/comments"))
        .acting_as(scenario.person("omar"))
        .attach(
            "file",
            Attachment::from_data(pictures::PNG, "addresses.png"),
        )
        .form(json!({ "body": "Open your profile, then Addresses.", "internal": "0" }))
        .await;

    answer.assert_status(201);
    assert_recorded("board-report-comment", &answer.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn the_team(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;

    let answer = app
        .get(format!("{BOARD}/team"))
        .acting_as(scenario.person("omar"))
        .await;

    answer.assert_ok();
    assert_recorded("board-team", &answer.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn a_member_who_is_taken_off(app: Application) -> laravel::Result<()> {
    let omar = hex::encode(Sha256::digest("user:1"));
    let body = json!({ "member": omar, "on": false });

    assert_change(&app, "board-report-member", 200, "reports/5/members", body).await
}

#[laravel::test(app = create_recorded)]
async fn a_due_date(app: Application) -> laravel::Result<()> {
    let body = json!({ "due_on": "2026-06-30" });

    assert_change(&app, "board-report-due", 200, "reports/10/due", body).await
}

#[laravel::test(app = create_recorded)]
async fn a_label_on_a_report(app: Application) -> laravel::Result<()> {
    let body = json!({ "label": 3, "on": true });

    assert_change(&app, "board-report-label", 200, "reports/10/labels", body).await
}

#[laravel::test(app = create_recorded)]
async fn a_label_that_is_gone(app: Application) -> laravel::Result<()> {
    let body = json!({ "label": 99, "on": true });

    assert_change(
        &app,
        "board-report-refused-label",
        409,
        "reports/10/labels",
        body,
    )
    .await
}

#[laravel::test(app = create_recorded)]
async fn a_new_checklist(app: Application) -> laravel::Result<()> {
    let body = json!({ "title": "Answer" });

    assert_change(
        &app,
        "board-report-checklist",
        201,
        "reports/10/checklists",
        body,
    )
    .await
}

#[laravel::test(app = create_recorded)]
async fn a_new_task(app: Application) -> laravel::Result<()> {
    let body = json!({ "text": "Tell Lena" });

    assert_change(
        &app,
        "board-report-task",
        201,
        "reports/5/checklists/2/tasks",
        body,
    )
    .await
}

#[laravel::test(app = create_recorded)]
async fn a_finished_task(app: Application) -> laravel::Result<()> {
    let body = json!({ "done": true });

    assert_change(
        &app,
        "board-report-task-done",
        200,
        "reports/5/tasks/3",
        body,
    )
    .await
}

#[laravel::test(app = create_recorded)]
async fn a_task_in_another_list(app: Application) -> laravel::Result<()> {
    let body = json!({ "checklist": 2, "above": null, "below": 4 });

    assert_change(
        &app,
        "board-report-task-moved",
        200,
        "reports/5/tasks/3/move",
        body,
    )
    .await
}

#[laravel::test(app = create_recorded)]
async fn a_new_label(app: Application) -> laravel::Result<()> {
    let body = json!({ "name": "Speed", "color": "green" });

    assert_change(&app, "board-label-created", 201, "labels", body).await
}

#[laravel::test(app = create_recorded)]
async fn a_changed_label(app: Application) -> laravel::Result<()> {
    let body = json!({ "name": "Checkout", "color": "orange" });

    assert_change(&app, "board-label-changed", 200, "labels/1", body).await
}

#[laravel::test(app = create_recorded)]
async fn a_change_of_a_label_that_is_gone(app: Application) -> laravel::Result<()> {
    let body = json!({ "name": "Checkout", "color": "orange" });

    assert_change(&app, "board-label-refused", 409, "labels/99", body).await
}

#[laravel::test(app = create_recorded)]
async fn a_decision_about_a_reply_that_was_changed(app: Application) -> laravel::Result<()> {
    let body = json!({ "fingerprint": "an older one" });

    assert_change(
        &app,
        "board-report-refused-reply",
        409,
        "reports/7/prepared/send",
        body,
    )
    .await
}

async fn assert_decision(app: &Application, action: &str, recording: &str) -> laravel::Result<()> {
    let scenario = Scenario::insert(app).await?;
    let omar = scenario.person("omar");
    let report = app
        .get(format!("{BOARD}/reports/7"))
        .acting_as(omar)
        .await
        .json();
    let mut body = json!({ "fingerprint": report["data"]["prepared"]["fingerprint"] });
    if action == "edit" {
        body["body"] = json!("شكرًا على الاقتراح. سنعود إليه لاحقًا.");
    }

    let answer = app
        .post(format!("{BOARD}/reports/7/prepared/{action}"))
        .acting_as(omar)
        .json(body)
        .await;

    answer.assert_ok();
    assert_recorded(recording, &answer.json());
    Ok(())
}

#[laravel::test(app = create_recorded)]
async fn a_sent_reply(app: Application) -> laravel::Result<()> {
    assert_decision(&app, "send", "board-report-sent").await
}

#[laravel::test(app = create_recorded)]
async fn an_approved_reply(app: Application) -> laravel::Result<()> {
    assert_decision(&app, "approve", "board-report-approved").await
}

#[laravel::test(app = create_recorded)]
async fn an_edited_reply(app: Application) -> laravel::Result<()> {
    assert_decision(&app, "edit", "board-report-edited").await
}

#[laravel::test(app = create_recorded)]
async fn a_discarded_reply(app: Application) -> laravel::Result<()> {
    assert_decision(&app, "discard", "board-report-discarded").await
}

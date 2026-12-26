use feedback_board::FeedbackStatusChanged;
use laravel::event;
use laravel::testing::prelude::*;

use super::desk::Desk;
use crate::support::{REPORTS, create};

#[laravel::test(app = create)]
async fn a_change_is_answered_with_the_report_as_it_is_then(
    app: Application,
) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let events = event::fake();

    let answer = desk
        .change(
            "/status",
            json!({ "status": "in_progress", "shown": "new" }),
        )
        .await;

    answer.assert_ok();
    let report = &answer.json()["data"];
    assert_eq!(report["id"], desk.report);
    assert_eq!(report["status"], "in_progress");
    let change = &report["feed"][0];
    assert_eq!(change["action"], "status_changed");
    assert_eq!(change["actor"], "Omar");
    assert_eq!(change["from"], "new");
    assert_eq!(change["to"], "in_progress");
    events.assert_dispatched_times::<FeedbackStatusChanged>(1);
    app.assert_database_has(
        "feedback_reads",
        json!({ "feedback_item_id": desk.report, "reader_id": desk.omar.id.to_string() }),
    )
    .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_status_from_before_the_reporter_reopened_it_is_refused(
    app: Application,
) -> laravel::Result<()> {
    // The note comes before the change of status in the feed only when both have the same second.
    app.freeze_second();
    let desk = Desk::new(&app).await?;
    desk.change("/status", json!({ "status": "resolved", "shown": "new" }))
        .await
        .assert_ok();
    let report = format!("{REPORTS}/{}", desk.report);
    let asked = app.get(&report).acting_as(&desk.lena).await.json();
    app.post(format!("{report}/answer"))
        .acting_as(&desk.lena)
        .json(json!({
            "fixed": false,
            "asked_at": asked["data"]["asked_at"],
            "note": "Still broken.",
        }))
        .await
        .assert_ok();

    let refused = desk
        .change(
            "/status",
            json!({ "status": "closed", "shown": "resolved" }),
        )
        .await;

    refused.assert_status(409);
    let answer = refused.json();
    assert_eq!(answer["code"], "reopened");
    assert_eq!(
        answer["message"],
        format!(
            "The reporter reopened report #{} because the problem is not fixed yet. \
             Your change was not saved.",
            desk.report
        )
    );
    assert_eq!(answer["data"]["status"], "in_review");
    assert_eq!(answer["data"]["feed"][0]["body"], "Still broken.");
    Ok(())
}

#[laravel::test(app = create)]
async fn the_moves_of_two_developers_are_both_kept(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    app.post(desk.address("/status"))
        .acting_as(&desk.dana)
        .json(json!({ "status": "in_review", "shown": "new" }))
        .await
        .assert_ok();

    // Omar's screen still showed the column "New".
    let answer = desk
        .change(
            "/status",
            json!({ "status": "in_progress", "shown": "new" }),
        )
        .await;

    answer.assert_ok();
    let feed = &answer.json()["data"]["feed"];
    let moves = [&feed[0], &feed[1]].map(|entry| (&entry["actor"], &entry["from"], &entry["to"]));
    assert_eq!(
        moves,
        [
            (&json!("Omar"), &json!("in_review"), &json!("in_progress")),
            (&json!("Dana"), &json!("new"), &json!("in_review")),
        ]
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn a_priority_is_set_and_cleared(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    for priority in [json!("high"), json!(null)] {
        let answer = desk
            .change("/priority", json!({ "priority": priority }))
            .await;

        answer.assert_ok();
        let report = &answer.json()["data"];
        assert_eq!(report["priority"], priority);
        assert_eq!(report["feed"][0]["action"], "priority_changed");
        assert_eq!(report["feed"][0]["to"], priority);
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn developers_take_a_report_and_let_it_go(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    for (developer, assignee, name, action) in [
        (&desk.dana, json!("me"), json!("Dana"), "assigned"),
        (&desk.omar, json!("me"), json!("Omar"), "assigned"),
        (&desk.dana, json!(null), json!(null), "unassigned"),
    ] {
        let answer = app
            .post(desk.address("/assignee"))
            .acting_as(developer)
            .json(json!({ "assignee": assignee }))
            .await;

        answer.assert_ok();
        let report = &answer.json()["data"];
        assert_eq!(report["assignee"], name);
        assert_eq!(report["feed"][0]["action"], action);
        assert_eq!(report["feed"][0]["assignee"], name);
        assert_eq!(report["feed"][0]["actor"], json!(developer.name));
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn a_change_without_its_field_changes_nothing(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    for (path, body, fields) in [
        ("/status", json!({}), &["status", "shown"][..]),
        (
            "/status",
            json!({ "status": "done", "shown": "open" }),
            &["status", "shown"],
        ),
        ("/priority", json!({}), &["priority"]),
        ("/priority", json!({ "priority": "huge" }), &["priority"]),
        ("/assignee", json!({}), &["assignee"]),
        (
            "/assignee",
            json!({ "assignee": desk.dana.id }),
            &["assignee"],
        ),
        ("/assignee", json!({ "assignee": "dana" }), &["assignee"]),
    ] {
        desk.change(path, body).await.assert_invalid(fields);
    }

    app.assert_database_count("feedback_activities", 1).await;
    app.assert_database_empty("feedback_reads").await;
    Ok(())
}

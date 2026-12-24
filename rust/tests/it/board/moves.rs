use std::time::Duration;

use feedback_board::FeedbackStatusChanged;
use laravel::cache;
use laravel::event;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::BOARD;
use super::desk::Desk;
use crate::support::{REPORTS, create, with_agents};

fn create_with_agents() -> Application {
    with_agents("drafts").create()
}

async fn place(desk: &Desk<'_>, body: Value) -> TestResponse {
    desk.app
        .post(format!("{BOARD}/moves"))
        .acting_as(&desk.omar)
        .json(body)
        .await
}

#[laravel::test(app = create)]
async fn a_move_is_answered_with_the_board_as_it_is_then(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let events = event::fake();

    let answer = place(
        &desk,
        json!({ "report": desk.report, "status": "resolved", "shown": "new" }),
    )
    .await;

    answer.assert_ok();
    let board = &answer.json()["data"];
    assert_eq!(board["reports"][0]["id"], desk.report);
    assert_eq!(board["reports"][0]["status"], "resolved");
    assert_eq!(board["numbers"]["resolved"], 1);
    app.assert_database_has(
        "feedback_activities",
        json!({
            "action": "status_changed",
            "from_status": "new",
            "to_status": "resolved",
            "actor_id": desk.omar.id.to_string(),
        }),
    )
    .await;
    events.assert_dispatched_times::<FeedbackStatusChanged>(1);
    // Whoever moves a card hasn't opened it.
    app.assert_database_missing("feedback_reads", json!({ "feedback_item_id": desk.report }))
        .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_card_can_be_put_back_where_it_was(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;

    place(
        &desk,
        json!({ "report": desk.report, "status": "new", "shown": "new" }),
    )
    .await
    .assert_ok();

    app.assert_database_missing("feedback_activities", json!({ "action": "status_changed" }))
        .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_move_names_a_report_and_two_columns(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let id = desk.report;

    for (body, fields) in [
        (json!({}), &["report", "status", "shown"][..]),
        (json!({ "report": id, "status": "closed" }), &["shown"]),
        (
            json!({ "report": id, "status": "done", "shown": "new" }),
            &["status"],
        ),
        (
            json!({ "report": [1], "status": ["new"], "shown": ["new"] }),
            &["report", "status", "shown"],
        ),
    ] {
        place(&desk, body).await.assert_invalid(fields);
    }

    app.assert_database_has("feedback_items", json!({ "status": "new" }))
        .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_card_that_was_reopened_is_moved_only_from_where_it_is(
    app: Application,
) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    place(
        &desk,
        json!({ "report": desk.report, "status": "resolved", "shown": "new" }),
    )
    .await
    .assert_ok();
    let report = format!("{REPORTS}/{}", desk.report);
    let asked = app.get(&report).acting_as(&desk.lena).await.json();
    app.post(format!("{report}/answer"))
        .acting_as(&desk.lena)
        .json(json!({ "fixed": false, "asked_at": asked["data"]["asked_at"] }))
        .await
        .assert_ok();

    let refused = place(
        &desk,
        json!({ "report": desk.report, "status": "closed", "shown": "resolved" }),
    )
    .await;

    refused.assert_status(409);
    let answer = refused.json();
    assert_eq!(answer["code"], "reopened");
    assert_eq!(answer["data"]["reports"][0]["status"], "in_review");
    assert_eq!(answer["data"]["reports"][0]["answer"], "not_fixed");
    assert_eq!(answer["data"]["numbers"]["not_yet"], 1);
    app.assert_database_has("feedback_items", json!({ "status": "in_review" }))
        .await;

    // Now the developer saw it.
    place(
        &desk,
        json!({ "report": desk.report, "status": "closed", "shown": "in_review" }),
    )
    .await
    .assert_ok();
    Ok(())
}

#[cfg_attr(not(feature = "mcp"), ignore = "only an agent prepares a reply")]
#[laravel::test(app = create_with_agents)]
async fn a_move_is_finished_after_the_browser_went_away(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let events = event::fake();
    let lock = cache::lock(
        &format!("feedback-board:prepared:{}", desk.report),
        60.seconds(),
    )?;
    assert!(lock.acquire().await?);
    let asked = place(
        &desk,
        json!({ "report": desk.report, "status": "closed", "shown": "new" }),
    );
    let gone = tokio::time::timeout(Duration::from_millis(300), asked).await;
    assert!(gone.is_err());

    lock.release().await?;

    for _ in 0..100 {
        if events.dispatched::<FeedbackStatusChanged>().len() == 1 {
            break;
        }
        tokio::time::sleep(Duration::from_millis(50)).await;
    }
    events.assert_dispatched_times::<FeedbackStatusChanged>(1);
    app.assert_database_has("feedback_items", json!({ "status": "closed" }))
        .await;
    Ok(())
}

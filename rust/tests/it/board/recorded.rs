use laravel::testing::prelude::*;
use serde_json::Value;

use super::BOARD;
use crate::support::{Scenario, assert_recorded, create_recorded};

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

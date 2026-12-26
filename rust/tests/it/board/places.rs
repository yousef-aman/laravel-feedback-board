use feedback_board::FeedbackStatusChanged;
use laravel::db::{self, values};
use laravel::event;
use laravel::testing::TestResponse;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::BOARD;
use crate::support::{User, create, send_report, time_of};

// The reports 5 4 3 2 1 in the column of the new ones, as 1 is the oldest. The number of a report
// is not its id, as a database server goes on counting between the tests.
struct Column<'a> {
    app: &'a Application,
    omar: User,
    ids: Vec<i64>,
}

impl<'a> Column<'a> {
    async fn new(app: &'a Application) -> laravel::Result<Self> {
        app.freeze_second();
        let lena = User::factory().create().await?;
        let omar = User::factory().developer().create().await?;
        let mut ids = Vec::new();
        for days in (1..=5).rev() {
            let id = send_report(app, &lena).await["id"].as_i64().unwrap();
            db::table("feedback_items")
                .filter(db::col("id").eq(id))
                .update(values! { created_at: laravel::now() - days.days() })
                .await?;
            ids.push(id);
        }

        Ok(Self { app, omar, ids })
    }

    fn id(&self, report: usize) -> i64 {
        self.ids[report - 1]
    }

    async fn set(&self, report: usize, status: &str) -> laravel::Result<()> {
        db::table("feedback_items")
            .filter(db::col("id").eq(self.id(report)))
            .update(values! { status: status })
            .await?;

        Ok(())
    }

    async fn send(&self, body: Value) -> TestResponse {
        self.app
            .post(format!("{BOARD}/moves"))
            .acting_as(&self.omar)
            .json(body)
            .await
    }

    // The order after it, of the column that it was put in.
    async fn put(
        &self,
        report: usize,
        status: &str,
        above: Option<usize>,
        below: Option<usize>,
    ) -> Vec<usize> {
        let answer = self
            .send(json!({
                "report": self.id(report),
                "status": status,
                "shown": "new",
                "above": above.map(|report| self.id(report)),
                "below": below.map(|report| self.id(report)),
            }))
            .await;
        answer.assert_ok();

        self.reports(&answer.json(), status)
    }

    async fn order(&self, status: &str) -> Vec<usize> {
        let answer = self.app.get(BOARD).acting_as(&self.omar).await;

        self.reports(&answer.assert_ok().json(), status)
    }

    // A report that came later is 6.
    fn reports(&self, board: &Value, status: &str) -> Vec<usize> {
        let cards = board["data"]["reports"].as_array().unwrap();

        cards
            .iter()
            .filter(|card| card["status"] == status)
            .map(|card| self.ids.iter().position(|id| card["id"] == *id))
            .map(|place| place.map_or(6, |place| place + 1))
            .collect()
    }
}

#[laravel::test(app = create)]
async fn a_card_stays_where_it_was_put(app: Application) -> laravel::Result<()> {
    let column = Column::new(&app).await?;

    for (card, above, below, order) in [
        // Between two, at the top and at the bottom.
        (1, Some(5), Some(4), [5, 1, 4, 3, 2]),
        (2, None, Some(5), [2, 5, 4, 3, 1]),
        (5, Some(1), None, [4, 3, 2, 1, 5]),
        // One step up, one step down, and where it stands.
        (3, Some(5), Some(4), [5, 3, 4, 2, 1]),
        (3, Some(2), Some(1), [5, 4, 2, 3, 1]),
        (3, Some(4), Some(2), [5, 4, 3, 2, 1]),
        // A filter hides those between 5 and 2.
        (1, Some(5), Some(2), [5, 1, 4, 3, 2]),
    ] {
        db::table("feedback_items")
            .update(values! { board_position: None::<i64> })
            .await?;

        assert_eq!(column.put(card, "new", above, below).await, order);
        assert_eq!(column.order("new").await, order);
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn a_card_takes_its_place_in_another_column(app: Application) -> laravel::Result<()> {
    let column = Column::new(&app).await?;
    column.set(4, "in_review").await?;
    column.set(2, "in_review").await?;

    let order = column.put(5, "in_review", Some(4), Some(2)).await;

    assert_eq!(order, [4, 5, 2]);
    assert_eq!(column.order("new").await, [3, 1]);

    // Without a place, a card goes to its last one, or to its date.
    column.put(1, "new", None, Some(3)).await;
    column.put(1, "in_review", None, None).await;
    let order = column.put(3, "in_review", None, None).await;
    assert_eq!(order, [1, 4, 5, 3, 2]);
    Ok(())
}

#[laravel::test(app = create)]
async fn the_order_of_a_column_is_no_news(app: Application) -> laravel::Result<()> {
    let column = Column::new(&app).await?;
    let before = time_of(column.id(1), "updated_at").await?;
    let events = event::fake();
    app.travel(5.minutes());

    column.put(1, "new", Some(5), Some(4)).await;

    assert_eq!(time_of(column.id(1), "updated_at").await?, before);
    events.assert_not_dispatched::<FeedbackStatusChanged>();
    app.assert_database_missing("feedback_activities", json!({ "action": "status_changed" }))
        .await;
    // Only the card is written while there is room.
    for other in 2..=5 {
        app.assert_database_has(
            "feedback_items",
            json!({ "id": column.id(other), "board_position": null }),
        )
        .await;
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn a_new_report_is_above_a_card_that_was_put_at_the_top(
    app: Application,
) -> laravel::Result<()> {
    let column = Column::new(&app).await?;
    column.put(2, "new", None, Some(5)).await;
    app.travel(1.minutes());

    send_report(&app, &column.omar).await;

    assert_eq!(column.order("new").await, [6, 2, 5, 4, 3, 1]);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_card_goes_by_the_one_that_is_still_there(app: Application) -> laravel::Result<()> {
    let column = Column::new(&app).await?;

    column.set(4, "closed").await?;
    assert_eq!(
        column.put(1, "new", Some(4), Some(3)).await,
        [5, 1, 3, 2],
        "the lower one"
    );

    column.set(4, "new").await?;
    column.set(3, "closed").await?;
    assert_eq!(
        column.put(1, "new", Some(4), Some(3)).await,
        [5, 4, 1, 2],
        "the upper one"
    );

    column.set(4, "closed").await?;
    assert_eq!(
        column.put(1, "new", Some(4), Some(3)).await,
        [5, 1, 2],
        "neither, so it stays"
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn there_is_room_between_reports_of_the_same_second(app: Application) -> laravel::Result<()> {
    let column = Column::new(&app).await?;
    db::table("feedback_items")
        .update(values! { created_at: laravel::now() })
        .await?;
    let mut order = vec![5, 4, 3, 2, 1];
    assert_eq!(column.order("new").await, order);

    // The last card goes to the second place each time.
    for _ in 0..30 {
        let card = order.pop().unwrap();
        let answered = column
            .put(card, "new", Some(order[0]), Some(order[1]))
            .await;
        order.insert(1, card);
        assert_eq!(answered, order);
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn a_new_place_does_not_bring_a_report_back(app: Application) -> laravel::Result<()> {
    let column = Column::new(&app).await?;
    column.set(3, "in_progress").await?;

    assert_eq!(column.put(3, "new", Some(5), Some(4)).await, [5, 4, 2, 1]);

    app.assert_database_has(
        "feedback_items",
        json!({ "id": column.id(3), "status": "in_progress", "board_position": null }),
    )
    .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn the_place_of_a_card_is_checked(app: Application) -> laravel::Result<()> {
    let column = Column::new(&app).await?;

    column
        .send(json!({ "report": column.id(1), "status": "new", "shown": "new", "above": "x", "below": [2] }))
        .await
        .assert_invalid(&["above", "below"]);
    Ok(())
}

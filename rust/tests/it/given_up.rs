use std::time::Duration;

use feedback_board::{FeedbackCreated, FeedbackReopened, FeedbackReplied};
use laravel::Application;
use laravel::db::{self, col, values};
use laravel::event::Event;
use laravel::testing::prelude::*;
use tokio::sync::Notify;
use tokio::time::{sleep, timeout};

use crate::support::{REPORTS, User, configure, report};

static STARTED: Notify = Notify::const_new();
static FINISHED: Notify = Notify::const_new();

// What an application does about a report takes a moment.
async fn work() {
    STARTED.notify_one();
    sleep(Duration::from_millis(50)).await;
    FINISHED.notify_one();
}

fn with_slow_listeners() -> Application {
    configure()
        .with_events(|events, _| {
            events.listen(async |_: Event<FeedbackCreated>| work().await);
            events.listen(async |_: Event<FeedbackReplied>| work().await);
            events.listen(async |_: Event<FeedbackReopened>| work().await);
        })
        .create()
}

async fn give_up_in_the_middle(request: impl IntoFuture) {
    tokio::select! {
        _ = request.into_future() => panic!("the request was answered first"),
        () = STARTED.notified() => {}
    }
}

async fn is_finished() -> bool {
    timeout(Duration::from_secs(5), FINISHED.notified())
        .await
        .is_ok()
}

#[laravel::test(app = with_slow_listeners)]
async fn what_a_reporter_sends_is_heard_when_the_browser_goes_away(
    app: Application,
) -> laravel::Result<()> {
    let lena = User::factory().create().await?;

    give_up_in_the_middle(app.post(REPORTS).acting_as(&lena).json(report())).await;
    assert!(is_finished().await);

    let id: Option<i64> = db::table("feedback_items").value("id").await?;
    let id = id.unwrap();
    let send = |path: &str, body| {
        app.post(format!("{REPORTS}/{id}/{path}"))
            .acting_as(&lena)
            .json(body)
    };
    give_up_in_the_middle(send("replies", json!({ "body": "More" }))).await;
    assert!(is_finished().await);

    let now = laravel::now();
    db::table("feedback_items")
        .filter(col("id").eq(id))
        .update(values! { status: "resolved", resolved_at: &now })
        .await?;
    let asked_at = now.timestamp().to_string();
    give_up_in_the_middle(send(
        "answer",
        json!({ "fixed": false, "asked_at": asked_at }),
    ))
    .await;
    assert!(is_finished().await);

    Ok(())
}

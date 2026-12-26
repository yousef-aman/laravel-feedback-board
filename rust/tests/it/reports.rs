use std::sync::atomic::{AtomicBool, Ordering};

use feedback_board::FeedbackCreated;
use laravel::Application;
use laravel::event::Event;
use laravel::http::middleware::{ConvertEmptyStringsToNull, TrimStrings};
use laravel::http::{HeaderValue, Next, Response};
use laravel::model::update;
use laravel::prelude::*;
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use laravel::{db, event};
use serde_json::Value;

use crate::support::{
    REPORTS, User, configure, create, create_with, document, report, send_report,
};

fn with_two_reports_a_minute() -> Application {
    create_with(|settings| settings.reports_per_minute = 2)
}

fn without_context() -> Application {
    create_with(|settings| settings.context = false)
}

#[laravel::http::middleware]
async fn send_bytes_that_are_not_text(mut request: Request, next: Next) -> Response {
    let headers = request.headers_mut();
    headers.insert(
        "referer",
        HeaderValue::from_bytes(b"https://app.test/caf\xE9").unwrap(),
    );
    headers.insert(
        "user-agent",
        HeaderValue::from_bytes(b"Probe \xE9").unwrap(),
    );

    next.run(request).await
}

fn with_an_old_browser() -> Application {
    configure()
        .with_middleware(|middleware, _| {
            middleware.web(|web| {
                web.prepend(send_bytes_that_are_not_text);
            });
        })
        .create()
}

// An application that only has panels of Filament needs the spaces that people type there.
fn without_trimming() -> Application {
    configure()
        .with_middleware(|middleware, _| {
            middleware.remove::<TrimStrings>();
            middleware.remove::<ConvertEmptyStringsToNull>();
        })
        .create()
}

fn with_an_order() -> Application {
    configure()
        .with_routing(|routing, _| {
            routing.web(|route| {
                route.get("/orders/{order}", order);
            });
        })
        .create()
}

async fn order() -> impl IntoResponse {
    view("page", data! {})
}

fn with_a_listener_that_fails_once() -> Application {
    let has_failed = AtomicBool::new(false);

    configure()
        .with_events(|events, _| {
            events.listen(move |_: Event<FeedbackCreated>| {
                let result = match has_failed.swap(true, Ordering::Relaxed) {
                    true => Ok(()),
                    false => Err(laravel::Error::msg("The mail server is down.")),
                };

                async move { result }
            });
        })
        .create()
}

async fn origin() -> laravel::Result<Value> {
    let origin: Option<Value> = db::table("feedback_items").value("meta").await?;

    Ok(origin.unwrap())
}

#[laravel::test(app = create)]
async fn a_report_is_saved_with_its_page(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let answer = app
        .post(REPORTS)
        .acting_as(&user)
        .header("user-agent", "Probe/1.0")
        .json(json!({
            "type": "feature",
            "title": "Dark mode",
            "description": "Please",
            "page": {
                "url": "https://app.test/settings/profile?tab=2",
                "inertia": { "component": "settings/profile" },
            },
        }))
        .await;

    answer.assert_status(201);
    app.assert_database_has(
        "feedback_items",
        json!({
            "id": answer.json()["data"]["id"],
            "project": "default",
            "reporter_type": "user",
            "reporter_id": user.id.to_string(),
            "reporter_name": user.name,
            "reporter_email": user.email,
            "title": "Dark mode",
            "description": "Please",
            "type": "feature",
            "status": "new",
            "priority": null,
            "assignee_id": null,
        }),
    )
    .await;
    app.assert_database_has(
        "feedback_activities",
        json!({
            "feedback_item_id": answer.json()["data"]["id"],
            "actor_type": "user",
            "actor_id": user.id.to_string(),
            "action": "created",
            "from_status": null,
            "to_status": "new",
        }),
    )
    .await;
    assert_eq!(
        origin().await?,
        json!({
            "url": "https://app.test/settings/profile?tab=2",
            "user_agent": "Probe/1.0",
            "locale": "en",
            "context": {
                "v": 1,
                "app": {
                    "environment": "testing",
                    "stack": {
                        "language": "rust",
                        "framework": "laravel",
                        "framework_version": laravel::VERSION,
                    },
                },
                "page": {
                    "path": "/settings/profile",
                    "inertia": {
                        "component": "settings/profile",
                        "file": "resources/js/pages/settings/profile.tsx",
                    },
                },
            },
        })
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn a_new_report_is_as_active_as_it_is_old(app: Application) -> laravel::Result<()> {
    send_report(&app, &User::factory().create().await?).await;

    let time = async |column| -> laravel::Result<Option<Timestamp>> {
        db::table("feedback_items").value(column).await
    };
    assert!(time("created_at").await?.is_some());
    assert_eq!(
        time("reporter_activity_at").await?,
        time("created_at").await?
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn the_application_hears_of_a_new_report(app: Application) -> laravel::Result<()> {
    let events = event::fake();

    let sent = send_report(&app, &User::factory().create().await?).await;

    events.assert_dispatched_times::<FeedbackCreated>(1);
    events.assert_dispatched_where::<FeedbackCreated>(|event| sent["id"] == event.report_id);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_report_that_is_sent_again_is_saved_once(app: Application) -> laravel::Result<()> {
    let [lena, yara] = [
        User::factory().create().await?,
        User::factory().create().await?,
    ];
    let events = event::fake();
    let send = async |user: &User, key: &str| {
        let answer = app
            .post(REPORTS)
            .acting_as(user)
            .header("idempotency-key", key)
            .json(report())
            .await;

        answer.assert_status(201).json()
    };

    let first = send(&lena, "a1b2").await;
    app.travel(1.minutes());

    assert_eq!(send(&lena, "a1b2").await, first);
    app.assert_database_count("feedback_items", 1).await;
    app.assert_database_count("feedback_activities", 1).await;
    events.assert_dispatched_times::<FeedbackCreated>(1);

    send(&lena, "c3d4").await;
    send(&yara, "a1b2").await;
    app.assert_database_count("feedback_items", 3).await;
    Ok(())
}

#[laravel::test(app = with_a_listener_that_fails_once)]
async fn a_report_is_saved_once_when_the_application_fails_after_it(
    app: Application,
) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let send = || {
        app.post(REPORTS)
            .acting_as(&user)
            .header("idempotency-key", "a1b2")
            .json(report())
    };

    send().await.assert_status(500);
    send().await.assert_status(201);

    app.assert_database_count("feedback_items", 1).await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_report_that_is_sent_again_is_checked_again(app: Application) -> laravel::Result<()> {
    let mut user = User::factory().create().await?;
    let send = |user: &User, body: Value| {
        app.post(REPORTS)
            .acting_as(user)
            .header("idempotency-key", "a1b2")
            .json(body)
    };
    send(&user, report()).await.assert_status(201);

    send(&user, json!({ "type": "bug" }))
        .await
        .assert_invalid(&["title"]);
    update!(user { can_report: false }).await?;
    send(&user, report()).await.assert_forbidden();
    Ok(())
}

#[laravel::test(app = create)]
async fn a_guest_is_refused(app: Application) {
    app.post(REPORTS)
        .await
        .assert_unauthorized()
        .assert_exact_json(json!({ "message": "Unauthenticated." }))
        .assert_header("cache-control", "no-store, private");

    app.assert_database_empty("feedback_items").await;
}

#[laravel::test(app = create)]
async fn a_user_who_may_not_report_is_refused(app: Application) -> laravel::Result<()> {
    let user = User::factory().follower().create().await?;

    app.post(REPORTS)
        .acting_as(&user)
        .json(json!({}))
        .await
        .assert_forbidden()
        .assert_header("cache-control", "no-store, private");

    app.assert_database_empty("feedback_items").await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_report_needs_its_fields(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    for (body, field) in [
        (json!({ "type": "bug" }), "title"),
        (json!({ "type": "bug", "title": " " }), "title"),
        (json!({ "type": "bug", "title": "ص".repeat(256) }), "title"),
        (json!({ "type": "bug", "title": "a\0b" }), "title"),
        (json!({ "title": "No type" }), "type"),
        (json!({ "type": "nope", "title": "Another type" }), "type"),
        (
            json!({ "type": "bug", "title": "Long", "description": "a".repeat(16_001) }),
            "description",
        ),
        (
            json!({ "type": "bug", "title": "Broken", "description": "a\0b" }),
            "description",
        ),
    ] {
        app.post(REPORTS)
            .acting_as(&user)
            .json(body)
            .await
            .assert_invalid(&[field])
            .assert_header("cache-control", "no-store, private");
    }

    app.assert_database_empty("feedback_items").await;
    Ok(())
}

#[laravel::test(app = without_trimming)]
async fn the_fields_are_trimmed_in_every_application(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    let answer = app
        .post(REPORTS)
        .acting_as(&user)
        .json(json!({ "type": "bug", "title": " Spaces around ", "description": " " }))
        .await;

    answer.assert_status(201);
    app.assert_database_has(
        "feedback_items",
        json!({ "title": "Spaces around", "description": null }),
    )
    .await;
    let id = &answer.json()["data"]["id"];
    app.post(format!("{REPORTS}/{id}/replies"))
        .acting_as(&user)
        .json(json!({ "body": " " }))
        .await
        .assert_status(422);
    Ok(())
}

#[laravel::test(app = create)]
async fn the_fields_have_room_for_every_letter(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let [title, description] = ["ص".repeat(255), "😀".repeat(16_000)];

    app.post(REPORTS)
        .acting_as(&user)
        .json(json!({ "type": "bug", "title": title, "description": description }))
        .await
        .assert_status(201);

    app.assert_database_has(
        "feedback_items",
        json!({ "title": title, "description": description }),
    )
    .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_reporter_does_not_set_what_the_developers_decide(
    app: Application,
) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let mut body = report();
    body["status"] = "closed".into();
    body["priority"] = "urgent".into();
    body["reporter_id"] = "999".into();

    app.post(REPORTS)
        .acting_as(&user)
        .json(body)
        .await
        .assert_status(201);

    app.assert_database_has(
        "feedback_items",
        json!({ "status": "new", "priority": null, "reporter_id": user.id.to_string() }),
    )
    .await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_report_keeps_the_address_of_its_page(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let too_long = format!("https://app.test/{}", "a".repeat(2032));

    for (page, referer, expected) in [
        (
            json!({ "url": "https://app.test/a" }),
            Some("https://app.test/b"),
            json!("https://app.test/a"),
        ),
        (
            json!(null),
            Some("https://app.test/b"),
            json!("https://app.test/b"),
        ),
        (
            json!({ "url": too_long }),
            Some("https://app.test/b"),
            json!("https://app.test/b"),
        ),
        (json!({ "url": ["https://app.test/a"] }), None, json!(null)),
        (
            json!({ "url": "", "inertia": "settings/profile" }),
            None,
            json!(null),
        ),
        (
            json!({ "url": "https://app.test/a\0b" }),
            None,
            json!("https://app.test/a\0b"),
        ),
        (json!("https://app.test/a"), None, json!(null)),
        (json!(null), Some(&*too_long), json!(null)),
        (json!(null), None, json!(null)),
    ] {
        let mut body = report();
        body["page"] = page;
        let mut request = app.post(REPORTS).acting_as(&user).json(body);
        if let Some(referer) = referer {
            request = request.header("referer", referer);
        }

        request.await.assert_status(201);

        let origin = origin().await?;
        assert_eq!(origin.get("url").unwrap_or(&json!(null)), &expected);
        assert_eq!(origin["context"].get("page").is_some(), !expected.is_null());
        db::table("feedback_items").delete().await?;
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn a_page_that_the_application_does_not_have_is_left_out(
    app: Application,
) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let mut body = report();
    body["page"] = json!({ "url": "https://app.test/a", "inertia": { "component": "nope" } });

    app.post(REPORTS)
        .acting_as(&user)
        .json(body)
        .await
        .assert_status(201);

    assert_eq!(origin().await?["context"]["page"], json!({ "path": "/a" }));
    Ok(())
}

#[laravel::test(app = with_an_order)]
async fn a_report_names_the_route_of_its_page(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;
    let page = app.get("/orders/15").acting_as(&user).await.text();
    let button = document(&page).unwrap();
    let address = button["urls"]["reports"].as_str().unwrap();
    assert!(!page.contains("reports::order"), "{page}");

    for (url, expected) in [
        (
            "https://app.test/orders/15?tab=2",
            json!({
                "path": "/orders/15",
                "route": { "uri": "orders/{order}" },
                "handler": { "kind": "function", "class": "it::reports::order" },
            }),
        ),
        // Here the page changed its address without asking the server.
        (
            "https://app.test/orders/16",
            json!({ "path": "/orders/16" }),
        ),
    ] {
        let mut body = report();
        body["page"] = json!({ "url": url });
        app.post(address)
            .acting_as(&user)
            .json(body)
            .await
            .assert_status(201);

        assert_eq!(origin().await?["context"]["page"], expected);
        db::table("feedback_items").delete().await?;
    }
    Ok(())
}

#[laravel::test(app = without_context)]
async fn an_application_can_keep_the_context_out(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.post(REPORTS)
        .acting_as(&user)
        .header("referer", "https://app.test/a")
        .json(report())
        .await
        .assert_status(201);

    assert_eq!(
        origin().await?,
        json!({ "url": "https://app.test/a", "locale": "en" })
    );
    Ok(())
}

#[laravel::test(app = create)]
async fn a_long_header_does_not_fill_the_report(app: Application) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.post(REPORTS)
        .acting_as(&user)
        .header("user-agent", "x".repeat(6000))
        .header("referer", format!("https://app.test/{}", "x".repeat(2048)))
        .json(report())
        .await
        .assert_status(201);

    let origin = origin().await?;
    assert_eq!(origin["user_agent"], "x".repeat(2048));
    assert_eq!(origin["url"], Value::Null);
    Ok(())
}

#[laravel::test(app = with_an_old_browser)]
async fn a_header_that_is_not_text_does_not_cost_the_report(
    app: Application,
) -> laravel::Result<()> {
    let user = User::factory().create().await?;

    app.post(REPORTS)
        .acting_as(&user)
        .json(report())
        .await
        .assert_status(201);

    let origin = origin().await?;
    assert_eq!(origin["url"], "https://app.test/caf\u{FFFD}");
    assert_eq!(origin["user_agent"], "Probe \u{FFFD}");
    assert_eq!(origin["context"]["page"]["path"], "/caf\u{FFFD}");
    Ok(())
}

#[laravel::test(app = with_two_reports_a_minute)]
async fn a_user_sends_so_many_reports_a_minute(app: Application) -> laravel::Result<()> {
    let [busy, other] = [
        User::factory().create().await?,
        User::factory().create().await?,
    ];
    let send = async |user: &User| app.post(REPORTS).acting_as(user).json(report()).await;

    send(&busy).await.assert_status(201);
    send(&busy).await.assert_status(201);

    send(&busy)
        .await
        .assert_status(429)
        .assert_header_present("retry-after")
        .assert_header("cache-control", "no-store, private");
    send(&other).await.assert_status(201);
    Ok(())
}

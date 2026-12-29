use laravel::Application;
use laravel::testing::prelude::*;

use crate::support::{REPORTS, Scenario, create_recorded, report, report_address};

#[laravel::test(app = create_recorded)]
async fn nobody_keeps_an_answer(app: Application) -> laravel::Result<()> {
    let scenario = Scenario::insert(&app).await?;
    let lena = scenario.person("lena");
    let get = |path: &str| app.get(format!("{REPORTS}{path}"));
    let post = |path: &str| app.post(format!("{REPORTS}{path}"));
    let late = json!({ "fixed": true, "asked_at": "2020-01-01T00:00:00+00:00" });
    let changed = report_address(&app, lena, "en")
        .await
        .replace("locale=en", "locale=ar");

    let edit = json!({
        "title": "Save fails",
        "description": null,
        "format": "plain",
        "edited_at": "2020-01-01T00:00:00+00:00",
    });

    for (status, request) in [
        (200, get("").acting_as(lena)),
        (
            201,
            post("/8/replies")
                .acting_as(lena)
                .json(json!({ "body": "Any news?" })),
        ),
        (
            400,
            post("/8/replies")
                .acting_as(lena)
                .header("content-type", "application/json")
                .body("{"),
        ),
        (401, get("")),
        (403, get("/8").acting_as(scenario.person("yara"))),
        (403, app.post(changed).acting_as(lena).json(report())),
        (404, get("/999").acting_as(lena)),
        (409, post("/8/answer").acting_as(lena).json(late)),
        (409, post("/8/edit").acting_as(lena).json(edit)),
        (
            422,
            post("/8/replies")
                .acting_as(lena)
                .json(json!({ "body": "" })),
        ),
    ] {
        request
            .await
            .assert_status(status)
            .assert_header("cache-control", "no-store, private")
            .assert_header("content-type", "application/json");
    }
    Ok(())
}

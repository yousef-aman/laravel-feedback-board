use feedback_board::Settings;
use feedback_board::{FeedbackStatusChanged, Status};
use laravel::Application;
use laravel::cache;
use laravel::event::{Event, listener};
use laravel::prelude::*;
use laravel::testing::prelude::*;

use crate::support::{User, configure, send_report};

// The README copies its code from these files.
const COMPILED: [&str; 12] = [
    include_str!("readme.rs"),
    include_str!("../../examples/host/main.rs"),
    include_str!("../../examples/host/user.rs"),
    include_str!("../../examples/host/resources/views/home.html"),
    include_str!("../../examples/host/resources/views/layout.html"),
    include_str!("../host/resources/views/inertia.html"),
    include_str!("support/users.rs"),
    include_str!("../../src/actions/removal.rs"),
    include_str!("../../src/person.rs"),
    include_str!("../../src/provider.rs"),
    include_str!("../../src/screens.rs"),
    include_str!("../../src/theme.rs"),
];

#[test]
fn the_code_of_the_readme_is_code_that_compiles() {
    let lines = |text: &str| -> Vec<String> {
        text.lines()
            .map(|line| line.trim().trim_start_matches("///").trim())
            .map(|line| line.trim_start_matches("# ").to_owned())
            .filter(|line| !line.is_empty() && !line.starts_with("//") && !line.starts_with("<!--"))
            .collect()
    };
    let compiled = COMPILED.map(lines);
    let readme = include_str!("../../README.md");
    let blocks = ["```rust\n", "```html\n"]
        .into_iter()
        .flat_map(|fence| readme.split(fence).skip(1))
        .filter_map(|rest| rest.split("```").next());

    for block in blocks {
        let is_copied = compiled.iter().any(|file| {
            let mut file = file.iter();
            lines(block).iter().all(|line| file.any(|own| own == line))
        });

        assert!(is_copied, "{block}");
    }
}

#[listener]
pub async fn count_fixed_reports(event: Event<FeedbackStatusChanged>) -> laravel::Result<()> {
    if event.to == Status::Resolved {
        cache::increment_or_add("fixed-reports", 1, 30.days()).await?;
    }

    Ok(())
}

fn as_the_readme_says() -> Application {
    configure()
        .with_config(|config, _| {
            let settings = config.section_mut::<Settings>();
            settings.max_files = 5;
            settings.extensions.push("csv".to_owned());
        })
        .with_events(|events, _| {
            events.discover(env!("CARGO_CRATE_NAME"));
        })
        .create()
}

#[laravel::test(app = as_the_readme_says)]
async fn an_application_changes_settings_and_listens(app: Application) -> laravel::Result<()> {
    let developer = User::factory().developer().create().await?;
    let report = send_report(&app, &developer).await;
    assert_eq!(report["attachments"]["max_files"], 5);

    let status = format!(
        "/feedback-board/api/v1/board/reports/{}/status",
        report["id"]
    );
    app.post(status)
        .acting_as(&developer)
        .json(serde_json::json!({ "status": "resolved", "shown": "new" }))
        .await
        .assert_ok();

    assert_eq!(cache::get::<i64>("fixed-reports").await?, Some(1));
    Ok(())
}

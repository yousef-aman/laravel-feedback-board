use feedback_board::{McpSettings, Settings};
use laravel::Application;

use crate::support::{configure, create_with};

async fn refusal_of(app: Application) -> String {
    let error = app.boot().await.expect_err("it started");

    format!("{error:#}")
}

type Change = fn(&mut Settings);

#[laravel::test]
async fn an_application_with_settings_that_cannot_work_does_not_start() {
    let cases: [(Change, &str); 13] = [
        (|it| it.project.clear(), "`project` is empty"),
        (|it| it.user_type.clear(), "`user_type` is empty"),
        (|it| it.route_prefix.clear(), "`route_prefix` is ``"),
        (
            |it| it.route_prefix = "/".to_owned(),
            "`route_prefix` is `/`",
        ),
        (
            |it| it.route_prefix = "{team}/support".to_owned(),
            "`route_prefix` is `{team}/support`, which isn't a path such as `feedback-board`",
        ),
        (
            |it| it.route_prefix = "{team".to_owned(),
            "`route_prefix` is `{team`",
        ),
        (
            |it| it.reports_per_minute = 0,
            "`reports_per_minute` must be at least 1",
        ),
        (|it| it.directory.clear(), "`directory` is ``"),
        (
            |it| it.directory = "../files".to_owned(),
            "`directory` is `../files`, which isn't a directory on the disk",
        ),
        (|it| it.max_kb = 0, "`max_kb` must be at least 1"),
        (|it| it.max_files = 0, "`max_files` must be at least 1"),
        (|it| it.extensions.clear(), "`extensions` is empty"),
        (
            |it| it.extensions = vec![" ".to_owned(), ".".to_owned()],
            "`extensions` is empty",
        ),
    ];

    for (change, problem) in cases {
        let error = refusal_of(create_with(change)).await;

        assert_eq!(error.matches("\n  - ").count(), 1, "{error}");
        assert!(error.contains(problem), "{error}");
    }
}

#[laravel::test]
async fn every_problem_is_named_at_once() {
    let app = configure()
        .with_envs([("FEEDBACK_BOARD_DISK", "s4")])
        .with_config(|config, _| {
            config.section_mut::<Settings>().project.clear();
            let agents = config.section_mut::<McpSettings>();
            agents.requests_per_minute = 0;
            agents.max_images = 0;
            agents.max_image_kb = 0;
            agents.reply_max_chars = 0;
        })
        .create();

    let error = refusal_of(app).await;

    assert!(
        error.ends_with(
            "the settings of the feedback board are invalid:\n  \
           - `project` is empty\n  \
           - `disk` is `s4`, but the application has no disk with that name\n  \
           - `requests_per_minute` must be at least 1\n  \
           - `max_images` must be at least 1\n  \
           - `max_image_kb` must be at least 1\n  \
           - `reply_max_chars` must be at least 1"
        ),
        "{error}"
    );
}

#[cfg(not(feature = "mcp"))]
#[laravel::test]
async fn agents_need_the_feature_with_their_server() {
    let app = configure()
        .with_envs([("FEEDBACK_BOARD_MCP", "true")])
        .with_config(|config, _| config.section_mut::<Settings>().max_kb = 0)
        .create();

    let error = refusal_of(app).await;

    assert!(
        error.ends_with(
            "the settings of the feedback board are invalid:\n  \
           - `max_kb` must be at least 1\n  \
           - `FEEDBACK_BOARD_MCP` is on, but the server for agents is missing: add the feature \
           `mcp` to the dependency `laravel-feedback-board`"
        ),
        "{error}"
    );
}

#[laravel::test]
async fn a_path_of_several_parts_works() {
    let app = create_with(|settings| {
        settings.route_prefix = "/help/feed_back.v1~2/".to_owned();
        settings.directory = "/files/feedback/".to_owned();
    });

    app.boot().await.expect("it did not start");
}

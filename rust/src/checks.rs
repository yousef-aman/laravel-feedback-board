use laravel::config::Config;
use laravel::config::filesystems::Filesystems;

use crate::settings::{McpSettings, Settings};

// Settings that would fail the first request that needs them stop the application at its start.
pub fn check(config: &Config) -> laravel::Result<()> {
    let settings = config.section::<Settings>();
    let mcp = config.section::<McpSettings>();
    let disks = &config.section::<Filesystems>().disks;
    let Settings {
        route_prefix,
        disk,
        directory,
        ..
    } = settings;

    let checks = [
        (
            !settings.project.is_empty(),
            "`project` is empty".to_owned(),
        ),
        (
            !settings.user_type.is_empty(),
            "`user_type` is empty".to_owned(),
        ),
        (
            is_path(route_prefix, is_part_of_an_address),
            format!(
                "`route_prefix` is `{route_prefix}`, which isn't a path such as `feedback-board`"
            ),
        ),
        (
            settings.reports_per_minute > 0,
            "`reports_per_minute` must be at least 1".to_owned(),
        ),
        (
            disks.contains_key(disk),
            format!("`disk` is `{disk}`, but the application has no disk with that name"),
        ),
        (
            is_path(directory, |part| part != "." && part != ".."),
            format!("`directory` is `{directory}`, which isn't a directory on the disk"),
        ),
        (
            settings.max_kb > 0,
            "`max_kb` must be at least 1".to_owned(),
        ),
        (
            settings.max_files > 0,
            "`max_files` must be at least 1".to_owned(),
        ),
        (
            !settings.allowed_extensions().is_empty(),
            "`extensions` is empty".to_owned(),
        ),
        (
            cfg!(feature = "mcp") || !mcp.enabled,
            "`FEEDBACK_BOARD_MCP` is on, but the server for agents is missing: add the feature \
             `mcp` to the dependency `laravel-feedback-board`"
                .to_owned(),
        ),
        (
            mcp.requests_per_minute > 0,
            "`requests_per_minute` must be at least 1".to_owned(),
        ),
        (
            mcp.max_images > 0,
            "`max_images` must be at least 1".to_owned(),
        ),
        (
            mcp.max_image_kb > 0,
            "`max_image_kb` must be at least 1".to_owned(),
        ),
        (
            mcp.reply_max_chars > 0,
            "`reply_max_chars` must be at least 1".to_owned(),
        ),
    ];
    let problems: String = checks
        .into_iter()
        .filter(|(is_fine, _)| !is_fine)
        .map(|(_, problem)| format!("\n  - {problem}"))
        .collect();
    if problems.is_empty() {
        return Ok(());
    }

    Err(laravel::Error::msg(format!(
        "the settings of the feedback board are invalid:{problems}"
    )))
}

fn is_path(path: &str, is_part: impl Fn(&str) -> bool) -> bool {
    path.trim_matches('/')
        .split('/')
        .all(|part| !part.is_empty() && is_part(part))
}

fn is_part_of_an_address(part: &str) -> bool {
    part.chars()
        .all(|character| character.is_ascii_alphanumeric() || "_.~-".contains(character))
}

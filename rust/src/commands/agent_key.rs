use laravel::auth::Authorizable;
use laravel::config::Section;
use laravel::console::{Console, command};

use crate::actions::agent_keys::{self, MAX_KEYS, NotIssued};
use crate::connection::Connection;
use crate::directory;
use crate::models::{AgentLevel, ReportPolicy};
use crate::settings::{McpSettings, Settings};

/// Create an agent key for a developer
#[command("feedback-board:agent-key")]
pub async fn create(
    /// The developer's ID
    user: String,
    /// The key's name
    #[arg(long, default_value = "Console")]
    name: String,
    /// notes, drafts or send
    #[arg(long, default_value = "notes")]
    level: String,
    console: &mut Console,
    settings: Section<Settings>,
    mcp: Section<McpSettings>,
) -> laravel::Result<u8> {
    if !mcp.is_available() {
        return refuse(
            console,
            "The MCP server needs the feature `mcp` of laravel-feedback-board and \
             FEEDBACK_BOARD_MCP=true.",
        );
    }
    if name.is_empty() || name.chars().count() > 60 {
        return refuse(console, "The name is required and at most 60 characters.");
    }
    let Some(level) = AgentLevel::named(&level) else {
        return refuse(console, "The level must be notes, drafts or send.");
    };
    let highest = mcp.highest_level();
    if level > highest {
        return refuse(
            console,
            format!(
                "The level \"{}\" is above this app's ceiling ({}). Set \
                 FEEDBACK_BOARD_MCP_OUTCOMES to raise it.",
                level.name(),
                highest.name()
            ),
        );
    }

    let Some(developer) = directory::find(&settings.user_type, &user).await? else {
        return refuse(console, format!("User {user} was not found."));
    };
    if !developer.can(ReportPolicy::manage, ()).await? {
        return refuse(console, format!("User {user} is not a developer."));
    }

    let issued = match agent_keys::issue(&developer, &name, level).await {
        Ok(issued) => issued,
        Err(error) => {
            return match error.downcast_ref() {
                Some(NotIssued::TooMany) => refuse(
                    console,
                    format!("User {user} has {MAX_KEYS} keys. Revoke one on the board first."),
                ),
                Some(NotIssued::Busy) => refuse(console, "Try again in a moment."),
                None => Err(error),
            };
        }
    };

    console.line(&issued.plain);
    console.new_line();
    console.line(Connection::new(&laravel::config()).command(&issued.plain));

    Ok(0)
}

fn refuse(console: &mut Console, reason: impl AsRef<str>) -> laravel::Result<u8> {
    console.error(reason.as_ref());

    Ok(1)
}

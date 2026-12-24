use std::str::FromStr;

use laravel::Enum;
use laravel::config::Section;
use serde::{Deserialize, Serialize};

use crate::files::IMAGES;
use crate::models::AgentLevel;

/// How the feedback board behaves. An application with settings that cannot work does not start.
///
/// Settings with a `FEEDBACK_BOARD_*` variable are read from the environment. Change any of them
/// where the application sets its configuration:
///
/// ```no_run
/// # let mut config = laravel::config::Config::default();
/// config.section_mut::<feedback_board::Settings>().max_files = 5;
/// ```
#[derive(Clone, Debug, Section)]
pub struct Settings {
    /// The project that new reports are filed under, for applications that share a database.
    #[env("FEEDBACK_BOARD_PROJECT", default = "default")]
    pub project: String,

    /// The first part of every address of the package.
    #[section(default = "feedback-board")]
    pub route_prefix: String,

    /// When the screens are dark. [`set_theme`](crate::set_theme) decides for one request.
    #[env("FEEDBACK_BOARD_THEME", default = Theme::Class)]
    pub theme: Theme,

    /// The disk that keeps the files. It should be private: the package checks who may open one.
    #[env("FEEDBACK_BOARD_DISK", default = "local")]
    pub disk: String,

    /// The directory of the files on their disk.
    #[section(default = "feedback-board")]
    pub directory: String,

    /// The most kilobytes in one file.
    #[section(default = 10_240)]
    pub max_kb: u64,

    /// The most files in the report form, and in one reply.
    #[section(default = 10)]
    pub max_files: usize,

    /// The extensions of the files that a report accepts, such as `pdf` or `.PDF`.
    #[section(default = ["jpg", "jpeg", "png", "gif", "webp", "pdf", "txt", "log"].map(str::to_owned).to_vec())]
    pub extensions: Vec<String>,

    /// Whether to remove the location and the camera's details from JPEG, PNG, and WebP files.
    #[section(default = true)]
    pub strip_metadata: bool,

    /// The reports that one user may send a minute.
    #[section(default = 10)]
    pub reports_per_minute: u32,

    /// Whether a report keeps the route and the code of its page, and the application's version.
    #[env("FEEDBACK_BOARD_CONTEXT", default = true)]
    pub context: bool,

    /// The version to keep with a report. Without one, it is the short commit hash, if the
    /// application runs from a Git checkout.
    #[env("FEEDBACK_BOARD_APP_VERSION")]
    pub app_version: Option<String>,

    /// Who hears by mail about a new report and what its reporter writes, unless the application
    /// names its developers with [`notify_developers`](crate::FeedbackBoard::notify_developers).
    #[env("FEEDBACK_BOARD_DEVELOPER_EMAIL", separator = ",")]
    pub developer_emails: Vec<String>,

    /// Whether the package sends mail.
    #[section(default = true)]
    pub mail: bool,

    /// The name for the application's users in the `*_type` columns.
    #[section(default = "user")]
    pub user_type: String,
}

impl Settings {
    pub(crate) fn allowed_extensions(&self) -> Vec<String> {
        let mut extensions = Vec::new();
        for extension in &self.extensions {
            let extension = extension.trim();
            let extension = extension.strip_prefix('.').unwrap_or(extension);
            let extension = extension.to_lowercase();
            if !extension.is_empty() && !extensions.contains(&extension) {
                extensions.push(extension);
            }
        }

        extensions
    }

    pub(crate) fn image_extensions(&self) -> Vec<&'static str> {
        let allowed = self.allowed_extensions();

        IMAGES
            .into_iter()
            .map(|(image, _)| image)
            .filter(|image| allowed.iter().any(|extension| extension == image))
            .collect()
    }

    pub(crate) const fn max_bytes(&self) -> u64 {
        self.max_kb.saturating_mul(1024)
    }

    pub(crate) fn max_megabytes(&self) -> String {
        let megabytes = format!("{:.1}", self.max_kb as f64 / 1024.0);

        megabytes
            .strip_suffix(".0")
            .unwrap_or(&megabytes)
            .to_owned()
    }
}

/// What a coding agent may do through the MCP server.
#[derive(Clone, Debug, Section)]
pub struct McpSettings {
    /// Whether agents can connect. The server is part of the crate's feature `mcp`.
    #[env("FEEDBACK_BOARD_MCP", default = false)]
    pub enabled: bool,

    /// The most that any key may do. Each key's own level can only be lower.
    #[env("FEEDBACK_BOARD_MCP_OUTCOMES", default = McpOutcomes::Off)]
    pub outcomes: McpOutcomes,

    /// The requests that an agent may send a minute with one key.
    #[section(default = 60)]
    pub requests_per_minute: u32,

    /// The most screenshots in one answer. At least 1.
    #[section(default = 4)]
    pub max_images: usize,

    /// The most kilobytes of a screenshot in an answer. A larger one is only named.
    #[section(default = 3072)]
    pub max_image_kb: u64,

    /// The most characters in an answer that an agent prepares.
    #[section(default = 2000)]
    pub reply_max_chars: usize,
}

impl McpSettings {
    pub(crate) const fn is_available(&self) -> bool {
        cfg!(feature = "mcp") && self.enabled
    }

    pub(crate) fn outcomes_on(&self) -> bool {
        self.is_available() && self.outcomes != McpOutcomes::Off
    }

    pub(crate) const fn highest_level(&self) -> AgentLevel {
        match self.outcomes {
            McpOutcomes::Off => AgentLevel::Notes,
            McpOutcomes::Drafts => AgentLevel::Drafts,
            McpOutcomes::Send => AgentLevel::Send,
        }
    }

    pub(crate) fn levels(&self) -> Vec<AgentLevel> {
        AgentLevel::VARIANTS
            .iter()
            .copied()
            .filter(|level| *level <= self.highest_level())
            .collect()
    }
}

/// When the screens are dark.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Theme {
    /// When an element around the screen has the class `dark`.
    Class,
    /// When the reader's operating system is.
    System,
    /// Never.
    Light,
    /// Always.
    Dark,
}

/// How far a coding agent may go with an answer to the reporter.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum McpOutcomes {
    /// It writes notes for the developers only.
    Off,
    /// It prepares answers, and a developer sends them.
    Drafts,
    /// It sends an answer that a developer approved.
    Send,
}

impl FromStr for Theme {
    type Err = String;

    fn from_str(value: &str) -> Result<Self, Self::Err> {
        match value.trim().to_lowercase().as_str() {
            "class" => Ok(Self::Class),
            "system" => Ok(Self::System),
            "light" => Ok(Self::Light),
            "dark" => Ok(Self::Dark),
            _ => Err("it isn't `class`, `system`, `light`, or `dark`".to_owned()),
        }
    }
}

impl FromStr for McpOutcomes {
    type Err = String;

    fn from_str(value: &str) -> Result<Self, Self::Err> {
        match value.trim().to_lowercase().as_str() {
            "off" => Ok(Self::Off),
            "drafts" => Ok(Self::Drafts),
            "send" => Ok(Self::Send),
            _ => Err("it isn't `off`, `drafts`, or `send`".to_owned()),
        }
    }
}

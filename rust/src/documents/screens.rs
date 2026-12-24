use laravel::prelude::*;
use laravel::{lang, url};
use serde_json::{Map, Value, json};

use super::{Documents, stylesheet};
use crate::current_user::Access;
use crate::http::reports;
use crate::locale;
use crate::models::AgentLevel;
use crate::settings::{McpOutcomes, McpSettings};
use crate::theme::theme;

// The name of a group stands for all of its texts.
const SHARED_TEXTS: [&str; 15] = [
    "close",
    "files",
    "type",
    "images",
    "status",
    "role",
    "answer",
    "composer",
    "standalone",
    "screens",
    "form.uploading",
    "form.max_files_reached",
    "form.file_too_large",
    "form.file_type_not_allowed",
    "form.error_session",
];

const REPORTS_TEXTS: [&str; 6] = [
    "reports",
    "item",
    "form.cancel",
    "board.my_reports",
    "board.new_report",
    "board.empty_reports",
];

const BOARD_TEXTS: [&str; 12] = [
    "priority",
    "activity.someone",
    "activity.sentence",
    "kanban",
    "numbers",
    "detail",
    "agents",
    "outcomes",
    "board",
    "item.description",
    "item.no_description",
    "destinations.pull_request",
];

const NOT_ON_THE_BOARD: [&str; 5] = [
    "detail.send_github",
    "detail.send_github_confirm",
    "detail.github_queued",
    "board.context_errors",
    "outcomes.image_type_unknown",
];

impl Documents<'_> {
    pub fn reports_screen(&self, access: Access) -> laravel::Result<Value> {
        let form = match access {
            Access::Form => Some(self.button(access, None)?),
            Access::Reports => None,
        };
        let mut document = self.screen(&REPORTS_TEXTS, &[])?;
        document.insert("form".to_owned(), json!(form));

        Ok(document.into())
    }

    pub fn board_screen(&self) -> laravel::Result<Value> {
        let mut document = self.screen(&BOARD_TEXTS, &NOT_ON_THE_BOARD)?;
        document.insert("agents".to_owned(), self.agents());

        Ok(document.into())
    }

    fn screen(&self, texts: &[&str], except: &[&str]) -> laravel::Result<Map<String, Value>> {
        let locale = lang::locale();
        let app = &self.config.app;
        // The address of the reports is the only one that has both parts that the screens ask for.
        let reports = route!(reports::store, self.query.pairs())?;
        let (reports, query) = reports.split_once('?').unwrap_or((&reports, ""));

        Ok([
            ("v", json!(1)),
            ("theme", json!(theme())),
            ("dir", json!(self.words.get("dir"))),
            ("locale", json!(locale::tag(&locale))),
            (
                "app",
                json!({ "name": app.name, "url": url::to("/").trim_end_matches('/') }),
            ),
            (
                "api",
                json!({ "url": reports.trim_end_matches("/reports"), "query": query }),
            ),
            ("urls", json!({ "stylesheet": stylesheet() })),
            ("images", self.images()),
            ("time", json!(self.texts.relative_times(&locale).as_deref())),
            (
                "strings",
                self.words
                    .tree(&[&SHARED_TEXTS, texts].concat(), except)
                    .into(),
            ),
        ]
        .map(|(name, value)| (name.to_owned(), value))
        .into_iter()
        .collect())
    }

    fn images(&self) -> Value {
        let settings = self.settings();
        let extensions = settings.image_extensions();
        if extensions.is_empty() {
            return Value::Null;
        }

        json!({
            "max_files": settings.max_files(),
            "max_kb": settings.max_kb,
            "extensions": extensions,
        })
    }

    fn agents(&self) -> Value {
        let mcp = self.config.section::<McpSettings>();
        if !mcp.enabled {
            return Value::Null;
        }

        let highest = match mcp.outcomes {
            McpOutcomes::Off => AgentLevel::Notes,
            McpOutcomes::Drafts => AgentLevel::Drafts,
            McpOutcomes::Send => AgentLevel::Send,
        };
        let levels = AgentLevel::VARIANTS
            .iter()
            .filter(|level| **level <= highest);

        json!({ "levels": levels.collect::<Vec<_>>() })
    }
}

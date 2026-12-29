use std::collections::BTreeMap;

use laravel::crypt;
use laravel::prelude::*;
use serde_json::{Value, json};

use super::{Documents, stylesheet};
use crate::context::PageRoute;
use crate::current_user::Access;
use crate::http::reports;
use crate::models::ReportType;
use crate::pages;
use crate::theme::theme;

const FORM_TEXTS: [&str; 22] = [
    "heading",
    "intro",
    "type",
    "title",
    "title_placeholder",
    "description",
    "description_placeholder",
    "attachments",
    "drop",
    "browse",
    "submit",
    "cancel",
    "view_reports",
    "sent_title",
    "sent_ref",
    "sent_body",
    "follow",
    "send_another",
    "sending",
    "error_session",
    "error_rate_limited",
    "error_generic",
];

impl Documents<'_> {
    pub fn button(&self, access: Access, page: Option<&PageRoute>) -> laravel::Result<Value> {
        match access {
            Access::Form => self.form(page),
            Access::Reports => self.link(),
        }
    }

    fn link(&self) -> laravel::Result<Value> {
        Ok(json!({
            "v": 1,
            "access": "reports",
            "theme": theme(),
            "dir": self.words.get("dir"),
            "urls": { "my_reports": route!(pages::reports)?, "stylesheet": stylesheet() },
            "strings": { "my_reports": self.words.get("board.my_reports") },
        }))
    }

    fn form(&self, page: Option<&PageRoute>) -> laravel::Result<Value> {
        let settings = self.settings();
        // Encrypted, because it names the application's code.
        let route = page.filter(|_| settings.context);
        let route = route.map(crypt::encrypt).transpose()?;
        let route = route.as_deref().map(|route| ("route", route));
        let address: Vec<_> = self.query.pairs().into_iter().chain(route).collect();

        Ok(json!({
            "v": 1,
            "access": "form",
            "theme": theme(),
            "dir": self.words.get("dir"),
            "urls": {
                "reports": route!(reports::store, address)?,
                "my_reports": route!(pages::reports)?,
                "stylesheet": stylesheet(),
            },
            "attachments": {
                "max_files": settings.max_files,
                "max_kb": settings.max_kb,
                "extensions": settings.allowed_extensions(),
            },
            "types": self.types(),
            "editor": self.editor(),
            "strings": self.form_texts(),
        }))
    }

    fn types(&self) -> Vec<Value> {
        ReportType::VARIANTS
            .iter()
            .map(|kind| {
                let name = kind.name();

                json!({
                    "value": name,
                    "label": self.words.get(&format!("type.{name}")),
                    "hint": self.words.get(&format!("type_hint.{name}")),
                    "icon": kind.icon(),
                })
            })
            .collect()
    }

    // What only the browser knows, such as the name of a file, stays as a placeholder.
    fn form_texts(&self) -> BTreeMap<&'static str, String> {
        let words = &self.words;
        let settings = self.settings();
        let extensions = settings.allowed_extensions().join(", ").to_uppercase();
        let megabytes = settings.max_megabytes();
        let max_files = settings.max_files.to_string();
        let hint = [
            words.get("form.paste_hint").to_owned(),
            words.fill(
                "form.attachments_hint",
                &[("types", &extensions), ("size", &megabytes)],
            ),
            words.fill("form.max_files", &[("count", &max_files)]),
        ];

        let own = FORM_TEXTS.map(|name| (name, words.get(&format!("form.{name}")).to_owned()));
        let others = [
            ("launcher", "launcher"),
            ("close", "close"),
            ("remove_file", "form.remove_file"),
            ("context_note", "form.context"),
            ("load_failed", "screens.load_failed"),
            ("uploading_files", "form.uploading_files"),
            ("attachments_failed_named", "form.attachments_failed_named"),
            ("file_type_not_allowed", "form.file_type_not_allowed"),
            ("size_kb", "files.kb"),
            ("size_mb", "files.mb"),
        ]
        .map(|(name, text)| (name, words.get(text).to_owned()));
        let filled = [
            ("attachments_hint", hint.join(" · ")),
            (
                "max_files_reached",
                words.fill("form.max_files_reached", &[("count", &max_files)]),
            ),
            (
                "file_too_large",
                words.fill("form.file_too_large", &[("size", &megabytes)]),
            ),
        ];

        own.into_iter().chain(others).chain(filled).collect()
    }
}

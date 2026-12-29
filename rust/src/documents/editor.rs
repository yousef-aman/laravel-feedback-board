use laravel::url::vendor_asset;
use serde_json::{Map, Value, json};

use super::Documents;
use crate::NAMESPACE;

// The names that the editor's script knows, and the texts that they stand for.
const TEXTS: [(&str, &str); 12] = [
    ("label", "editor.label"),
    ("bold", "editor.bold"),
    ("italic", "editor.italic"),
    ("heading", "editor.heading"),
    ("numbered", "editor.numbered"),
    ("bullets", "editor.bullets"),
    ("link", "editor.link"),
    ("link_address", "editor.link_address"),
    ("link_save", "outcomes.save"),
    ("link_remove", "editor.link_remove"),
    ("image", "composer.attach_image"),
    ("remove_image", "composer.remove_image"),
];

impl Documents<'_> {
    // The browser loads it when someone starts to write.
    pub(super) fn editor(&self) -> Value {
        let texts: Map<_, _> = TEXTS
            .iter()
            .map(|(name, text)| ((*name).to_owned(), self.words.get(text).into()))
            .collect();

        json!({ "url": vendor_asset(NAMESPACE, "editor.js"), "strings": texts })
    }
}

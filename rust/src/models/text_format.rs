use std::borrow::Cow;

use laravel::Enum;
use serde::{Deserialize, Serialize};

use crate::plain_text::plain_text;

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize, Enum)]
#[serde(rename_all = "snake_case")]
pub enum TextFormat {
    #[default]
    Plain,
    Markdown,
}

impl TextFormat {
    // The column of a plain text is empty, as it is for every text from before there were formats.
    pub fn stored(self) -> Option<Self> {
        (self != Self::Plain).then_some(self)
    }

    // For a place that draws no formats, such as a mail.
    pub fn plain(self, text: &str) -> Cow<'_, str> {
        match self {
            Self::Plain => text.into(),
            Self::Markdown => plain_text(text).into(),
        }
    }
}

mod button;
mod screens;

use laravel::config::Config;
use laravel::crypt::Encrypter;
use laravel::lang;
use laravel::url::vendor_asset;

use crate::NAMESPACE;
use crate::current_user::CurrentUser;
use crate::settings::Settings;
use crate::signed_query::SignedQuery;
use crate::texts::{Texts, Words};

/// Writes what the screens of a page start from, for one user and in the language of the request.
pub struct Documents<'a> {
    config: std::sync::Arc<Config>,
    texts: &'a Texts,
    words: Words,
    query: SignedQuery,
}

impl<'a> Documents<'a> {
    pub fn new(user: &CurrentUser, texts: &'a Texts, keys: &Encrypter) -> Self {
        let locale = lang::locale();

        Self {
            config: laravel::config(),
            texts,
            words: texts.words(&locale),
            query: SignedQuery::new(keys, &locale, &user.id),
        }
    }

    fn settings(&self) -> &Settings {
        self.config.section()
    }
}

fn stylesheet() -> String {
    vendor_asset(NAMESPACE, "feedback-board.css")
}

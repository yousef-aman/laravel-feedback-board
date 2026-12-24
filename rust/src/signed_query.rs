use hmac::{Hmac, KeyInit, Mac};
use laravel::axum::extract::Query;
use laravel::axum::http::Uri;
use laravel::crypt::Encrypter;
use sha2::Sha256;

use crate::locale;

const NAMES: [&str; 3] = ["locale", "user", "signature"];

/// What an address in a page says about the page: its language, and the user it was made for.
///
/// The answers to the page's requests are in the page's language. Someone who signs in as another
/// user in a second tab doesn't send the first tab's report under the new name.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct SignedQuery {
    pub locale: String,
    user: String,
    signature: String,
}

impl SignedQuery {
    pub fn new(keys: &Encrypter, locale: &str, user_id: &str) -> Self {
        let user = hex::encode(&user_mac(keys.key(), user_id).finalize().into_bytes()[..8]);
        let signature = hex::encode(page_mac(keys.key(), locale, &user).finalize().into_bytes());

        Self {
            locale: locale.to_owned(),
            user,
            signature,
        }
    }

    /// The signed query of an address, or `None` when it has none of its values. A query that was
    /// changed or cut is refused.
    pub fn of(uri: &Uri, keys: &Encrypter) -> laravel::Result<Option<Self>> {
        let Ok(Query(pairs)) = Query::<Vec<(String, String)>>::try_from_uri(uri) else {
            return Ok(None);
        };
        let [locale, user, signature] = NAMES.map(|wanted| {
            let values = pairs
                .iter()
                .filter(|(name, _)| name.split('[').next() == Some(wanted));

            values.collect::<Vec<_>>()
        });
        if locale.is_empty() && user.is_empty() && signature.is_empty() {
            return Ok(None);
        }

        if let ([(locale_name, locale)], [(user_name, user)], [(signature_name, signature)]) =
            (&locale[..], &user[..], &signature[..])
            && [locale_name, user_name, signature_name] == NAMES
        {
            let query = Self {
                locale: locale.clone(),
                user: user.clone(),
                signature: signature.clone(),
            };
            if locale::is_locale(locale) && query.is_genuine(keys) {
                return Ok(Some(query));
            }
        }

        Err(laravel::abort(403))
    }

    pub fn is_for(&self, keys: &Encrypter, user_id: &str) -> bool {
        let mut digest = [0; 8];

        hex::decode_to_slice(&self.user, &mut digest).is_ok()
            && keys.keys().any(|key| {
                user_mac(key, user_id)
                    .verify_truncated_left(&digest)
                    .is_ok()
            })
    }

    pub fn pairs(&self) -> [(&'static str, &str); 3] {
        let [locale, user, signature] = NAMES;

        [
            (locale, &self.locale),
            (user, &self.user),
            (signature, &self.signature),
        ]
    }

    fn is_genuine(&self, keys: &Encrypter) -> bool {
        hex::decode(&self.signature).is_ok_and(|signature| {
            keys.keys().any(|key| {
                page_mac(key, &self.locale, &self.user)
                    .verify_slice(&signature)
                    .is_ok()
            })
        })
    }
}

fn page_mac(key: &[u8], locale: &str, user: &str) -> Hmac<Sha256> {
    mac(key, &["feedback-board.page", locale, user])
}

fn user_mac(key: &[u8], user_id: &str) -> Hmac<Sha256> {
    mac(key, &["feedback-board.user", user_id])
}

fn mac(key: &[u8], parts: &[&str]) -> Hmac<Sha256> {
    let mac = Hmac::<Sha256>::new_from_slice(key).expect("HMAC takes a key of any length");

    mac.chain_update(parts.join("|"))
}

#[cfg(test)]
mod tests {
    use laravel::config::Config;

    use super::*;

    const OLD_KEY: &str = "an old key of thirty-two bytes!!";
    const NEW_KEY: &str = "the new key of thirty-two bytes!";

    fn keys(current: &str, previous: &[&str]) -> Encrypter {
        let mut app = Config::default().app;
        app.key = Some(current.to_owned());
        app.previous_keys = previous.iter().map(|&key| key.to_owned()).collect();

        Encrypter::from_config(&app).unwrap()
    }

    fn uri(query: &str) -> Uri {
        format!("/feedback-board/api/v1/reports?{query}")
            .parse()
            .unwrap()
    }

    fn text(query: &SignedQuery) -> String {
        query
            .pairs()
            .map(|(name, value)| format!("{name}={value}"))
            .join("&")
    }

    #[test]
    fn a_page_says_its_language_and_its_user() {
        let keys = keys(NEW_KEY, &[]);
        let query = SignedQuery::new(&keys, "sr@latin", "7");

        let read = SignedQuery::of(&uri(&text(&query)), &keys)
            .unwrap()
            .unwrap();
        assert_eq!(read, query);
        assert_eq!(read.locale, "sr@latin");
        assert!(read.is_for(&keys, "7"));
        assert!(!read.is_for(&keys, "8"));
    }

    #[test]
    fn the_user_is_a_digest_that_says_nothing_without_the_key() {
        let query = SignedQuery::new(&keys(NEW_KEY, &[]), "en", "7");

        assert_eq!(query.user.len(), 16);
        assert_eq!(
            query.user,
            SignedQuery::new(&keys(NEW_KEY, &[]), "ar", "7").user
        );
        assert_ne!(
            query.user,
            SignedQuery::new(&keys(NEW_KEY, &[]), "en", "8").user
        );
        assert_ne!(
            query.user,
            SignedQuery::new(&keys(OLD_KEY, &[]), "en", "7").user
        );
    }

    #[test]
    fn a_changed_or_cut_query_is_refused() {
        let keys = keys(NEW_KEY, &[]);
        let [en, ar, other] = [("en", "7"), ("ar", "7"), ("en", "8")]
            .map(|(locale, user)| SignedQuery::new(&keys, locale, user));
        let (user, signature) = (&en.user, &en.signature);
        let malformed = SignedQuery::new(&keys, "../ar", "7");

        for query in [
            format!("locale=ar&user={user}&signature={signature}"),
            format!("locale=en&user={}&signature={signature}", other.user),
            format!("locale=en&user={user}&signature={}", ar.signature),
            format!("locale=en&user={user}&signature={}", "0".repeat(64)),
            format!("locale=en&user={user}&signature="),
            format!("locale=en&user={user}"),
            format!("locale=en&signature={signature}"),
            format!("user={user}&signature={signature}"),
            "locale=ar".to_owned(),
            format!("user={user}"),
            format!("locale[]=en&user={user}&signature={signature}"),
            format!("locale=en&user[]={user}&signature={signature}"),
            format!("{}&locale=ar", text(&en)),
            text(&malformed),
        ] {
            let error = SignedQuery::of(&uri(&query), &keys).unwrap_err();
            assert_eq!(error.status(), 403, "{query}");
        }
    }

    #[test]
    fn an_address_without_these_values_is_not_a_signed_one() {
        let keys = keys(NEW_KEY, &[]);

        for query in ["", "lang=ar", "retry=1&page=2", "locales=en"] {
            assert_eq!(
                SignedQuery::of(&uri(query), &keys).unwrap(),
                None,
                "{query}"
            );
        }
    }

    #[test]
    fn a_page_outlives_a_change_of_the_key() {
        let query = SignedQuery::new(&keys(OLD_KEY, &[]), "ar", "7");
        let rotated = keys(NEW_KEY, &[OLD_KEY]);

        let read = SignedQuery::of(&uri(&text(&query)), &rotated)
            .unwrap()
            .unwrap();
        assert!(read.is_for(&rotated, "7"));
        assert!(!read.is_for(&rotated, "8"));
        assert!(SignedQuery::of(&uri(&text(&query)), &keys(NEW_KEY, &[])).is_err());
    }
}

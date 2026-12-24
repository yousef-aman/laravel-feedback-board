use std::collections::HashMap;
use std::sync::{Arc, LazyLock, Mutex, PoisonError};

use laravel::ErrorContext;
use laravel::embed::Embedded;
use laravel::lang;
use serde_json::{Map, Value};

use crate::locale;

/// The English file, which every list of texts takes its shape from.
static ENGLISH: LazyLock<Value> =
    LazyLock::new(|| read(&laravel::embed!("lang"), "en").unwrap_or_default());

/// The package's words in every language, under the application's own ones.
pub struct Texts {
    application: Option<Embedded>,
    fallback: String,
    languages: Loaded<Language>,
    relative_times: Loaded<Value>,
}

/// The texts of a language by their dotted names, such as `form.title`.
type Language = HashMap<String, String>;

impl Texts {
    pub fn new(application: Option<Embedded>, fallback: impl Into<String>) -> Self {
        Self {
            application,
            fallback: fallback.into(),
            languages: Loaded::default(),
            relative_times: Loaded::default(),
        }
    }

    /// The words in the language of the request.
    pub fn current(&self) -> Words {
        self.words(&lang::locale())
    }

    /// The words of a locale. A text that it doesn't have is looked up in the locale without its
    /// region, then in the application's fallback language, then in English.
    pub fn words(&self, locale: &str) -> Words {
        let mut names: Vec<String> = Vec::new();
        for name in [locale, &self.fallback, "en"]
            .into_iter()
            .flat_map(locale::file_names)
        {
            if !names.contains(&name) {
                names.push(name);
            }
        }

        Words(
            names
                .iter()
                .filter_map(|name| self.language(name))
                .collect(),
        )
    }

    /// The words for relative times, such as "5 minutes ago", in the closest language that has them.
    pub fn relative_times(&self, locale: &str) -> Option<Arc<Value>> {
        let tables = laravel::embed!("time");

        locale::file_names(locale).iter().find_map(|name| {
            self.relative_times
                .get_or_load(name, || read(&tables, name))
        })
    }

    fn language(&self, name: &str) -> Option<Arc<Language>> {
        self.languages.get_or_load(name, || {
            let mut language = Language::new();
            for files in [Some(laravel::embed!("lang")), self.application]
                .into_iter()
                .flatten()
            {
                flatten("", read(&files, name).unwrap_or_default(), &mut language);
            }

            (!language.is_empty()).then_some(language)
        })
    }
}

/// The words of one language, and of the languages it falls back to.
#[derive(Clone)]
pub struct Words(Vec<Arc<Language>>);

impl Words {
    pub fn get(&self, name: &str) -> &str {
        self.0
            .iter()
            .find_map(|language| language.get(name))
            .map_or("", String::as_str)
    }

    /// A text with these values for its placeholders. A placeholder without a value stays.
    pub fn fill(&self, name: &str, values: &[(&str, &str)]) -> String {
        let mut filled = String::new();
        let mut rest = self.get(name);

        while let Some((before, after)) = rest.split_once(':') {
            filled.push_str(before);
            if let Some((placeholder, value)) = values
                .iter()
                .find(|(placeholder, _)| after.starts_with(placeholder))
            {
                filled.push_str(value);
                rest = &after[placeholder.len()..];
            } else {
                filled.push(':');
                rest = after;
            }
        }

        filled + rest
    }

    /// The texts with these names, and all the texts of the groups with these names, nested as in
    /// a language file.
    pub fn tree(&self, names: &[&str], except: &[&str]) -> Map<String, Value> {
        let is_wanted = |text: &str| {
            names
                .iter()
                .filter_map(|name| text.strip_prefix(name))
                .any(|rest| rest.is_empty() || rest.starts_with('.'))
                && !except.contains(&text)
        };

        self.pick("", &ENGLISH, &is_wanted)
    }

    fn pick(
        &self,
        prefix: &str,
        english: &Value,
        is_wanted: &dyn Fn(&str) -> bool,
    ) -> Map<String, Value> {
        let entries = english
            .as_object()
            .into_iter()
            .flatten()
            .filter_map(|(key, value)| {
                let name = join(prefix, key);
                let value = if value.is_object() {
                    let group = self.pick(&name, value, is_wanted);
                    (!group.is_empty()).then_some(Value::Object(group))
                } else {
                    is_wanted(&name).then(|| Value::from(self.get(&name)))
                };

                Some((key.clone(), value?))
            });

        entries.collect()
    }
}

/// Files that are read the first time they are needed, and kept.
struct Loaded<T>(Mutex<HashMap<String, Arc<T>>>);

impl<T> Default for Loaded<T> {
    fn default() -> Self {
        Self(Mutex::default())
    }
}

impl<T> Loaded<T> {
    /// A name without a file isn't kept, because a request can ask for any name.
    fn get_or_load(&self, name: &str, load: impl FnOnce() -> Option<T>) -> Option<Arc<T>> {
        let mut files = self.0.lock().unwrap_or_else(PoisonError::into_inner);
        if let Some(file) = files.get(name) {
            return Some(Arc::clone(file));
        }

        let file = Arc::new(load()?);
        files.insert(name.to_owned(), Arc::clone(&file));

        Some(file)
    }
}

fn read(files: &Embedded, name: &str) -> Option<Value> {
    let file = format!("{name}.json");

    serde_json::from_slice(files.get(&file)?)
        .with_context(|| format!("the feedback board can't read the texts in `{file}`"))
        .map_err(laravel::report)
        .ok()
}

fn flatten(prefix: &str, texts: Value, language: &mut Language) {
    match texts {
        Value::Object(group) => {
            for (name, texts) in group {
                flatten(&join(prefix, &name), texts, language);
            }
        }
        Value::String(text) => {
            language.insert(prefix.to_owned(), text);
        }
        _ => {}
    }
}

fn join(prefix: &str, name: &str) -> String {
    if prefix.is_empty() {
        name.to_owned()
    } else {
        format!("{prefix}.{name}")
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn texts(fallback: &str) -> Texts {
        Texts::new(Some(laravel::embed!("tests/fixtures/lang")), fallback)
    }

    #[test]
    fn a_text_comes_from_the_closest_language_that_has_it() {
        let texts = texts("fr");

        for (locale, close) in [
            ("ar", "إغلاق"),
            ("ar_SA", "إغلاق"),
            ("pt-br", "Fechar"),
            ("zh_Hant_TW", "關閉"),
            ("eo", "Fermer"),
            ("../../ar", "Fermer"),
        ] {
            assert_eq!(texts.words(locale).get("close"), close, "{locale}");
        }
        assert_eq!(
            super::Texts::new(None, "eo").words("eo").get("close"),
            "Close"
        );
    }

    #[test]
    fn the_applications_own_texts_win_one_by_one() {
        let words = texts("en").words("eo");

        assert_eq!(words.get("reports.subheading"), "Viaj raportoj");
        assert_eq!(words.get("reports.filter_label"), "Filter reports");
        assert_eq!(texts("en").words("ar").get("launcher"), "أخبرنا بالمشكلة");
    }

    #[test]
    fn placeholders_are_filled_once_and_the_others_stay() {
        let words = texts("en").words("en");

        assert_eq!(
            words.fill("form.file_too_large", &[("size", "10"), ("name", ":size")]),
            words
                .get("form.file_too_large")
                .replace(":size", "10")
                .replace(":name", ":size")
        );
        assert_eq!(words.fill("form.remove_file", &[]), "Remove :name");
    }

    #[test]
    fn a_tree_has_the_shape_of_the_english_file() {
        let tree = texts("en").words("eo").tree(
            &["close", "reports", "form.cancel"],
            &["reports.filter_label"],
        );

        assert_eq!(
            tree.keys().collect::<Vec<_>>(),
            ["close", "form", "reports"]
        );
        assert_eq!(tree["form"], serde_json::json!({ "cancel": "Cancel" }));
        assert_eq!(tree["reports"]["subheading"], "Viaj raportoj");
        assert!(tree["reports"].get("filter_label").is_none());
    }

    #[test]
    fn relative_times_come_from_the_closest_language() {
        let texts = texts("en");
        let table = |locale: &str| texts.relative_times(locale);

        assert_eq!(table("ar_SA"), table("ar"));
        assert_ne!(table("sr_RS"), table("sr"));
        assert_eq!(table("sr@latin"), table("sr"));
        assert_eq!(table("zh_Hant_TW"), table("zh_TW"));
        assert!(table("eo").is_none());
    }

    #[test]
    fn a_language_is_read_once() {
        let texts = texts("en");

        assert!(Arc::ptr_eq(
            &texts.words("ar").0[0],
            &texts.words("ar-SA").0[0]
        ));
        texts.words("no_such_language");
        assert_eq!(texts.languages.0.lock().unwrap().len(), 2);
    }
}

/// Names that stand for another one: Serbian and Chinese are written in two scripts.
const ALIASES: [(&str, &str); 5] = [
    ("sr", "sr_Latn"),
    ("sr_RS", "sr_Cyrl"),
    ("zh", "zh_CN"),
    ("zh_Hant", "zh_TW"),
    ("zh_MO", "zh_HK"),
];

/// Whether a request may choose this locale.
pub fn is_locale(name: &str) -> bool {
    (1..=35).contains(&name.len())
        && name
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'_' | b'@' | b'-'))
}

/// A locale as a BCP 47 tag: `pt_BR` is `pt-BR`, and `sr_RS@latin` is `sr-Latn-RS`.
pub fn tag(locale: &str) -> String {
    let locale = locale.replace('_', "-");
    let mut parts = locale.split('@');
    let tag = parts.next().unwrap_or_default();
    let script = match parts.next().map(str::to_lowercase).as_deref() {
        Some("latin") => "Latn",
        Some("cyrillic") => "Cyrl",
        _ => return tag.to_owned(),
    };

    match tag.split_once('-') {
        Some((language, rest)) => format!("{language}-{script}-{rest}"),
        None => format!("{tag}-{script}"),
    }
}

/// The names of the files to look in for a locale, the closest first: `pt_BR` and `pt` for `pt-br`.
pub fn file_names(locale: &str) -> Vec<String> {
    let tag = tag(locale);
    let parts: Vec<String> = tag
        .split('-')
        .take(4)
        .enumerate()
        .map(|(index, part)| cased(index, part))
        .collect();

    (1..=parts.len())
        .rev()
        .flat_map(|length| {
            let name = parts[..length].join("_");
            let alias = ALIASES.iter().find(|(from, _)| *from == name);

            [Some(name), alias.map(|(_, to)| (*to).to_owned())]
        })
        .flatten()
        .collect()
}

/// A part of a tag in its usual case: `zh`, `Hant`, `TW`.
fn cased(index: usize, part: &str) -> String {
    let part = part.to_ascii_lowercase();

    match part.split_at_checked(1) {
        _ if index == 0 => part,
        Some((first, rest)) if part.len() == 4 => first.to_ascii_uppercase() + rest,
        _ => part.to_ascii_uppercase(),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn locales_become_tags_that_browsers_read() {
        for (locale, expected) in [
            ("en", "en"),
            ("pt_BR", "pt-BR"),
            ("zh_Hant_TW", "zh-Hant-TW"),
            ("sr@latin", "sr-Latn"),
            ("sr_RS@cyrillic", "sr-Cyrl-RS"),
            ("ca_ES@euro", "ca-ES"),
        ] {
            assert_eq!(tag(locale), expected, "{locale}");
        }
    }

    #[test]
    fn a_file_is_looked_for_under_the_closest_names_first() {
        for (locale, expected) in [
            ("ar", &["ar"][..]),
            ("PT-br", &["pt_BR", "pt"]),
            ("sr", &["sr", "sr_Latn"]),
            ("sr_RS", &["sr_RS", "sr_Cyrl", "sr", "sr_Latn"]),
            ("sr_RS@latin", &["sr_Latn_RS", "sr_Latn", "sr", "sr_Latn"]),
            (
                "zh_hant_tw",
                &["zh_Hant_TW", "zh_Hant", "zh_TW", "zh", "zh_CN"],
            ),
            ("x-عر", &["x_عر", "x"]),
        ] {
            assert_eq!(file_names(locale), expected, "{locale}");
        }
    }

    #[test]
    fn a_locale_from_a_request_is_only_a_name() {
        for name in ["ar", "pt_BR", "sr@latin", "zh-Hant-TW"] {
            assert!(is_locale(name), "{name}");
        }
        for name in ["", "../../ar", "ar.json", "a r", "عربي", &"a".repeat(36)] {
            assert!(!is_locale(name), "{name}");
        }
    }
}

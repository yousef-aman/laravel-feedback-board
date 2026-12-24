use std::sync::LazyLock;

use laravel::axum::http::Uri;
use regex::Regex;
use unicode_normalization::UnicodeNormalization;

// Persian, Hindi, Khmer and many emoji are written with these. No other invisible character is.
const JOINERS: [char; 3] = ['\u{200B}', '\u{200C}', '\u{200D}'];

const AROUND_WORDS: &str = "[]()<>{}\"'`|,;!?،؛؟«»“”";
const AFTER_AN_ADDRESS: &str = ".,:;!?)]}>\"'`*_~»”،؛؟";
const AT_THE_EDGE: &str = ".:*_~-/\\";

static INVISIBLE: LazyLock<Regex> = LazyLock::new(|| pattern(r"\p{Cf}"));
static ADDRESS: LazyLock<Regex> = LazyLock::new(|| pattern(r"(?i)[a-z][a-z0-9+.\-]*://\S*"));
static SCHEME: LazyLock<Regex> = LazyLock::new(|| {
    pattern(
        r"(?i)(?:^|[^\p{L}\p{N}])(?:javascript|data|vbscript|file|tel|sms|mailto|callto|intent|whatsapp|tg|skype):\S",
    )
});
static HOST: LazyLock<Regex> = LazyLock::new(|| {
    pattern(concat!(
        r"(?i)^www\.",
        r"|@[\p{L}\p{N}\-]+\.[\p{L}\p{N}]",
        r"|^[0-9]{1,3}(\.[0-9]{1,3}){3}(/.*)?$",
        r"|^[\p{L}\p{N}\p{M}\-]+(\.[\p{L}\p{N}\p{M}\-]+)*\.([\p{L}\p{M}]{2,}|xn--[a-z0-9\-]+)(/.*)?$",
    ))
});

fn pattern(text: &str) -> Regex {
    Regex::new(text).expect("the patterns are constants, and the tests use each of them")
}

// PostgreSQL can't store a NUL.
pub fn clean(text: &str) -> String {
    text.replace("\r\n", "\n")
        .replace('\r', "\n")
        .replace('\0', "")
        .trim()
        .to_owned()
}

// An agent has read what users wrote, so its reply must not lead anybody out of the application.
pub fn problem(text: &str, longest: usize, application: &str) -> Option<String> {
    let visible = text.replace(JOINERS, "");
    if visible.trim().is_empty() {
        return Some("The reply is empty.".to_owned());
    }
    if text.chars().count() > longest {
        return Some(format!(
            "The reply is too long: at most {longest} characters."
        ));
    }
    if INVISIBLE.is_match(&visible) {
        return Some(
            "The reply must be plain text without direction control characters.".to_owned(),
        );
    }

    let application = application.parse::<Uri>().ok();
    let host = application.as_ref().and_then(Uri::host).unwrap_or_default();
    // A joiner can hide an address, or make another host look like the application's.
    let leads_out = [text, &visible]
        .into_iter()
        .any(|text| leads_out(&normal(text), host));

    leads_out.then(|| "The reply must not contain links or addresses outside this app.".to_owned())
}

fn normal(text: &str) -> String {
    text.nfkc()
        .map(|character| match character {
            '\u{3002}' | '\u{FF61}' | '\u{06D4}' => '.',
            character => character,
        })
        .collect()
}

fn leads_out(text: &str, host: &str) -> bool {
    text.split_whitespace().any(|word| {
        let is_outside = ADDRESS
            .find_iter(word)
            .any(|address| !is_of_the_application(address.as_str(), host));

        is_outside
            || ADDRESS
                .replace_all(word, " ")
                .split(|character: char| {
                    character.is_whitespace() || AROUND_WORDS.contains(character)
                })
                .any(is_an_address)
    })
}

fn is_of_the_application(address: &str, host: &str) -> bool {
    let address = address.trim_end_matches(|character| AFTER_AN_ADDRESS.contains(character));
    let Some((scheme, rest)) = address.split_once("://") else {
        return false;
    };
    let site = rest.split(['/', '?', '#']).next().unwrap_or_default();

    !host.is_empty() && scheme.eq_ignore_ascii_case("https") && site.eq_ignore_ascii_case(host)
}

fn is_an_address(piece: &str) -> bool {
    // "Note:evil.com" has its address after the colon.
    SCHEME.is_match(piece)
        || piece.split(':').any(|part| {
            HOST.is_match(part.trim_matches(|character| AT_THE_EDGE.contains(character)))
        })
}

#[cfg(test)]
mod tests {
    use super::*;

    const OUTSIDE: &str = "The reply must not contain links or addresses outside this app.";
    const DIRECTION: &str = "The reply must be plain text without direction control characters.";

    fn problem(text: &str) -> Option<String> {
        super::problem(text, 2000, "https://shop.test")
    }

    #[test]
    fn a_reply_has_no_address_outside_the_application() {
        for text in [
            "Open http://evil.test now",
            "See https://evil.test/x",
            "HTTPS://EVIL.TEST",
            "go to www.evil.test",
            "visit evil.test/path",
            "visit evil.com",
            "[here](https://evil.test)",
            "mailto:a@b.co",
            "write to a@b.co",
            "See https://evil.test.",
            "See (https://evil.test)",
            "https://shop.test:8443/x",
            "https://admin.shop.test/x",
            "https://shop.test.evil.test/x",
            "http://shop.test/orders",
            "ftp://shop.test/file",
            "VISIT EVIL.COM",
            "Note:evil.com",
            "see <evil.test>",
            "x=https://evil.test",
            "https://user@shop.test/x",
            "https://shop.test\\@evil.test/x",
            "//evil.test/x",
            "see \"evil.test\", ok",
            "زوروا evil.test،",
            "see config.json",
            "Done.Then retry",
            "تم.جرب",
            "evil.Com",
            "Evil.Com/x",
            "пример.рф",
            "مثال.السعودية",
            "xn--e1afmkfd.xn--p1ai",
            "evil\u{3002}com",
            "evil\u{FF0E}com",
            "evil\u{FF61}com",
            "evil\u{06D4}com",
            "1.2.3.4",
            "1.2.3.4/x",
            "1.2.3.4:8080",
            "http://[::1]/x",
            "javascript:alert(1)",
            "data:text/html,x",
            "tel:+966500000000",
            "sms:123",
            "JavaScript:alert(1)",
            "https\u{FF1A}//evil.test",
            "evil\u{200B}.com",
            "evil.\u{200B}com",
            "evil.\u{200C}com",
            "evil.\u{200D}com",
            "evil.c\u{200C}om",
            "w\u{200C}ww.evil",
            "a@\u{200D}b.co",
            "https:/\u{200B}/evil.test",
            "https://shop\u{200C}.test/orders",
            "java\u{200C}script:alert(1)",
        ] {
            assert_eq!(problem(text).as_deref(), Some(OUTSIDE), "{text}");
        }
    }

    #[test]
    fn ordinary_words_are_no_address() {
        for text in [
            "The save button is fixed. Try it now.",
            "تم إصلاح زر الحفظ. جرّب الآن.",
            "Fixed in v1.2",
            "Files up to 10.5 MB work",
            "e.g. this one",
            "Open https://shop.test/orders and try again.",
            "Open (https://shop.test/orders).",
            "Line one\nLine two",
            "تم الإصلاح،جرّب الآن؟",
            "Cost is 3.50, not 4.00",
            "i.e. fixed",
            "Fixed in v1.2.3",
            "Version 2.0.1 is out",
            "Costs 3.50",
            "see item 3.2.1.",
            "U.S.A",
            "a.m.",
            "Note: done",
            "Time:10:30",
            "تم إصلاح الزر. جرّب الآن، وإذا بقيت المشكلة أخبرنا؟",
            "مشکل حل شد و فاکتور درست نمایش داده می\u{200C}شود. نسخهٔ 1.2 را امتحان کنید.",
            "समस्या ठीक हो गई है। पक्\u{200D}का देख लें।",
            "បញ្ហា\u{200B}ត្រូវ\u{200B}បាន\u{200B}ដោះស្រាយ។",
            "Fixed \u{1F468}\u{200D}\u{1F4BB}",
            "صفحه را باز می\u{200C}کنید: https://shop.test/orders",
        ] {
            assert_eq!(problem(text), None, "{text}");
        }
        assert_eq!(
            super::problem("https://shop.test/x", 2000, "").as_deref(),
            Some(OUTSIDE)
        );
    }

    #[test]
    fn nothing_in_a_reply_is_invisible() {
        for character in [
            '\u{202E}', '\u{202A}', '\u{2066}', '\u{2069}', '\u{200F}', '\u{00AD}', '\u{2060}',
            '\u{FEFF}',
        ] {
            let text = format!("fixed {character}moc.live");
            assert_eq!(problem(&text).as_deref(), Some(DIRECTION), "{text:?}");
        }
        for text in ["evil\u{00AD}.com", "evil\u{200C}.\u{2060}com"] {
            assert_eq!(problem(text).as_deref(), Some(DIRECTION), "{text:?}");
        }
    }

    #[test]
    fn a_reply_has_something_to_read_and_an_end() {
        for text in ["", "  \n ", "\u{200C} \u{200B}"] {
            assert_eq!(problem(text).as_deref(), Some("The reply is empty."));
        }
        assert_eq!(problem(&"ب".repeat(2000)), None);
        assert_eq!(
            problem(&"ب".repeat(2001)).as_deref(),
            Some("The reply is too long: at most 2000 characters.")
        );
        assert_eq!(clean("  a\r\nb\rc\0 \n"), "a\nb\nc");
    }
}

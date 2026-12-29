use std::{collections::HashMap, sync::LazyLock};

use regex::Regex;

const OPENING: &str = concat!(
    r"<[A-Za-z][A-Za-z0-9-]*",
    r#"(?:\s+[A-Za-z_:][A-Za-z0-9:._-]*(?:\s*=\s*(?:[^"'=<>`\x00-\x20]+|'[^']*'|"[^"]*"))?)*"#,
    r"\s*/?>",
);
const CLOSING: &str = r"</[A-Za-z][A-Za-z0-9-]*\s*>";
const NAMES_OF_BLOCKS: &str = concat!(
    "address|article|aside|base|basefont|blockquote|body|caption|center|col|colgroup|dd|details|",
    "dialog|dir|div|dl|dt|fieldset|figcaption|figure|footer|form|frame|frameset|h[1-6]|head|",
    "header|hr|html|iframe|legend|li|link|main|menu|menuitem|nav|noframes|ol|optgroup|option|p|",
    "param|section|source|summary|table|tbody|td|tfoot|th|thead|title|tr|track|ul",
);

static TAG: LazyLock<Regex> = LazyLock::new(|| {
    pattern(&format!(
        r"^(?:{OPENING}|{CLOSING}|<!-->|<!--->|<!--(?s:.*?)-->|<\?(?s:.*?)\?>|<![A-Za-z]+[^>]*>|<!\[CDATA\[(?s:.*?)\]\]>)"
    ))
});

// How a block of HTML begins, and what ends it. The last two go on until a blank line.
static BLOCKS: LazyLock<[(Regex, Option<Regex>); 7]> = LazyLock::new(|| {
    [
        (
            pattern(r"(?i)^<(?:script|pre|textarea|style)(?:\s|>|$)"),
            Some(pattern(r"(?i)</(?:script|pre|textarea|style)>")),
        ),
        (pattern("^<!--"), Some(pattern("-->"))),
        (pattern(r"^<\?"), Some(pattern(r"\?>"))),
        (pattern("(?i)^<![A-Z]"), Some(pattern(">"))),
        (pattern(r"(?i)^<!\[CDATA\["), Some(pattern(r"\]\]>"))),
        (
            pattern(&format!(r"(?i)^</?(?:{NAMES_OF_BLOCKS})(?:\s|/?>|$)")),
            None,
        ),
        (pattern(&format!(r"^(?:{OPENING}|{CLOSING})\s*$")), None),
    ]
});

static ENTITIES: LazyLock<HashMap<&str, String>> = LazyLock::new(|| {
    include_str!("entities.txt")
        .lines()
        .filter_map(|line| line.split_once(' '))
        .map(|(name, codes)| (name, codes.split(' ').filter_map(from_hex).collect()))
        .collect()
});

fn pattern(text: &str) -> Regex {
    Regex::new(text).expect("the patterns are constants, and the tests use each of them")
}

fn from_hex(code: &str) -> Option<char> {
    char::from_u32(u32::from_str_radix(code, 16).ok()?)
}

pub fn tag(text: &str) -> Option<&str> {
    TAG.find(text).map(|tag| tag.as_str())
}

pub struct HtmlBlock {
    end: Option<&'static Regex>,
}

impl HtmlBlock {
    pub fn at(line: &str, inside_a_text: bool) -> Option<Self> {
        let (index, (_, end)) = BLOCKS
            .iter()
            .enumerate()
            .find(|(_, (start, _))| start.is_match(line))?;
        let any_tag = index == BLOCKS.len() - 1;

        (!any_tag || !inside_a_text).then_some(Self { end: end.as_ref() })
    }

    pub fn ends_with(&self, line: &str) -> bool {
        self.end.is_some_and(|end| end.is_match(line))
    }

    pub fn ends_with_a_blank_line(&self) -> bool {
        self.end.is_none()
    }
}

// The characters of the entity that the text begins with, and the length of the entity.
pub fn entity(text: &str) -> Option<(String, usize)> {
    let name = text.strip_prefix('&')?;
    let name = &name[..name.find(';').filter(|end| *end <= 32)?];

    let characters = match name.strip_prefix('#') {
        Some(number) => character(number)?.to_string(),
        None => ENTITIES.get(name)?.clone(),
    };

    Some((characters, name.len() + 2))
}

fn character(number: &str) -> Option<char> {
    let (digits, radix, longest) = match number.strip_prefix(['x', 'X']) {
        Some(digits) => (digits, 16, 6),
        None => (number, 10, 7),
    };
    if digits.is_empty() || digits.len() > longest || !digits.chars().all(|c| c.is_digit(radix)) {
        return None;
    }

    let code = u32::from_str_radix(digits, radix).ok()?;

    Some(
        char::from_u32(code)
            .filter(|_| (1..=0x2FFFF).contains(&code))
            .unwrap_or(char::REPLACEMENT_CHARACTER),
    )
}

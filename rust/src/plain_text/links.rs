use std::{collections::HashMap, fmt::Write};

use super::html::entity;

const LONGEST_LABEL: usize = 999;
const DEEPEST_PARENTHESES: usize = 32;
// All the addresses that references may add to a text, unless the text itself is longer.
const LARGEST_EXPANSION: usize = 100_000;

pub struct References {
    addresses: HashMap<String, String>,
    left: usize,
}

impl References {
    pub fn new(length_of_text: usize) -> Self {
        Self {
            addresses: HashMap::new(),
            left: length_of_text.max(LARGEST_EXPANSION),
        }
    }

    pub fn address(&mut self, label: &str) -> Option<String> {
        let address = self.addresses.get(&normalized(label))?;
        self.left = self.left.checked_sub(address.len())?;

        Some(address.clone())
    }

    // Takes the definitions that a paragraph begins with, and gives the rest of it.
    pub fn take<'a>(&mut self, mut paragraph: &'a str) -> &'a str {
        while let Some((label, address, rest)) = definition(paragraph) {
            self.addresses.entry(normalized(label)).or_insert(address);
            paragraph = rest;
        }

        paragraph
    }
}

pub fn without_definitions(mut paragraph: &str) -> &str {
    while let Some((_, _, rest)) = definition(paragraph) {
        paragraph = rest;
    }

    paragraph
}

fn normalized(label: &str) -> String {
    label
        .split_ascii_whitespace()
        .collect::<Vec<_>>()
        .join(" ")
        .to_lowercase()
}

fn definition(paragraph: &str) -> Option<(&str, String, &str)> {
    let (name, rest) = label(paragraph)?;
    if name.trim_ascii().is_empty() {
        return None;
    }

    let rest = after_blanks(rest.strip_prefix(':')?);
    let (address, rest) = destination(rest)?;

    if let Some(titled) = after_title(rest)
        && let Some(rest) = after_line(titled)
    {
        return Some((name, address, rest));
    }

    Some((name, address, after_line(rest)?))
}

// The text after a line that has nothing more to say.
fn after_line(text: &str) -> Option<&str> {
    let text = text.trim_start_matches([' ', '\t']);

    if text.is_empty() {
        Some(text)
    } else {
        text.strip_prefix('\n')
    }
}

fn after_blanks(text: &str) -> &str {
    text.trim_start_matches([' ', '\t', '\n'])
}

fn after_title(text: &str) -> Option<&str> {
    let title = after_blanks(text);
    if title.len() == text.len() {
        return None;
    }

    let end = match title.chars().next()? {
        '(' => ')',
        quote @ ('"' | '\'') => quote,
        _ => return None,
    };

    let mut characters = title.char_indices().skip(1);
    while let Some((at, character)) = characters.next() {
        match character {
            '\\' => _ = characters.next(),
            _ if character == end => return Some(&title[at + 1..]),
            '(' if end == ')' => return None,
            _ => {}
        }
    }

    None
}

// `[label]`, and what comes after it.
pub fn label(text: &str) -> Option<(&str, &str)> {
    let inside = text.strip_prefix('[')?;

    let mut characters = inside.char_indices();
    for _ in 0..=LONGEST_LABEL {
        match characters.next()? {
            (_, '\\') => _ = characters.next(),
            (_, '[') => return None,
            (at, ']') => return Some((&inside[..at], &inside[at + 1..])),
            _ => {}
        }
    }

    None
}

// `(address "title")`, and what comes after it.
pub fn target(text: &str) -> Option<(String, &str)> {
    let (address, rest) = destination(after_blanks(text.strip_prefix('(')?))?;
    let rest = after_title(rest).unwrap_or(rest);

    Some((address, after_blanks(rest).strip_prefix(')')?))
}

fn destination(text: &str) -> Option<(String, &str)> {
    let (address, rest) = match text.strip_prefix('<') {
        Some(inside) => in_brackets(inside)?,
        None => bare(text)?,
    };

    Some((encoded(&unescaped(address)), rest))
}

fn in_brackets(text: &str) -> Option<(&str, &str)> {
    let mut characters = text.char_indices();
    while let Some((at, character)) = characters.next() {
        match character {
            '\\' => _ = characters.next(),
            '<' | '\n' => return None,
            '>' => return Some((&text[..at], &text[at + 1..])),
            _ => {}
        }
    }

    None
}

fn bare(text: &str) -> Option<(&str, &str)> {
    let mut open = 0;
    let mut end = text.len();
    let mut characters = text.char_indices().peekable();

    while let Some((at, character)) = characters.next() {
        match character {
            '\\' => _ = characters.next_if(|(_, next)| next.is_ascii_punctuation()),
            '(' if open == DEEPEST_PARENTHESES => return None,
            '(' => open += 1,
            ')' if open > 0 => open -= 1,
            ')' | ' ' | '\t'..='\r' => {
                end = at;
                break;
            }
            _ => {}
        }
    }

    let empty = end == 0 && !text.starts_with(')');

    (open == 0 && !empty).then(|| text.split_at(end))
}

fn unescaped(text: &str) -> String {
    let mut plain = String::with_capacity(text.len());
    let mut rest = text;

    while let Some(character) = rest.chars().next() {
        rest = if let Some(next) = escaped(rest) {
            plain.push(next);
            &rest[2..]
        } else if let Some((characters, length)) = entity(rest) {
            plain.push_str(&characters);
            &rest[length..]
        } else {
            plain.push(character);
            &rest[character.len_utf8()..]
        };
    }

    plain
}

// The character that a backslash at the beginning of the text takes the meaning from.
pub fn escaped(text: &str) -> Option<char> {
    text.strip_prefix('\\')?
        .chars()
        .next()
        .filter(char::is_ascii_punctuation)
}

// As a browser sends it. What is encoded already stays as it is.
pub fn encoded(address: &str) -> String {
    let mut encoded = String::with_capacity(address.len());

    for (at, byte) in address.bytes().enumerate() {
        let kept = match byte {
            b'%' => address
                .as_bytes()
                .get(at + 1..at + 3)
                .is_some_and(|code| code.iter().all(u8::is_ascii_hexdigit)),
            _ => byte.is_ascii_alphanumeric() || b"!#$&'()*+,-./:;=?@_~".contains(&byte),
        };
        if kept {
            encoded.push(char::from(byte));
        } else {
            write!(encoded, "%{byte:02X}").expect("a string takes every text");
        }
    }

    encoded
}

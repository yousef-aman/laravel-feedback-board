use std::{ops::Range, sync::LazyLock};

use regex::Regex;

use super::{
    html::{entity, tag},
    links::{References, encoded, escaped, label, target},
    runs::{Run, pair},
};

static ADDRESS_IN_BRACKETS: LazyLock<Regex> = LazyLock::new(|| {
    pattern(concat!(
        r"^<(?:([a-zA-Z0-9.!#$%&'*+/=?^_`{|}~-]+@[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?",
        r"(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*)",
        r"|([A-Za-z][A-Za-z0-9.+-]{1,31}:[^<>\x00-\x20]*))>",
    ))
});
static MAIL_ADDRESS: LazyLock<Regex> =
    LazyLock::new(|| pattern(r"[A-Za-z0-9._+-]+@[A-Za-z0-9_-]+\.[A-Za-z0-9._-]+"));
static ADDRESS: LazyLock<Regex> = LazyLock::new(|| {
    pattern(concat!(
        r"(?i)^(?:(?:https?|ftp)://(?:(?:(?:[_.\pL\pN-]|%[0-9a-f]{2})+:)?(?:[_.\pL\pN-]|%[0-9a-f]{2})+@)?|www\.)",
        r"(?:(?:(?:[\pL\pN\pS\pM_-]+\.)+(?:xn--[a-z0-9-]+|[\pL\pN\pM]+)|[a-z0-9_-]+)\.?|\[[0-9a-f:.]+\])",
        r"(?::[0-9]+)?",
        r"(?:/(?:[\pL\pN._~!$&'()*+,;=:@-]|%[0-9a-f]{2})*)*",
        r"(?:\?(?:[\pL\pN._~!$&'\[\]()*+,;=:@/?-]|%[0-9a-f]{2})*)?",
        r"(?:#(?:[\pL\pN._~!$&'()*+,;=:@/?-]|%[0-9a-f]{2})*)?",
    ))
});

const BEGINNINGS_OF_ADDRESSES: [&str; 4] = ["www.", "http://", "https://", "ftp://"];

fn pattern(text: &str) -> Regex {
    Regex::new(text).expect("the patterns are constants, and the tests use each of them")
}

// The words of a paragraph, a heading or a cell. Only a paragraph of a list has boxes to tick.
pub fn words(markdown: &str, references: &mut References, in_a_list: bool) -> String {
    let markdown = markdown.trim_ascii();
    let mut reader = Reader {
        text: markdown,
        at: 0,
        references,
        mail_addresses: MAIL_ADDRESS
            .find_iter(markdown)
            .map(|found| found.range())
            .collect(),
        pieces: Vec::new(),
        runs: Vec::new(),
        brackets: Vec::new(),
    };
    if in_a_list {
        reader.box_to_tick();
    }
    while reader.at < markdown.len() {
        reader.next();
    }
    reader.pair_runs(0);

    joined(&reader.pieces, Piece::text)
}

struct Reader<'a> {
    text: &'a str,
    at: usize,
    references: &'a mut References,
    mail_addresses: Vec<Range<usize>>,
    pieces: Vec<Piece>,
    runs: Vec<Run>,
    brackets: Vec<Bracket>,
}

enum Piece {
    Text(String),
    // Signs that may turn out to have a meaning.
    Signs(String),
    Link { label: String, text: String },
}

struct Bracket {
    place: usize,
    // Of `[` in the text.
    start: usize,
    runs: usize,
    is_image: bool,
    // There is no link inside a link.
    is_open: bool,
}

impl Piece {
    fn text(&self) -> &str {
        match self {
            Self::Text(text) | Self::Signs(text) | Self::Link { text, .. } => text,
        }
    }

    fn label(&self) -> &str {
        match self {
            Self::Link { label, .. } => label,
            _ => self.text(),
        }
    }
}

fn joined(pieces: &[Piece], part: fn(&Piece) -> &str) -> String {
    pieces.iter().map(part).collect()
}

// A link in words: its label, and its address when the label does not say it.
fn link(label: String, address: &str) -> Piece {
    let said = ["", "mailto:", "http://", "https://"]
        .iter()
        .any(|scheme| address.strip_prefix(scheme) == Some(&label));
    let text = match (address, label.as_str()) {
        ("", _) => label.clone(),
        _ if said => label.clone(),
        (_, "") => address.to_owned(),
        _ => format!("{label} ({address})"),
    };

    Piece::Link { label, text }
}

impl<'a> Reader<'a> {
    fn next(&mut self) {
        let rest = &self.text[self.at..];
        let Some(character) = rest.chars().next() else {
            return;
        };

        match character {
            '\n' => self.end_of_line(),
            '`' => self.code(),
            '\\' => self.after_backslash(),
            '&' => match entity(rest) {
                Some((characters, length)) => self.push(&characters, length),
                None => self.push("&", 1),
            },
            '<' => self.in_angle_brackets(),
            '[' => self.open_bracket("["),
            '!' if rest.starts_with("![") => self.open_bracket("!["),
            ']' => self.close_bracket(),
            _ => {
                if let Some(address) = self.address() {
                    self.push_link(address.to_owned(), address, address.len());
                } else if matches!(character, '*' | '_' | '~') {
                    self.signs(character);
                } else {
                    self.push(character.encode_utf8(&mut [0; 4]), character.len_utf8());
                }
            }
        }
    }

    fn before(&self) -> Option<char> {
        self.text[..self.at].chars().next_back()
    }

    fn push(&mut self, text: &str, length: usize) {
        match self.pieces.last_mut() {
            Some(Piece::Text(last)) => last.push_str(text),
            _ => self.pieces.push(Piece::Text(text.to_owned())),
        }
        self.at += length;
    }

    fn push_link(&mut self, label: String, address: &str, length: usize) {
        self.pieces.push(link(label, address));
        self.at += length;
    }

    fn box_to_tick(&mut self) {
        for (written, read) in [("[ ]", "[ ]"), ("[x]", "[x]"), ("[X]", "[x]")] {
            if self.text.len() > written.len() && self.text.starts_with(written) {
                return self.push(read, written.len());
            }
        }
    }

    fn end_of_line(&mut self) {
        if let Some(Piece::Text(last)) = self.pieces.last_mut() {
            last.truncate(last.trim_end_matches(' ').len());
        }

        self.push("\n", 1);
    }

    fn after_backslash(&mut self) {
        let rest = &self.text[self.at..];

        if rest.starts_with("\\\n") {
            self.push("\n", 2);
        } else if let Some(character) = escaped(rest) {
            self.push(character.encode_utf8(&mut [0; 4]), 2);
        } else {
            self.push("\\", 1);
        }
    }

    fn code(&mut self) {
        let rest = &self.text[self.at..];
        let inside = rest.trim_start_matches('`');
        let ticks = rest.len() - inside.len();

        // The first of the ticks had a backslash, so the others are no beginning.
        if self.before() == Some('`') {
            return self.push(&rest[..ticks], ticks);
        }

        let mut from = 0;
        while let Some(start) = inside[from..].find('`').map(|start| from + start) {
            let after = inside[start..].trim_start_matches('`');
            let end = inside.len() - after.len();
            if end - start == ticks {
                let code = inside[..start].replace('\n', " ");
                return self.push(without_padding(&code), ticks + end);
            }
            from = end;
        }

        self.push(&rest[..ticks], ticks);
    }

    fn in_angle_brackets(&mut self) {
        let rest = &self.text[self.at..];

        if let Some(found) = ADDRESS_IN_BRACKETS.captures(rest) {
            let length = found[0].len();
            if let Some(mail) = found.get(1) {
                let address = format!("mailto:{}", encoded(mail.as_str()));
                self.push_link(mail.as_str().to_owned(), &address, length);
            } else if let Some(address) = found.get(2) {
                self.push_link(
                    address.as_str().to_owned(),
                    &encoded(address.as_str()),
                    length,
                );
            }
        } else if let Some(tag) = tag(rest) {
            self.push(tag, tag.len());
        } else {
            self.push("<", 1);
        }
    }

    // One that stands in the text without any brackets.
    fn address(&self) -> Option<&'a str> {
        let mail = self
            .mail_addresses
            .binary_search_by_key(&self.at, |found| found.start);

        match mail {
            Ok(index) => {
                let address = &self.text[self.mail_addresses[index].clone()];
                (!address.ends_with(['-', '_']))
                    .then(|| address.strip_suffix('.').unwrap_or(address))
            }
            Err(_) => {
                let rest = &self.text[self.at..];
                let begins = BEGINNINGS_OF_ADDRESSES.iter().any(|beginning| {
                    rest.get(..beginning.len())
                        .is_some_and(|start| start.eq_ignore_ascii_case(beginning))
                });
                let is_free = self
                    .before()
                    .is_none_or(|c| c.is_ascii_whitespace() || "*_~(".contains(c));

                (begins && is_free)
                    .then(|| ADDRESS.find(rest))
                    .flatten()
                    .map(|found| without_end_of_sentence(found.as_str()))
            }
        }
    }

    fn signs(&mut self, sign: char) {
        let rest = &self.text[self.at..];
        let after = rest.trim_start_matches(sign);
        let length = rest.len() - after.len();

        let run = Run::new(
            self.pieces.len(),
            sign,
            length,
            self.before(),
            after.chars().next(),
        );
        self.runs.extend(run);
        self.pieces.push(Piece::Signs(rest[..length].to_owned()));
        self.at += length;
    }

    fn pair_runs(&mut self, from: usize) {
        for taken in pair(&mut self.runs, from) {
            if let Piece::Signs(signs) = &mut self.pieces[taken.place] {
                signs.truncate(signs.len() - taken.signs);
            }
        }
    }

    fn open_bracket(&mut self, sign: &str) {
        self.brackets.push(Bracket {
            place: self.pieces.len(),
            start: self.at + sign.len() - 1,
            runs: self.runs.len(),
            is_image: sign == "![",
            is_open: true,
        });
        self.pieces.push(Piece::Signs(sign.to_owned()));
        self.at += sign.len();
    }

    fn close_bracket(&mut self) {
        let Some(bracket) = self.brackets.pop() else {
            return self.push("]", 1);
        };
        let Some((address, length)) = self.address_of(&bracket) else {
            return self.push("]", 1);
        };

        self.pair_runs(bracket.runs);
        let inside = joined(&self.pieces.split_off(bracket.place)[1..], Piece::label);

        if bracket.is_image {
            self.push(&inside, length);
        } else {
            self.push_link(inside, &address, length);
            for bracket in &mut self.brackets {
                bracket.is_open = false;
            }
        }
    }

    // And the length of what gives it, from the closing bracket on.
    fn address_of(&mut self, bracket: &Bracket) -> Option<(String, usize)> {
        if !bracket.is_image && !bracket.is_open {
            return None;
        }

        let rest = &self.text[self.at + 1..];
        if let Some((address, after)) = target(rest) {
            return Some((address, 1 + rest.len() - after.len()));
        }

        let (name, after) = match label(rest) {
            Some(found) if !found.0.is_empty() => found,
            empty => (
                label(&self.text[bracket.start..=self.at])?.0,
                empty.map_or(rest, |found| found.1),
            ),
        };
        let address = self.references.address(name)?;

        Some((address, 1 + rest.len() - after.len()))
    }
}

// The marks, the entities and the closing brackets of the sentence come off the end one by one.
fn without_end_of_sentence(mut address: &str) -> &str {
    let open = address.matches('(').count();
    let mut closed = address.matches(')').count();

    loop {
        address = if let Some(before) = address.strip_suffix(')')
            && closed > open
        {
            closed -= 1;
            before
        } else if let Some(before) = address.strip_suffix(';') {
            let name = before.trim_end_matches(|c: char| c.is_ascii_alphanumeric());
            name.strip_suffix('&')
                .filter(|_| name.len() < before.len())
                .unwrap_or(before)
        } else if let Some(before) =
            address.strip_suffix(['?', '!', '.', ',', ':', '*', '_', '~', '\'', '"'])
        {
            before
        } else {
            return address;
        };
    }
}

fn without_padding(code: &str) -> &str {
    code.strip_prefix(' ')
        .and_then(|code| code.strip_suffix(' '))
        .filter(|code| !code.trim_matches(' ').is_empty())
        .unwrap_or(code)
}

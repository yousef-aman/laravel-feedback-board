use super::{
    blocks::{Block, Kind, cells},
    cursor::Cursor,
    html::HtmlBlock,
    links::without_definitions,
};

const BLANKS: [char; 2] = [' ', '\t'];

// What a line can begin with.
pub enum Start {
    Quote,
    Item {
        marker: Marker,
        number: Option<u64>,
        indent: usize,
    },
    // A block that is this line only.
    Line(Block),
    // A block whose first line is the rest of this one.
    Lines(Kind),
    // Of a heading, which is the paragraph above.
    Underline,
    // Of so many columns, whose names are the last line of the paragraph above.
    Table(usize),
}

// `-`, `+` or `*`, or what stands after a number. Another one begins another list.
#[derive(Clone, Copy, PartialEq, Eq)]
pub struct Marker(char);

impl Start {
    // `paragraph` is the text above, when this line has all the marks of the blocks around it.
    // `above` is the last block, also without them.
    pub fn at(cursor: &mut Cursor<'_>, paragraph: Option<&str>, above: &Kind) -> Option<Self> {
        if cursor.is_indented() {
            return (!matches!(above, Kind::Paragraph(_))).then(|| {
                cursor.skip_columns(4);
                Self::Lines(Kind::Indented(Vec::new()))
            });
        }

        let words_above = || {
            paragraph
                .map(without_definitions)
                .filter(|words| !words.is_empty())
        };
        let text = cursor.text();
        if text.starts_with('>') {
            cursor.skip_marker(1);
            cursor.skip_columns(1);
            return Some(Self::Quote);
        }
        if let Some(heading) = heading(text) {
            return Some(Self::Line(Block::Text(heading.to_owned())));
        }
        if is_underline(text) && words_above().is_some() {
            return Some(Self::Underline);
        }
        if let Some((mark, length)) = fence(text) {
            let indent = cursor.indent();
            cursor.skip_marker(length);
            return Some(Self::Lines(Kind::Fence {
                mark,
                length,
                indent,
                lines: Vec::new(),
            }));
        }
        if let Some(block) = HtmlBlock::at(text, above.takes_any_line()) {
            return Some(Self::Lines(Kind::Html {
                block,
                lines: Vec::new(),
                ended: false,
            }));
        }
        if is_rule(text) {
            return Some(Self::Line(Block::Literal(String::new())));
        }

        item(cursor, words_above).or_else(|| table(text, words_above))
    }
}

fn heading(text: &str) -> Option<&str> {
    let after = text.trim_start_matches('#');
    if !(1..=6).contains(&(text.len() - after.len())) {
        return None;
    }
    if !after.is_empty() && !after.starts_with(BLANKS) {
        return None;
    }

    let title = after.trim_matches(BLANKS);
    let without_end = title.trim_end_matches('#');
    let has_end = without_end.is_empty() || without_end.ends_with(BLANKS);

    Some(if has_end { without_end } else { title })
}

fn is_underline(text: &str) -> bool {
    let line = text.trim_end_matches(BLANKS);

    line.trim_start_matches('=').is_empty() || line.trim_start_matches('-').is_empty()
}

fn fence(text: &str) -> Option<(char, usize)> {
    let mark = text.chars().next().filter(|mark| "`~".contains(*mark))?;
    let after = text.trim_start_matches(mark);
    let length = text.len() - after.len();

    (length >= 3 && !(mark == '`' && after.contains('`'))).then_some((mark, length))
}

fn is_rule(text: &str) -> bool {
    let mut marks = text.chars().filter(|mark| !BLANKS.contains(mark));
    let Some(first @ ('*' | '_' | '-')) = marks.next() else {
        return false;
    };

    let mut count = 1;
    marks.all(|mark| {
        count += 1;
        mark == first
    }) && count >= 3
}

fn item<'a>(cursor: &mut Cursor<'_>, words_above: impl Fn() -> Option<&'a str>) -> Option<Start> {
    let text = cursor.text();
    let digits = text.len() - text.trim_start_matches(|c: char| c.is_ascii_digit()).len();
    let marker = text[digits..].chars().next()?;

    let number = match (digits, marker) {
        (0, '-' | '+' | '*') => None,
        (1..=9, '.' | ')') => Some(text[..digits].parse().ok()?),
        _ => return None,
    };

    let after = &text[digits + 1..];
    if !after.is_empty() && !after.starts_with(BLANKS) {
        return None;
    }
    // "1986. A good year" in the middle of a text is no list, and neither is a lone mark.
    let is_doubtful = after.trim_ascii().is_empty() || !["", "1"].contains(&&text[..digits]);
    if is_doubtful && words_above().is_some() {
        return None;
    }

    let before = cursor.indent();
    cursor.skip_marker(digits + 1);
    // With five blanks or more the item begins with a block of code.
    let blanks = match cursor.indent() {
        blanks @ 1..=4 if !cursor.is_blank() => blanks,
        _ => 1,
    };
    cursor.skip_columns(blanks);

    Some(Start::Item {
        marker: Marker(marker),
        number,
        indent: before + digits + 1 + blanks,
    })
}

fn table<'a>(line: &str, words_above: impl Fn() -> Option<&'a str>) -> Option<Start> {
    let columns = columns(line)?;
    let header = words_above()?.rsplit('\n').next()?;

    (cells(header).len() == columns).then_some(Start::Table(columns))
}

// Of the line under the names, such as `| --- | :-: |`.
fn columns(line: &str) -> Option<usize> {
    if !line.contains('|') || !line.contains('-') {
        return None;
    }

    let line = line.trim_matches(BLANKS);
    let line = line.strip_prefix('|').unwrap_or(line);
    let line = line.strip_suffix('|').unwrap_or(line);

    let mut count = 0;
    for column in line.split('|') {
        let column = column.trim_matches(BLANKS);
        let dashes = column.strip_prefix(':').unwrap_or(column);
        let dashes = dashes.strip_suffix(':').unwrap_or(dashes);
        if dashes.is_empty() || !dashes.trim_start_matches('-').is_empty() {
            return None;
        }
        count += 1;
    }

    Some(count)
}

//! Markdown as people read it where nothing draws it, such as a mail. Steps keep their numbers, a
//! link is followed by its address, and an image is its name.

mod blocks;
mod cursor;
mod html;
mod inline;
mod links;
mod runs;
mod starts;

use blocks::{Block, read};
use inline::words;
use links::References;

pub fn plain_text(markdown: &str) -> String {
    let (blocks, mut references) = read(markdown);

    joined(&blocks, "\n\n", &mut references, false)
        .trim_ascii()
        .to_owned()
}

fn joined(blocks: &[Block], between: &str, references: &mut References, in_a_list: bool) -> String {
    between_texts(
        blocks
            .iter()
            .map(|block| text(block, references, in_a_list)),
        between,
    )
}

fn between_texts(texts: impl Iterator<Item = String>, between: &str) -> String {
    texts
        .filter(|text| !text.is_empty())
        .collect::<Vec<_>>()
        .join(between)
}

fn text(block: &Block, references: &mut References, in_a_list: bool) -> String {
    match block {
        Block::Text(text) => words(text, references, in_a_list),
        Block::Literal(text) => text.trim_ascii_end().to_owned(),
        Block::Quote(blocks) => joined(blocks, "\n\n", references, false),
        Block::List { first, items } => list(*first, items, references),
        Block::Table(rows) => between_texts(
            rows.iter().map(|row| {
                between_texts(row.iter().map(|cell| words(cell, references, false)), " | ")
            }),
            "\n",
        ),
    }
}

fn list(first: Option<u64>, items: &[Vec<Block>], references: &mut References) -> String {
    let lines: Vec<String> = (first.unwrap_or_default()..)
        .zip(items)
        .map(|(number, item)| {
            let mark = first.map_or("- ".to_owned(), |_| format!("{number}. "));
            let text = joined(item, "\n", references, true);

            format!("{mark}{}", indented(&text, mark.len()))
                .trim_ascii_end()
                .to_owned()
        })
        .collect();

    lines.join("\n")
}

fn indented(text: &str, by: usize) -> String {
    let next_line = format!("\n{}", " ".repeat(by));

    text.split('\n')
        .enumerate()
        .map(|(index, line)| match index {
            0 => line.to_owned(),
            _ if line.is_empty() => "\n".to_owned(),
            _ => format!("{next_line}{line}"),
        })
        .collect()
}

#[cfg(test)]
mod tests {
    use serde::Deserialize;

    use super::plain_text;
    use crate::support::recording;

    #[derive(Deserialize)]
    struct Case {
        markdown: String,
        text: String,
    }

    #[test]
    fn every_edition_reads_the_same_text() {
        let cases: Vec<Case> = serde_json::from_value(recording("plain-text")).unwrap();

        for Case { markdown, text } in cases {
            assert_eq!(plain_text(&markdown), text, "{markdown}");
        }
    }

    #[test]
    fn every_other_part_of_markdown_is_read() {
        let cases = [
            (
                "Totals\n---\n| Name | Sum |\n|:--|--:|\n| `a\\|b` | **2** |\n| c |",
                "Totals\n\nName | Sum\na|b | 2\nc",
            ),
            (
                "- [ ] ask\n- [X] told\n- a [x] b",
                "- [ ] ask\n- [x] told\n- a [x] b",
            ),
            ("> 1. a\n>\n>        x = 1\n\nb", "1. a\n   x = 1\n\nb"),
            ("\u{FEFF}# a", "a"),
            ("~~old~~ &amp; &#x41;&copy; &no;", "old & A© &no;"),
            (
                "<div>\n*as is*\n</div>\n\na <b class='c'>b</b>",
                "<div>\n*as is*\n</div>\n\na <b class='c'>b</b>",
            ),
            (
                "[Docs] and [here][docs]\n\n[docs]: <https://example.com/a b> 'Title'",
                "Docs (https://example.com/a%20b) and here (https://example.com/a%20b)",
            ),
            (
                "(www.example.com/a_b_c), http://example.com/_x_. a_b_c@example.com",
                "(www.example.com/a_b_c), http://example.com/_x_. a_b_c@example.com",
            ),
            (
                "(https://example.com/a)*)* https://example.com/a))é)猫)",
                "(https://example.com/a)) https://example.com/a))é)猫)",
            ),
        ];

        for (markdown, text) in cases {
            assert_eq!(plain_text(markdown), text, "{markdown}");
        }
    }
}

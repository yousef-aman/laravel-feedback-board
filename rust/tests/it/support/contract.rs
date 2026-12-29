use std::collections::BTreeSet;
use std::fs;

use serde_json::Value;

// Every edition of the package gives these answers, so a test never changes them.
const FOLDER: &str = concat!(env!("CARGO_MANIFEST_DIR"), "/../tests/contract");

pub fn recording(name: &str) -> Value {
    let recorded = fs::read_to_string(format!("{FOLDER}/{name}.json")).unwrap();

    serde_json::from_str(&recorded).unwrap()
}

#[track_caller]
pub fn assert_recorded(name: &str, answer: &Value) {
    let mut found = Vec::new();
    let recorded = each_text(&recording(name), &as_this_edition);
    differences("", &each_text(answer, &with_words), &recorded, &mut found);

    assert!(
        found.is_empty(),
        "the answer differs from {name}.json:\n{}",
        found.join("\n")
    );
}

// This edition has one kind of users, and the framework's own addresses for its files.
fn as_this_edition(text: &str) -> String {
    let text = ["guard=web&", "guard=client&"]
        .iter()
        .fold(text.to_owned(), |text, guard| text.replace(guard, ""));

    text.replace(
        "/feedback-board/assets/stylesheet?",
        "/vendor/feedback-board/feedback-board.css?",
    )
    .replace(
        "/feedback-board/assets/editor?",
        "/vendor/feedback-board/editor.js?",
    )
}

// The recordings have a word for what is different every time.
fn with_words(text: &str) -> String {
    if text.len() == 64 && text.bytes().all(|letter| letter.is_ascii_hexdigit()) {
        return "HASH".to_owned();
    }

    let words = [
        ("user=", "USER"),
        ("signature=", "SIGNATURE"),
        ("feedback-board.css?id=", "VERSION"),
        ("editor.js?id=", "VERSION"),
        ("fbk_", "KEY"),
    ];

    words.iter().fold(text.to_owned(), |text, (before, word)| {
        let Some((start, value)) = text.split_once(before) else {
            return text;
        };
        let rest = value.trim_start_matches(|letter: char| letter.is_ascii_alphanumeric());

        format!("{start}{before}{word}{rest}")
    })
}

fn each_text(document: &Value, change: &dyn Fn(&str) -> String) -> Value {
    match document {
        Value::String(text) => change(text).into(),
        Value::Array(items) => items.iter().map(|item| each_text(item, change)).collect(),
        Value::Object(parts) => parts
            .iter()
            .map(|(name, part)| (name.clone(), each_text(part, change)))
            .collect(),
        _ => document.clone(),
    }
}

pub fn differences(place: &str, answer: &Value, recorded: &Value, found: &mut Vec<String>) {
    match (answer, recorded) {
        (Value::Object(answer), Value::Object(recorded)) => {
            for name in answer
                .keys()
                .chain(recorded.keys())
                .collect::<BTreeSet<_>>()
            {
                let place = format!("{place}.{name}");
                match (answer.get(name), recorded.get(name)) {
                    (Some(answer), Some(recorded)) => differences(&place, answer, recorded, found),
                    (Some(answer), None) => found.push(format!("{place}: {answer} isn't recorded")),
                    (_, recorded) => found.push(format!("{place}: {recorded:?} is missing")),
                }
            }
        }
        (Value::Array(answer), Value::Array(recorded)) if answer.len() == recorded.len() => {
            for (index, (answer, recorded)) in answer.iter().zip(recorded).enumerate() {
                differences(&format!("{place}[{index}]"), answer, recorded, found);
            }
        }
        _ if answer == recorded => {}
        _ => found.push(format!("{place}: {answer}, recorded as {recorded}")),
    }
}

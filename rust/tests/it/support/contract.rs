use std::collections::BTreeSet;
use std::fs;

use serde_json::Value;

/// The answers that every edition of the package gives, recorded for the data of the scenario.
const FOLDER: &str = concat!(env!("CARGO_MANIFEST_DIR"), "/../tests/contract");

pub fn recording(name: &str) -> Value {
    let recorded = fs::read_to_string(format!("{FOLDER}/{name}.json")).unwrap();

    serde_json::from_str(&recorded).unwrap()
}

/// Compares an answer with its recording. A recording says how the package behaves, so a test never
/// changes one.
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

/// This edition has one kind of users, and the framework's own address for the stylesheet.
fn as_this_edition(text: &str) -> String {
    let text = ["guard=web&", "guard=client&"]
        .iter()
        .fold(text.to_owned(), |text, guard| text.replace(guard, ""));

    text.replace(
        "/feedback-board/assets/stylesheet?",
        "/vendor/feedback-board/feedback-board.css?",
    )
}

/// The recordings have a word for what the application's key or the package's version changes.
fn with_words(text: &str) -> String {
    let words = [
        ("user=", "USER"),
        ("signature=", "SIGNATURE"),
        ("feedback-board.css?id=", "VERSION"),
    ];

    words.iter().fold(text.to_owned(), |text, (before, word)| {
        let Some((start, value)) = text.split_once(before) else {
            return text;
        };
        let rest = value.trim_start_matches(|letter: char| letter.is_ascii_hexdigit());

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

/// Lists every place where an answer differs from its recording.
fn differences(place: &str, answer: &Value, recorded: &Value, found: &mut Vec<String>) {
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

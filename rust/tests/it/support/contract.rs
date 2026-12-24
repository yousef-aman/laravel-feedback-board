use std::fs;

use serde_json::Value;

/// The answers that every edition of the package gives, recorded for the data of the scenario.
const FOLDER: &str = concat!(env!("CARGO_MANIFEST_DIR"), "/../tests/contract");

pub fn recording(name: &str) -> Value {
    let recorded = fs::read_to_string(format!("{FOLDER}/{name}.json")).unwrap();

    serde_json::from_str(&recorded).unwrap()
}

use std::{env, fs, io};

use base64::Engine;
use base64::engine::general_purpose::STANDARD;
use feedback_board::{McpSettings, Settings};
use laravel::axum::http::Method;
use laravel::db::{self, values};
use laravel::http::client::Attachment;
use laravel::testing::prelude::*;
use laravel::testing::{TestRequest, TestResponse};
use serde_json::{Map, Value, json};
use sha2::{Digest, Sha256};

use crate::support::{Scenario, differences, pictures, with_agents};

const FOLDER: &str = concat!(env!("CARGO_MANIFEST_DIR"), "/tests/fixtures/mcp");
const SERVER: &str = "https://app.test/feedback-board/mcp";

const HEADERS: [&str; 10] = [
    "allow",
    "cache-control",
    "content-type",
    "location",
    "mcp-protocol-version",
    "mcp-session-id",
    "retry-after",
    "set-cookie",
    "www-authenticate",
    "x-accel-buffering",
];

#[laravel::test]
async fn the_lists_of_the_server() -> laravel::Result<()> {
    replay("lists").await
}

#[test]
fn the_skill_is_the_one_of_the_original() -> io::Result<()> {
    let skill = "resources/skills/feedback-board-reports/SKILL.md";
    let original = "../resources/boost/skills/feedback-board-reports/SKILL.md";

    assert_eq!(fs::read_to_string(skill)?, fs::read_to_string(original)?);
    Ok(())
}

#[laravel::test]
async fn the_protocol() -> laravel::Result<()> {
    replay("protocol").await
}

#[laravel::test]
async fn the_tools_that_read_and_note() -> laravel::Result<()> {
    replay("tools").await
}

#[laravel::test]
async fn the_tools_that_end_a_report() -> laravel::Result<()> {
    replay("outcomes").await
}

// A file has scenes. Each starts with a line about its settings, and the exchanges follow.
async fn replay(file: &str) -> laravel::Result<()> {
    let recorded = fs::read_to_string(format!("{FOLDER}/{file}.jsonl"))?;
    let lines: Vec<Value> = recorded
        .lines()
        .map(serde_json::from_str)
        .collect::<Result<_, _>>()?;

    let mut found = Vec::new();
    for scene in lines.chunk_by(|_, next| next["scene"].is_null()) {
        let [settings, exchanges @ ..] = scene else {
            unreachable!()
        };
        let app = create(settings);
        app.scope(async || replay_scene(&app, settings, exchanges, &mut found).await)
            .await?;
    }

    assert!(found.is_empty(), "{}", found.join("\n"));
    Ok(())
}

fn create(scene: &Value) -> Application {
    let settings = scene["settings"].clone();

    with_agents(scene["outcomes"].as_str().unwrap())
        .with_envs([("APP_URL", "https://app.test")])
        .with_config(move |config, _| {
            config.section_mut::<Settings>().max_kb = 1024;
            let mcp = config.section_mut::<McpSettings>();
            mcp.requests_per_minute = 100_000;
            if let Some(images) = settings["max_images"].as_u64() {
                mcp.max_images = images.try_into().unwrap();
            }
            if let Some(kilobytes) = settings["max_image_kb"].as_u64() {
                mcp.max_image_kb = kilobytes;
            }
        })
        .create()
}

async fn replay_scene(
    app: &Application,
    scene: &Value,
    exchanges: &[Value],
    found: &mut Vec<String>,
) -> laravel::Result<()> {
    let _scenario = Scenario::insert(app).await?;
    for id in 1..=3 {
        db::table("feedback_agent_keys")
            .filter(db::col("id").eq(id))
            .update(values! { key_hash: hex::encode(Sha256::digest(plain(id))) })
            .await?;
    }

    let mut upload = String::new();
    for (index, exchange) in exchanges.iter().enumerate() {
        let answer = told(&send(app, &exchange["request"], &upload).await, &mut upload);
        let place = format!("{} #{index}", scene["scene"].as_str().unwrap());
        let before = found.len();
        differences(
            "",
            &readable(&answer),
            &readable(&exchange["answer"]),
            found,
        );
        for (tool, recorded) in schemas(&answer).zip(schemas(&exchange["answer"])) {
            if tool != recorded {
                found.push(format!("the order in {tool}, recorded as {recorded}"));
            }
        }
        if found.len() > before {
            found.insert(before, format!("{place}: {}", exchange["request"]));
        }
    }

    Ok(())
}

// MySQL keeps the keys of a stored document in an order of its own, so there the documents in a text
// are compared as values.
fn readable(answer: &Value) -> Value {
    let mut answer = answer.clone();
    let is_mysql = env::var("TEST_DATABASE_URL").is_ok_and(|url| url.starts_with("mysql:"));
    if is_mysql && let Some(text) = answer.pointer_mut("/json/result/content/0/text") {
        let document = text
            .as_str()
            .and_then(|text| text.split_once("\n\n{"))
            .and_then(|(before, rest)| {
                let document: Value = serde_json::from_str(&format!("{{{rest}")).ok()?;
                Some(json!([before, document]))
            });
        if let Some(document) = document {
            *text = document;
        }
    }

    answer
}

// As text, because an agent reads them in the order that they are sent.
fn schemas(answer: &Value) -> impl Iterator<Item = String> {
    let tools = answer["json"]["result"]["tools"].as_array();

    tools
        .into_iter()
        .flatten()
        .map(|tool| tool["inputSchema"].to_string())
}

fn plain(key: i64) -> String {
    format!("fbk_{}", key.to_string().repeat(48))
}

async fn send(app: &Application, request: &Value, upload: &str) -> TestResponse {
    let picture = &request["upload"];
    let address = if picture.is_null() { SERVER } else { upload };
    let method = request["method"].as_str().unwrap_or("POST");
    let mut headers = Map::from_iter([(
        "Accept".to_owned(),
        json!("application/json, text/event-stream"),
    )]);
    let body = body(request);
    if body.is_some() {
        headers.insert("Content-Type".to_owned(), json!("application/json"));
    }
    if let Some(key) = request.get("key").map_or(Some(1), Value::as_i64) {
        headers.insert(
            "Authorization".to_owned(),
            format!("Bearer {}", plain(key)).into(),
        );
    }
    if let Some(others) = request["headers"].as_object() {
        headers.extend(others.clone());
    }

    let mut sent: TestRequest =
        app.request(Method::from_bytes(method.as_bytes()).unwrap(), address);
    for (name, value) in &headers {
        if let Some(value) = value.as_str() {
            sent = sent.header(name, value);
        }
    }
    if let Some(body) = body {
        sent = sent.body(body);
    }
    if !picture.is_null() {
        let file = Attachment::from_data(
            content(picture["picture"].as_str().unwrap()),
            picture["name"].as_str().unwrap(),
        );
        sent = sent.attach(picture["field"].as_str().unwrap(), file);
    }

    sent.await
}

fn body(request: &Value) -> Option<Vec<u8>> {
    if let Some(text) = request["body"].as_str() {
        return Some(text.into());
    }
    if let Some(bytes) = request["base64"].as_str() {
        return Some(STANDARD.decode(bytes).unwrap());
    }

    request.get("json").map(|json| json.to_string().into())
}

fn content(picture: &str) -> Vec<u8> {
    match picture {
        "text" => b"Just words.\n".to_vec(),
        "empty" => Vec::new(),
        "large" => [pictures::PNG, &vec![0; 1100 * 1024]].concat(),
        _ => pictures::PNG.to_vec(),
    }
}

// The answer in the shape of a recording.
fn told(answer: &TestResponse, upload: &mut String) -> Value {
    let text = answer.text();
    let mut told = Map::from_iter([("status".to_owned(), answer.status().as_u16().into())]);

    let headers: Map<String, Value> = HEADERS
        .into_iter()
        .filter(|name| !text.is_empty() || *name != "content-type")
        .filter_map(|name| {
            Some((
                name.to_owned(),
                answer.headers().get(name)?.to_str().ok()?.into(),
            ))
        })
        .collect();
    let mut usual = Map::from_iter([("cache-control".to_owned(), json!("no-cache, private"))]);
    if !text.is_empty() {
        usual.insert("content-type".to_owned(), json!("application/json"));
    }
    if headers != usual {
        told.insert("headers".to_owned(), headers.into());
    }

    if !text.is_empty() {
        let text = without_token(&text, upload);
        match serde_json::from_str(&text) {
            Ok(json) => told.insert("json".to_owned(), json),
            Err(_) => told.insert("text".to_owned(), text.into()),
        };
    }

    told.into()
}

// The recordings have a word for what is different every time. The next upload goes there.
fn without_token(text: &str, upload: &mut String) -> String {
    let Some((before, rest)) = text.split_once("?token=") else {
        return text.to_owned();
    };
    let Some((token, after)) = rest.split_at_checked(40) else {
        return text.to_owned();
    };
    let address = before.rfind("https:").map_or("", |start| &before[start..]);
    *upload = format!("{}?token={token}", address.replace('\\', ""));

    format!("{before}?token=TOKEN{after}")
}

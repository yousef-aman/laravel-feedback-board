use laravel::Application;
use laravel::cache;
use laravel::db::{self, values};
use laravel::testing::prelude::*;
use laravel::time::Timestamp;
use serde_json::Value;
use sha2::{Digest, Sha256};

use crate::support::{User, with_agents};

const KEYS: &str = "/feedback-board/api/v1/agent-keys";

fn with_drafts() -> Application {
    with_agents("drafts").create()
}

async fn insert_key(owner: &User, name: &str) -> laravel::Result<i64> {
    db::table("feedback_agent_keys")
        .insert_get_id(
            values! {
                owner_type: "user",
                owner_id: owner.id.to_string(),
                name: name,
                key_hash: hex::encode(Sha256::digest(format!("{} {name}", owner.id))),
                created_at: laravel::now(),
                updated_at: laravel::now(),
            },
            "id",
        )
        .await
}

async fn names() -> laravel::Result<Vec<String>> {
    db::table("feedback_agent_keys")
        .order_by("id")
        .pluck("name")
        .await
}

fn new_key() -> Value {
    json!({ "name": "laptop", "level": "notes" })
}

#[laravel::test(app = with_drafts)]
async fn only_a_developer_has_keys(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;
    let lena = User::factory().create().await?;
    let revoke = format!("{KEYS}/{}/revoke", insert_key(&omar, "desktop").await?);

    app.get(KEYS).await.assert_unauthorized();
    app.post(KEYS).json(new_key()).await.assert_unauthorized();
    app.post(&revoke).await.assert_unauthorized();

    app.get(KEYS).acting_as(&lena).await.assert_forbidden();
    app.post(KEYS)
        .acting_as(&lena)
        .json(new_key())
        .await
        .assert_forbidden();
    app.post(&revoke).acting_as(&lena).await.assert_forbidden();

    assert_eq!(names().await?, ["desktop"]);
    Ok(())
}

#[laravel::test(app = with_drafts)]
async fn a_developer_sees_their_own_keys_newest_first(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;
    app.travel_to("2026-10-31T12:00:00Z".parse::<Timestamp>()?);
    let first = insert_key(&omar, "desktop").await?;
    let second = insert_key(&omar, "laptop").await?;
    app.travel(1.hours());
    let last = insert_key(&omar, "phone").await?;
    let dana = User::factory().developer().create().await?;
    insert_key(&dana, "not mine").await?;

    app.get(KEYS)
        .acting_as(&omar)
        .await
        .assert_ok()
        .assert_header("cache-control", "no-store, private")
        .assert_exact_json(json!({ "data": [
            {
                "id": last,
                "name": "phone",
                "level": "notes",
                "created_at": "2026-10-31T13:00:00+00:00",
                "last_used_at": null,
            },
            {
                "id": second,
                "name": "laptop",
                "level": "notes",
                "created_at": "2026-10-31T12:00:00+00:00",
                "last_used_at": null,
            },
            {
                "id": first,
                "name": "desktop",
                "level": "notes",
                "created_at": "2026-10-31T12:00:00+00:00",
                "last_used_at": null,
            },
        ] }));
    Ok(())
}

#[laravel::test(app = with_drafts)]
async fn a_new_key_is_shown_once(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;

    let answer = app
        .post(KEYS)
        .acting_as(&omar)
        .json(json!({ "name": "laptop", "level": "drafts" }))
        .await;

    answer
        .assert_status(201)
        .assert_header("cache-control", "no-store, private")
        .assert_json_path("data.key.name", "laptop")
        .assert_json_path("data.key.level", "drafts");
    let issued = answer.json()["data"].clone();
    let plain = issued["plain"].as_str().unwrap();
    let random = plain.strip_prefix("fbk_").unwrap();
    assert_eq!(random.len(), 48);
    assert!(random.chars().all(|letter| letter.is_ascii_alphanumeric()));

    app.assert_database_has(
        "feedback_agent_keys",
        json!({
            "id": issued["key"]["id"],
            "owner_type": "user",
            "owner_id": omar.id.to_string(),
            "key_hash": hex::encode(Sha256::digest(plain)),
            "last_used_at": null,
        }),
    )
    .await;
    assert!(!format!("{:?}", answer.headers()).contains(plain));
    let list = app.get(KEYS).acting_as(&omar).await;
    list.assert_json_count_at("data", 1);
    assert!(!list.text().contains(plain));
    Ok(())
}

#[laravel::test(app = with_drafts)]
async fn a_new_key_needs_a_name_and_a_level_that_is_allowed(
    app: Application,
) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;

    for (body, errors) in [
        (
            json!({}),
            json!({
                "name": ["The name field is required."],
                "level": ["The level field is required."],
            }),
        ),
        (
            json!({ "name": "a".repeat(61), "level": "send" }),
            json!({
                "name": ["The name field must not be greater than 60 characters."],
                "level": ["The selected level is invalid."],
            }),
        ),
        (
            json!({ "name": "laptop", "level": "admin" }),
            json!({ "level": ["The selected level is invalid."] }),
        ),
        (
            json!({ "name": "lap\0top", "level": "notes" }),
            json!({ "name": ["The name field format is invalid."] }),
        ),
    ] {
        app.post(KEYS)
            .acting_as(&omar)
            .json(body)
            .await
            .assert_status(422)
            .assert_json_path("errors", errors);
    }

    app.post(KEYS)
        .acting_as(&omar)
        .json(json!({ "name": "ا".repeat(60), "level": "notes" }))
        .await
        .assert_status(201);
    assert_eq!(names().await?.len(), 1);
    Ok(())
}

#[laravel::test(app = with_drafts)]
async fn a_developer_has_at_most_ten_keys(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;
    let dana = User::factory().developer().create().await?;
    for number in 1..=10 {
        insert_key(&omar, &format!("key {number}")).await?;
    }

    app.post(KEYS)
        .acting_as(&omar)
        .json(new_key())
        .await
        .assert_status(409)
        .assert_exact_json(json!({
            "message": "You have 10 keys. Revoke one first.",
            "code": "limit",
        }));

    assert_eq!(names().await?.len(), 10);
    app.post(KEYS)
        .acting_as(&dana)
        .json(new_key())
        .await
        .assert_status(201);
    Ok(())
}

#[laravel::test(app = with_drafts)]
async fn a_second_key_waits_for_the_first(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;
    let lock = cache::lock(
        &format!("feedback-board:agent-keys:user:{}", omar.id),
        1.minutes(),
    )?;
    assert!(lock.acquire().await?);

    app.post(KEYS)
        .acting_as(&omar)
        .json(new_key())
        .await
        .assert_status(409)
        .assert_exact_json(json!({ "message": "Try again in a moment.", "code": "busy" }));

    assert!(names().await?.is_empty());
    Ok(())
}

#[laravel::test(app = with_drafts)]
async fn a_revoked_key_is_gone(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;
    let lost = insert_key(&omar, "lost phone").await?;
    insert_key(&omar, "laptop").await?;

    app.post(format!("{KEYS}/{lost}/revoke"))
        .acting_as(&omar)
        .await
        .assert_ok()
        .assert_json_count_at("data", 1)
        .assert_json_path("data.0.name", "laptop");

    assert_eq!(names().await?, ["laptop"]);
    Ok(())
}

#[laravel::test(app = with_drafts)]
async fn the_key_of_someone_else_stays(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;
    let dana = User::factory().developer().create().await?;
    let laptop = insert_key(&omar, "laptop").await?;

    for id in [laptop, laptop + 1] {
        app.post(format!("{KEYS}/{id}/revoke"))
            .acting_as(&dana)
            .await
            .assert_ok()
            .assert_exact_json(json!({ "data": [] }));
    }

    assert_eq!(names().await?, ["laptop"]);
    Ok(())
}

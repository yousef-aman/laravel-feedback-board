use laravel::Application;
use laravel::cache;
use laravel::db::{self, values};
use laravel::testing::prelude::*;
use sha2::{Digest, Sha256};

use crate::support::{User, with_agents};

const COMMAND: &str = "feedback-board:agent-key";

fn with_drafts() -> Application {
    with_agents("drafts").create()
}

async fn count() -> laravel::Result<u64> {
    db::table("feedback_agent_keys").count().await
}

#[laravel::test(app = with_drafts)]
async fn a_key_is_printed_with_the_line_that_connects_an_agent(
    app: Application,
) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;
    let id = omar.id.to_string();

    let printed = app
        .command_args([COMMAND, &id, "--name", "Laptop", "--level", "drafts"])
        .await;

    printed.assert_successful();
    let plain = printed.output().lines().next().unwrap();
    assert_eq!(
        printed.output(),
        format!(
            "{plain}\n\nclaude mcp add --transport http feedback-acme \
             http://localhost/feedback-board/mcp --header \"Authorization: Bearer {plain}\"\n"
        )
    );
    app.assert_database_has(
        "feedback_agent_keys",
        json!({
            "owner_type": "user",
            "owner_id": id,
            "name": "Laptop",
            "level": "drafts",
            "key_hash": hex::encode(Sha256::digest(plain)),
        }),
    )
    .await;
    Ok(())
}

#[laravel::test(app = with_drafts)]
async fn a_key_only_writes_notes_unless_told_otherwise(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?;

    app.command_args([COMMAND, &omar.id.to_string()])
        .await
        .assert_successful();

    app.assert_database_has(
        "feedback_agent_keys",
        json!({ "name": "Console", "level": "notes" }),
    )
    .await;
    Ok(())
}

#[laravel::test(app = with_drafts)]
async fn a_key_that_cannot_be_is_refused_with_the_reason(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?.id.to_string();
    let lena = User::factory().create().await?.id.to_string();
    let long = "a".repeat(61);

    for (arguments, reason) in [
        (vec!["999999"], "User 999999 was not found.".to_owned()),
        (vec!["omar"], "User omar was not found.".to_owned()),
        (vec![&lena], format!("User {lena} is not a developer.")),
        (
            vec![&omar, "--name", ""],
            "The name is required and at most 60 characters.".to_owned(),
        ),
        (
            vec![&omar, "--name", &long],
            "The name is required and at most 60 characters.".to_owned(),
        ),
        (
            vec![&omar, "--level", "admin"],
            "The level must be notes, drafts or send.".to_owned(),
        ),
        (
            vec![&omar, "--level", "send"],
            "The level \"send\" is above this app's ceiling (drafts). Set \
             FEEDBACK_BOARD_MCP_OUTCOMES to raise it."
                .to_owned(),
        ),
    ] {
        let arguments = [&[COMMAND], &*arguments].concat();
        let refused = app.command_args(arguments).await;

        refused
            .assert_exit_code(1)
            .assert_error_output_contains(&reason);
        assert_eq!(refused.output(), "");
    }

    assert_eq!(count().await?, 0);
    Ok(())
}

#[laravel::test(app = with_drafts)]
async fn a_developer_with_ten_keys_gets_no_other(app: Application) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?.id.to_string();
    for number in 1..=10 {
        db::table("feedback_agent_keys")
            .insert(values! {
                owner_type: "user",
                owner_id: &omar,
                name: "laptop",
                key_hash: hex::encode(Sha256::digest(number.to_string())),
            })
            .await?;
    }

    app.command_args([COMMAND, &omar])
        .await
        .assert_exit_code(1)
        .assert_error_output_contains(&format!(
            "User {omar} has 10 keys. Revoke one on the board first."
        ));

    assert_eq!(count().await?, 10);
    Ok(())
}

#[laravel::test(app = with_drafts)]
async fn a_key_waits_for_another_one_of_the_same_developer(
    app: Application,
) -> laravel::Result<()> {
    let omar = User::factory().developer().create().await?.id.to_string();
    let lock = cache::lock(
        &format!("feedback-board:agent-keys:user:{omar}"),
        1.minutes(),
    )?;
    assert!(lock.acquire().await?);

    app.command_args([COMMAND, &omar])
        .await
        .assert_exit_code(1)
        .assert_error_output_contains("Try again in a moment.");

    assert_eq!(count().await?, 0);
    Ok(())
}

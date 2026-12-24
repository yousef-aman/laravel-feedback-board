use laravel::cache::{self, LockTimeout};
use laravel::errors::Status;
use laravel::model::create;
use laravel::prelude::*;
use laravel::str;
use sha2::{Digest, Sha256};

use crate::current_user::CurrentUser;
use crate::models::{AgentLevel, FeedbackAgentKey};

pub const MAX_KEYS: u64 = 10;

const PREFIX: &str = "fbk_";
const RANDOM_LENGTH: usize = 48;

#[derive(Debug, PartialEq, Eq, thiserror::Error, Status)]
#[status(409)]
pub enum NotIssued {
    #[error("A developer can have at most {MAX_KEYS} agent keys.")]
    TooMany,
    #[error("Another agent key of this developer is being created.")]
    Busy,
}

pub struct IssuedKey {
    pub key: FeedbackAgentKey,
    // It is shown once, and only its hash is stored.
    pub plain: String,
}

pub async fn issue(
    owner: &CurrentUser,
    name: &str,
    level: AgentLevel,
) -> laravel::Result<IssuedKey> {
    let lock = format!("feedback-board:agent-keys:{}:{}", owner.kind, owner.id);

    cache::lock(&lock, 10.seconds())?
        .block(5.seconds())
        .get(async || {
            let count = FeedbackAgentKey::query()
                .filter(FeedbackAgentKey::owned_by(owner))
                .count()
                .await?;
            if count >= MAX_KEYS {
                Err(NotIssued::TooMany)?;
            }

            let plain = format!("{PREFIX}{}", str::random(RANDOM_LENGTH));
            let key = create!(FeedbackAgentKey {
                owner_type: &owner.kind,
                owner_id: &owner.id,
                name,
                level,
                key_hash: hash(&plain),
            })
            .await?;

            Ok(IssuedKey { key, plain })
        })
        .await
        .map_err(|error| match error.is::<LockTimeout>() {
            true => NotIssued::Busy.into(),
            false => error,
        })
}

pub async fn revoke(owner: &CurrentUser, id: i64) -> laravel::Result<()> {
    FeedbackAgentKey::query()
        .filter(FeedbackAgentKey::owned_by(owner))
        .filter(FeedbackAgentKey::id.eq(id))
        .delete()
        .await?;

    Ok(())
}

fn hash(plain: &str) -> String {
    hex::encode(Sha256::digest(plain))
}

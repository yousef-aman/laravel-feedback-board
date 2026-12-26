use std::fmt;
use std::ops::RangeInclusive;

use laravel::cache::{self, LockTimeout};
use laravel::db::AfterCommitError;
use laravel::http::{HeaderMap, HeaderValue};
use laravel::prelude::*;
use laravel::time::Span;
use laravel::{db, resolve};
use sha2::{Digest, Sha256};

use super::{Refusal, UPLOAD_MINUTES};
use crate::NAMESPACE;
use crate::current_user::CurrentUser;
use crate::models::{FeedbackComment, FeedbackItem};
use crate::texts::Texts;

const KEY_LENGTH: RangeInclusive<usize> = 1..=200;

// The same key for another purpose is another key.
#[derive(Clone, Copy)]
pub enum Purpose {
    Report,
    Reply(i64),
    Comment(i64),
}

impl Purpose {
    // Longer than the request may take, because a repeat creates when it ends.
    fn lease(self) -> Span {
        match self {
            Self::Report => 1.minute(),
            Self::Reply(_) | Self::Comment(_) => (UPLOAD_MINUTES + 1).minutes(),
        }
    }
}

impl fmt::Display for Purpose {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Report => f.write_str("report"),
            Self::Reply(report_id) => write!(f, "reply:{report_id}"),
            Self::Comment(report_id) => write!(f, "comment:{report_id}"),
        }
    }
}

pub struct Once {
    purpose: Purpose,
    // None without a usable key.
    name: Option<String>,
}

impl Once {
    fn new(headers: &HeaderMap, user: &CurrentUser, purpose: Purpose) -> Self {
        let name = headers
            .get("idempotency-key")
            .map(HeaderValue::as_bytes)
            .filter(|key| KEY_LENGTH.contains(&key.len()) && key.iter().all(u8::is_ascii_graphic))
            .map(|key| {
                let hash = Sha256::new()
                    .chain_update(format!("{purpose} {} {} ", user.kind, user.id))
                    .chain_update(key)
                    .finalize();

                format!("{NAMESPACE}:once:{}", hex::encode(hash))
            });

        Self { purpose, name }
    }

    // Belongs into the transaction: others are told after it, and that can take long.
    pub async fn remember(&self, id: i64) -> laravel::Result<i64> {
        if let Some(name) = &self.name {
            cache::put(name, id, 1.hour()).await?;
        }

        Ok(id)
    }

    async fn made(&self, name: &str) -> laravel::Result<Option<i64>> {
        let Some(id) = cache::get(name).await? else {
            return Ok(None);
        };
        // A replica may not have it yet.
        db::default_connection()?.use_write_connection_when_reading(true);
        let exists = match self.purpose {
            Purpose::Report => FeedbackItem::find(id).await?.is_some(),
            Purpose::Reply(_) | Purpose::Comment(_) => FeedbackComment::find(id).await?.is_some(),
        };

        Ok(exists.then_some(id))
    }
}

// The answer to a request can be lost after its work is done, and a repeat must not do it again.
pub async fn create<F, Fut>(
    headers: &HeaderMap,
    user: &CurrentUser,
    purpose: Purpose,
    create: F,
) -> laravel::Result<i64>
where
    F: FnOnce(Once) -> Fut,
    Fut: Future<Output = laravel::Result<i64>>,
{
    let once = Once::new(headers, user, purpose);
    let texts = resolve::<Texts>().await?;
    // On the heap, because a debug build copies such a large future until the stack is full.
    let create = |once| Box::pin(create(once));

    let Some(name) = once.name.clone() else {
        return create(once).await;
    };
    if let Some(id) = once.made(&name).await? {
        return Ok(id);
    }

    let lock = cache::lock(&format!("{name}:lock"), purpose.lease())?;
    let answer = lock.block(10.seconds()).get(async || {
        if let Some(id) = once.made(&name).await? {
            return Ok(id);
        }

        let made = create(once).await;
        // SQLite gives the id of a row that was rolled back to the next one.
        if made
            .as_ref()
            .is_err_and(|error| !error.is::<AfterCommitError>())
            && let Err(error) = cache::forget(&name).await
        {
            laravel::report(error);
        }

        made
    });

    match answer.await {
        Err(error) if error.is::<LockTimeout>() => {
            Err(Refusal::new("busy", texts.current().get("agents.busy")).into())
        }
        answer => answer,
    }
}
#[cfg(test)]
mod tests {
    use std::time::Duration;

    use laravel::Application;
    use laravel::http::HeaderValue;
    use tokio::time::{Instant, sleep, timeout};

    use super::*;
    use crate::factories::reporter;
    use crate::support;

    fn headers(key: &str) -> HeaderMap {
        let key = HeaderValue::from_bytes(key.as_bytes()).unwrap();

        HeaderMap::from_iter([("idempotency-key".parse().unwrap(), key)])
    }

    async fn save(once: Once) -> laravel::Result<i64> {
        db::transaction(async |_| {
            let report = FeedbackItem::factory().create().await?;

            once.remember(report.id).await
        })
        .await
    }

    async fn fail_to_save(once: Once) -> laravel::Result<i64> {
        db::transaction(async |_| {
            let report = FeedbackItem::factory().create().await?;
            once.remember(report.id).await?;

            Err(laravel::Error::msg("The disk is full."))
        })
        .await
    }

    async fn send(key: &str, user: &CurrentUser) -> laravel::Result<i64> {
        create(&headers(key), user, Purpose::Report, save).await
    }

    #[laravel::test(app = support::create)]
    async fn the_same_key_gives_the_first_one_again() -> laravel::Result<()> {
        let lena = reporter().await?;
        let longest = "a".repeat(200);

        for key in ["a1", &longest] {
            let first = send(key, &lena).await?;

            assert_eq!(send(key, &lena).await?, first);
        }
        assert_eq!(FeedbackItem::query().count().await?, 2);
        Ok(())
    }

    #[laravel::test(app = support::create)]
    async fn a_request_without_a_usable_key_always_creates() -> laravel::Result<()> {
        let lena = reporter().await?;
        let without = create(&HeaderMap::new(), &lena, Purpose::Report, save).await?;
        assert_ne!(
            create(&HeaderMap::new(), &lena, Purpose::Report, save).await?,
            without
        );

        for key in ["", "a b", "a\t", "مفتاح", &"a".repeat(201)] {
            assert_ne!(send(key, &lena).await?, send(key, &lena).await?, "{key:?}");
        }
        Ok(())
    }

    #[laravel::test(app = support::create)]
    async fn a_key_belongs_to_one_user_and_one_purpose() -> laravel::Result<()> {
        let [lena, yara] = [reporter().await?, reporter().await?];
        send("a1", &lena).await?;
        send("a1", &yara).await?;

        for purpose in [
            Purpose::Reply(7),
            Purpose::Reply(8),
            Purpose::Comment(7),
            Purpose::Comment(8),
        ] {
            create(&headers("a1"), &lena, purpose, save).await?;
        }

        assert_eq!(FeedbackItem::query().count().await?, 6);
        Ok(())
    }

    #[laravel::test(app = support::create)]
    async fn a_key_is_forgotten_after_an_hour(app: Application) -> laravel::Result<()> {
        let lena = reporter().await?;
        let first = send("a1", &lena).await?;

        app.travel(59.minutes());
        assert_eq!(send("a1", &lena).await?, first);

        app.travel(2.minutes());
        assert_ne!(send("a1", &lena).await?, first);
        Ok(())
    }

    #[laravel::test(app = support::create)]
    async fn what_was_rolled_back_is_created_again_whoever_has_its_id_now() -> laravel::Result<()> {
        let lena = reporter().await?;
        let failed = create(&headers("a1"), &lena, Purpose::Report, fail_to_save).await;
        assert_eq!(failed.unwrap_err().to_string(), "The disk is full.");
        let other = FeedbackItem::factory().create().await?;

        assert_ne!(send("a1", &lena).await?, other.id);

        assert_eq!(FeedbackItem::query().count().await?, 2);
        Ok(())
    }

    #[laravel::test(app = support::create)]
    async fn what_was_deleted_since_is_created_again() -> laravel::Result<()> {
        let lena = reporter().await?;
        let first = send("a1", &lena).await?;
        send("b2", &lena).await?;
        FeedbackItem::find_or_fail(first).await?.delete().await?;

        assert_ne!(send("a1", &lena).await?, first);

        assert_eq!(FeedbackItem::query().count().await?, 2);
        Ok(())
    }

    #[laravel::test(app = support::create)]
    async fn what_was_saved_is_remembered_when_a_listener_fails() -> laravel::Result<()> {
        let lena = reporter().await?;
        let failed = create(&headers("a1"), &lena, Purpose::Report, async |once| {
            db::transaction(async |_| {
                db::after_commit(async || Err(laravel::Error::msg("The mail server is down.")))
                    .await?;

                save(once).await
            })
            .await
        })
        .await;
        assert!(failed.is_err());

        send("a1", &lena).await?;

        assert_eq!(FeedbackItem::query().count().await?, 1);
        Ok(())
    }

    #[laravel::test(app = support::create)]
    async fn two_requests_at_once_create_one() -> laravel::Result<()> {
        let lena = reporter().await?;

        let (first, second) = tokio::try_join!(send("a1", &lena), send("a1", &lena))?;

        assert_eq!(first, second);
        assert_eq!(FeedbackItem::query().count().await?, 1);
        Ok(())
    }

    #[laravel::test(app = support::create)]
    async fn a_repeat_waits_ten_seconds_for_the_first_request() -> laravel::Result<()> {
        let lena = reporter().await?;
        let repeated = lena.clone();

        create(&headers("a1"), &lena, Purpose::Report, async move |once| {
            tokio::time::pause();
            let started = Instant::now();
            let refused = send("a1", &repeated).await.unwrap_err();
            let waited = started.elapsed();
            tokio::time::resume();

            assert!(refused.is::<Refusal>());
            assert_eq!(refused.status(), 409);
            assert_eq!(refused.to_string(), "Try again in a moment.");
            assert!((Duration::from_secs(9)..=Duration::from_secs(10)).contains(&waited));

            save(once).await
        })
        .await?;

        assert_eq!(FeedbackItem::query().count().await?, 1);
        Ok(())
    }

    #[laravel::test(app = support::create)]
    async fn a_repeat_waits_as_long_as_the_first_request_may_take(
        app: Application,
    ) -> laravel::Result<()> {
        let lena = reporter().await?;

        for (purpose, longest) in [
            (Purpose::Report, 30.seconds()),
            (Purpose::Reply(7), 5.minutes()),
            (Purpose::Comment(7), 5.minutes()),
        ] {
            let (app, repeated) = (app.clone(), lena.clone());
            create(&headers("a1"), &lena, purpose, async move |once| {
                app.travel(longest);
                tokio::time::pause();
                let repeat = create(&headers("a1"), &repeated, purpose, save).await;
                tokio::time::resume();
                assert_eq!(repeat.unwrap_err().status(), 409, "{purpose}");

                save(once).await
            })
            .await?;
        }

        assert_eq!(FeedbackItem::query().count().await?, 3);
        Ok(())
    }

    #[laravel::test(app = support::create)]
    async fn a_repeat_is_answered_while_the_first_request_still_tells_others() -> laravel::Result<()>
    {
        let lena = reporter().await?;
        let repeated = lena.clone();

        create(&headers("a1"), &lena, Purpose::Report, async move |once| {
            db::transaction(async |_| {
                let id = save(once).await?;
                db::after_commit(async move || {
                    let started = Instant::now();
                    assert_eq!(send("a1", &repeated).await?, id);
                    assert!(started.elapsed() < Duration::from_secs(1));

                    Ok(())
                })
                .await?;

                Ok(id)
            })
            .await
        })
        .await?;

        assert_eq!(FeedbackItem::query().count().await?, 1);
        Ok(())
    }

    #[laravel::test(app = support::create)]
    async fn a_request_that_is_cut_off_creates_nothing_later() -> laravel::Result<()> {
        let lena = reporter().await?;

        let headers = headers("a1");
        let slow = create(&headers, &lena, Purpose::Report, async |once| {
            sleep(Duration::from_millis(100)).await;

            save(once).await
        });
        assert!(timeout(Duration::from_millis(20), slow).await.is_err());

        sleep(Duration::from_millis(300)).await;
        assert_eq!(FeedbackItem::query().count().await?, 0);

        send("a1", &lena).await?;
        assert_eq!(FeedbackItem::query().count().await?, 1);
        Ok(())
    }
}

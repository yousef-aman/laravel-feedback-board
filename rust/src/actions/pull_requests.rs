use std::str::FromStr;

use laravel::axum::http::Uri;
use laravel::axum::http::uri::Scheme;
use laravel::db::values;

use crate::models::FeedbackItem;

const MAX: usize = 2048;

#[derive(Debug, PartialEq, Eq, thiserror::Error, laravel::errors::Status)]
#[error("The URL must be an https link to a pull request, at most {MAX} characters.")]
#[status(422)]
pub struct UnsafeUrl;

// Developers open it from the board, so it has to lead where it seems to: an address such as
// `https://github.com@evil.com` doesn't.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct PullRequestUrl(String);

impl FromStr for PullRequestUrl {
    type Err = UnsafeUrl;

    fn from_str(address: &str) -> Result<Self, UnsafeUrl> {
        let uri: Uri = address.parse().map_err(|_| UnsafeUrl)?;
        let has_plain_host = uri.authority().is_some_and(|authority| {
            !authority.host().is_empty() && !authority.as_str().contains('@')
        });
        if address.chars().count() > MAX || uri.scheme() != Some(&Scheme::HTTPS) || !has_plain_host
        {
            return Err(UnsafeUrl);
        }

        Ok(Self(address.to_owned()))
    }
}

pub async fn link(report_id: i64, url: &PullRequestUrl) -> laravel::Result<()> {
    // One statement, so that no other reference of the report is written back as it was before.
    FeedbackItem::query()
        .filter(FeedbackItem::id.eq(report_id))
        .update_values(values! { "external_refs->pr_url": &url.0 })
        .await?;

    Ok(())
}

#[cfg(test)]
mod tests {
    use laravel::model::create;
    use laravel::testing::prelude::*;

    use super::*;
    use crate::models::{FeedbackItem, Priority, Status};
    use crate::support::create;

    #[test]
    fn an_https_address_with_a_host_is_safe() {
        for address in [
            "https://github.com/o/r/pull/5",
            "HTTPS://git.example.com:8443/o/r/-/merge_requests/5?tab=files#note_1",
        ] {
            assert_eq!(
                address.parse(),
                Ok(PullRequestUrl(address.to_owned())),
                "{address}"
            );
        }
    }

    #[test]
    fn any_other_address_is_refused() {
        for address in [
            "https://github.com@evil.com/x",
            "https://github.com:443@evil.com/x",
            "http://github.com/o/r",
            "//github.com/o/r",
            "/o/r/pull/5",
            "javascript:alert(1)",
            "ftp://h/x",
            "https:///path",
            "https://",
            "https://:443/x",
            "https://github.com\\@evil.com/x",
            "https://github.com/o/r\n",
            "",
        ] {
            assert_eq!(
                address.parse::<PullRequestUrl>(),
                Err(UnsafeUrl),
                "{address}"
            );
        }
    }

    #[test]
    fn an_address_has_a_most_length() {
        let base = "https://github.com/acme/app/pull/";
        let address = |length: usize| base.to_owned() + &"1".repeat(length - base.len());

        assert!(address(2048).parse::<PullRequestUrl>().is_ok());
        assert!(address(2049).parse::<PullRequestUrl>().is_err());
        let title = base.to_owned() + &"ص".repeat(2048 - base.len());
        assert!(title.parse::<PullRequestUrl>().is_ok());
    }

    #[laravel::test(app = create)]
    async fn a_second_link_replaces_the_first_and_nothing_else() -> laravel::Result<()> {
        let [new, other] = [
            FeedbackItem::factory().create().await?,
            FeedbackItem::factory().create().await?,
        ];
        let known = create!(FeedbackItem::factory() {
            status: Status::InProgress,
            priority: Priority::High,
            external_refs: json!({ "ticket": { "number": 3 } }),
        })
        .await?;

        for number in ["1", "2"] {
            let url = format!("https://github.com/o/r/pull/{number}").parse()?;
            link(new.id, &url).await?;
            link(known.id, &url).await?;
        }

        assert_eq!(
            new.fresh().await?.unwrap().external_refs,
            Some(json!({ "pr_url": "https://github.com/o/r/pull/2" }))
        );
        let known = known.fresh().await?.unwrap();
        assert_eq!(
            known.external_refs,
            Some(json!({
                "ticket": { "number": 3 },
                "pr_url": "https://github.com/o/r/pull/2",
            }))
        );
        assert_eq!(known.status, Status::InProgress);
        assert_eq!(known.priority, Some(Priority::High));
        assert_eq!(other.fresh().await?.unwrap().external_refs, None);
        Ok(())
    }
}

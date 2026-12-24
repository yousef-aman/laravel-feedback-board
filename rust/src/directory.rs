use std::collections::HashMap;
use std::marker::PhantomData;
use std::pin::Pin;

use laravel::db;
use laravel::http::Request;
use serde::de::DeserializeOwned;
use serde_json::Value;

use crate::current_user::CurrentUser;
use crate::person::{FeedbackUser, Person};
use crate::settings::Settings;

type Answer<'a, T> = Pin<Box<dyn Future<Output = laravel::Result<T>> + Send + 'a>>;

// Only the provider knows the type of the application's users.
pub trait Directory: Send + Sync {
    fn current<'a>(&'a self, request: &'a Request) -> Answer<'a, Option<CurrentUser>>;

    #[cfg_attr(
        not(test),
        expect(dead_code, reason = "the conversation of a report names its authors")
    )]
    fn people(&self, ids: Vec<String>) -> Answer<'_, HashMap<String, Person>>;
}

// Someone whom a row names, as the application knows them now.
pub async fn find(kind: &str, id: &str) -> laravel::Result<Option<CurrentUser>> {
    if kind != laravel::config().section::<Settings>().user_type {
        return Ok(None);
    }

    let directory = laravel::resolve::<dyn Directory>().await?;
    let mut people = directory.people(vec![id.to_owned()]).await?;

    Ok(people.remove(id).map(|person| CurrentUser {
        kind: kind.to_owned(),
        id: id.to_owned(),
        person,
    }))
}

pub struct Users<U>(PhantomData<fn() -> U>);

impl<U> Copy for Users<U> {}

impl<U> Clone for Users<U> {
    fn clone(&self) -> Self {
        *self
    }
}

impl<U> Users<U> {
    pub const fn new() -> Self {
        Self(PhantomData)
    }
}

impl<U: FeedbackUser> Directory for Users<U> {
    fn current<'a>(&'a self, request: &'a Request) -> Answer<'a, Option<CurrentUser>> {
        Box::pin(async move {
            Ok(request.user::<U>().await?.map(|user| CurrentUser {
                kind: laravel::config().section::<Settings>().user_type.clone(),
                id: user.auth_id().to_string(),
                person: user.feedback_person(),
            }))
        })
    }

    fn people(&self, ids: Vec<String>) -> Answer<'_, HashMap<String, Person>> {
        Box::pin(async move {
            let keys: Vec<U::Key> = ids.iter().filter_map(|id| key_from(id)).collect();
            if keys.is_empty() {
                return Ok(HashMap::new());
            }

            let mut query = db::table(U::META.table).filter(U::META.key.expr().is_in(keys));
            if let Some(connection) = U::META.connection {
                query = query.connection(connection);
            }

            Ok(query
                .get::<U>()
                .await?
                .into_iter()
                .map(|user| (user.auth_id().to_string(), user.feedback_person()))
                .collect())
        })
    }
}

// A number isn't a JSON string, and every other kind of ID is.
fn key_from<K: DeserializeOwned>(id: &str) -> Option<K> {
    serde_json::from_value(Value::from(id))
        .or_else(|_| serde_json::from_str(id))
        .ok()
}

#[cfg(test)]
mod tests {
    use laravel::Application;
    use laravel::model::create;
    use laravel::str::Uuid;

    use super::*;
    use crate::FeedbackBoard;
    use crate::support::{Account, Member, User, create, host};

    fn with_members() -> Application {
        host(FeedbackBoard::<Member>::new()).create()
    }

    fn with_accounts() -> Application {
        host(FeedbackBoard::<Account>::new()).create()
    }

    async fn names<U: FeedbackUser>(ids: &[&str]) -> laravel::Result<HashMap<String, String>> {
        let people = Users::<U>::new()
            .people(ids.iter().map(ToString::to_string).collect())
            .await?;

        Ok(people
            .into_iter()
            .map(|(id, person)| (id, person.name))
            .collect())
    }

    #[laravel::test(app = create)]
    async fn people_are_found_by_a_number() -> laravel::Result<()> {
        let [omar, lena] = [
            User::factory().create().await?,
            User::factory().create().await?,
        ];
        User::factory().create().await?;

        let names =
            names::<User>(&[&omar.id.to_string(), &lena.id.to_string(), "999999", "omar"]).await?;

        assert_eq!(
            names,
            HashMap::from([
                (omar.id.to_string(), omar.name),
                (lena.id.to_string(), lena.name)
            ])
        );
        Ok(())
    }

    #[laravel::test(app = with_members)]
    async fn people_are_found_by_a_uuid() -> laravel::Result<()> {
        let member = create!(Member {
            email: "member@app.test",
            password: "password"
        })
        .await?;

        let names =
            names::<Member>(&[&member.id.to_string(), &Uuid::max().to_string(), "7"]).await?;

        assert_eq!(
            names,
            HashMap::from([(member.id.to_string(), member.email)])
        );
        Ok(())
    }

    #[laravel::test(app = with_accounts)]
    async fn people_are_found_by_a_text() -> laravel::Result<()> {
        // A text that looks like a number is still a text.
        for code in ["RUH-01", "007"] {
            create!(Account {
                code,
                email: format!("{code}@app.test"),
                password: "password"
            })
            .await?;
        }

        let names = names::<Account>(&["RUH-01", "007", "7"]).await?;

        assert_eq!(names["RUH-01"], "RUH-01@app.test");
        assert_eq!(names["007"], "007@app.test");
        assert_eq!(names.len(), 2);
        Ok(())
    }
}

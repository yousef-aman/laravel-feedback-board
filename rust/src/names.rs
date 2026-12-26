use std::collections::{BTreeSet, HashMap};

use crate::directory::Directory;
use crate::person::Person;
use crate::settings::Settings;

// The kind and the id that a row has for a user of the application.
pub type Someone<'a> = (Option<&'a str>, Option<&'a str>);

// Everyone whom a document names, looked up together.
pub struct Names {
    kind: String,
    people: HashMap<String, Person>,
}

impl Names {
    pub async fn of<'a>(everyone: impl IntoIterator<Item = Someone<'a>>) -> laravel::Result<Self> {
        let kind = laravel::config().section::<Settings>().user_type.clone();
        let ids: BTreeSet<_> = everyone
            .into_iter()
            .filter(|(of, _)| *of == Some(&*kind))
            .filter_map(|(_, id)| id)
            .collect();
        let ids = ids.into_iter().map(str::to_owned).collect();
        let people = laravel::resolve::<dyn Directory>()
            .await?
            .people(ids)
            .await?;

        Ok(Self { kind, people })
    }

    pub fn person(&self, (kind, id): Someone<'_>) -> Option<&Person> {
        self.people
            .get(id?)
            .filter(|_| kind == Some(self.kind.as_str()))
    }

    // Someone whose account is gone still has a number.
    pub fn get(&self, someone: Someone<'_>) -> Option<String> {
        let (_, id) = someone;

        match self.person(someone).and_then(Person::label) {
            Some(label) => Some(label.to_owned()),
            None => id.map(|id| format!("#{id}")),
        }
    }
}

#[cfg(test)]
mod tests {
    use std::sync::Arc;
    use std::sync::atomic::{AtomicUsize, Ordering};

    use laravel::db;
    use laravel::model::create;

    use super::*;
    use crate::support::{User, create};

    #[laravel::test(app = create)]
    async fn someone_has_a_name_or_an_address_or_a_number() -> laravel::Result<()> {
        let [sara, nameless, blank] = [
            create!(User::factory() { name: "Sara" }).await?,
            create!(User::factory() { name: " ", email: "omar@app.test" }).await?,
            create!(User::factory() { name: "", email: "  " }).await?,
        ]
        .map(|user| user.id.to_string());
        let everyone = [
            (Some("user"), Some(&*sara)),
            (Some("user"), Some(&*nameless)),
            (Some("user"), Some(&*blank)),
            (Some("user"), Some("999999")),
            (Some("admin"), Some(&*sara)),
            (None, Some(&*sara)),
            (Some("user"), None),
            (None, None),
        ];

        let names = Names::of(everyone).await?;

        assert_eq!(
            everyone.map(|someone| names.get(someone)),
            [
                Some("Sara".to_owned()),
                Some("omar@app.test".to_owned()),
                Some(format!("#{blank}")),
                Some("#999999".to_owned()),
                Some(format!("#{sara}")),
                Some(format!("#{sara}")),
                None,
                None,
            ]
        );
        assert_eq!(
            everyone.map(|someone| names.person(someone).is_some()),
            [true, true, true, false, false, false, false, false]
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn everyone_is_looked_up_at_once() -> laravel::Result<()> {
        let users = User::factory().count(5).create().await?;
        let ids: Vec<_> = users.iter().map(|user| user.id.to_string()).collect();
        let queries: Arc<AtomicUsize> = Arc::default();
        db::listen({
            let queries = Arc::clone(&queries);
            move |_| {
                queries.fetch_add(1, Ordering::Relaxed);
            }
        });

        Names::of([
            (None, None),
            (Some("user"), None),
            (Some("admin"), Some("1")),
        ])
        .await?;
        assert_eq!(queries.load(Ordering::Relaxed), 0);

        Names::of(ids.iter().map(|id| (Some("user"), Some(&**id)))).await?;
        assert_eq!(queries.load(Ordering::Relaxed), 1);
        Ok(())
    }
}

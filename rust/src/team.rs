use sha2::{Digest, Sha256};

use crate::current_user::CurrentUser;
use crate::directory::Directory;
use crate::models::FeedbackRead;

// A developer who can work on a report.
pub struct Teammate {
    pub key: String,
    pub id: String,
    pub name: String,
}

// Those who hear about reports, those who opened the board, and the one who asks, by name.
pub async fn team(developer: &CurrentUser) -> laravel::Result<Vec<Teammate>> {
    let readers = FeedbackRead::query()
        .filter(FeedbackRead::feedback_item_id.is_null())
        .filter(FeedbackRead::reader_type.eq(&developer.kind))
        .distinct()
        .pluck(FeedbackRead::reader_id)
        .await?;
    let directory = laravel::resolve::<dyn Directory>().await?;
    let mut people = directory.people(readers).await?;
    people.extend(directory.known_developers().await?);
    people.insert(developer.id.clone(), developer.person.clone());

    let mut team: Vec<_> = people
        .into_iter()
        .filter(|(_, person)| person.is_developer)
        .map(|(id, person)| Teammate {
            key: key(&developer.kind, &id),
            name: person
                .label()
                .map_or_else(|| format!("#{id}"), str::to_owned),
            id,
        })
        .collect();
    team.sort_by_cached_key(|teammate| (teammate.name.to_lowercase(), teammate.id.clone()));

    Ok(team)
}

// Names someone on the wire, where the ids of users have no place.
pub fn key(kind: &str, id: &str) -> String {
    hex::encode(Sha256::digest(format!("{kind}:{id}")))
}

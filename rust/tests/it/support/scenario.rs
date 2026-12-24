use std::collections::HashMap;
use std::path::Path;

use laravel::Application;
use laravel::db::{self, AssertSqlSafe, Driver, values};
use laravel::model::create;
use laravel::storage::{self, FakeDisk};
use laravel::time::Timestamp;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};

use super::User;
use super::contract::recording;

/// Where the numbers of the history lines start that a comment leaves.
const REPLIED_FROM: i64 = 1000;

/// The data behind the recorded answers, in every table of the package.
pub struct Scenario {
    people: HashMap<String, User>,
    disk: FakeDisk,
}

impl Scenario {
    /// Fills the tables, and stops the clock at the moment of the recordings.
    pub async fn insert(app: &Application) -> laravel::Result<Self> {
        let rows = recording("scenario");
        for (table, last) in [
            ("feedback_items", last_id(&rows["reports"])),
            ("feedback_comments", last_id(&rows["comments"])),
            ("feedback_attachments", last_id(&rows["attachments"])),
            (
                "feedback_activities",
                REPLIED_FROM + last_id(&rows["comments"]),
            ),
            ("feedback_agent_keys", last_id(&rows["agent_keys"])),
            (
                "feedback_prepared_replies",
                last_id(&rows["prepared_replies"]),
            ),
        ] {
            count_from(table, last + 1).await?;
        }

        let mut people = HashMap::new();
        for person in rows["people"].as_array().unwrap() {
            let user = insert_person(person).await?;
            people.insert(person["key"].as_str().unwrap().to_owned(), user);
        }
        app.travel_to(time(&rows["now"]).unwrap());

        let scenario = Self {
            people,
            disk: storage::fake("local")?,
        };
        for row in rows["reports"].as_array().unwrap() {
            scenario.insert_report(row).await?;
        }
        for row in rows["comments"].as_array().unwrap() {
            scenario.insert_comment(row).await?;
        }
        for row in rows["attachments"].as_array().unwrap() {
            scenario.insert_attachment(row).await?;
        }
        for row in rows["activities"].as_array().unwrap() {
            scenario.insert_activity(row).await?;
        }
        for row in rows["agent_keys"].as_array().unwrap() {
            scenario.insert_agent_key(row).await?;
        }
        for row in rows["prepared_replies"].as_array().unwrap() {
            let key = rows["agent_keys"]
                .as_array()
                .unwrap()
                .iter()
                .find(|key| key["id"] == row["key"]);
            scenario.insert_prepared_reply(row, key.unwrap()).await?;
        }
        for row in rows["reads"].as_array().unwrap() {
            scenario.insert_read(row).await?;
        }

        Ok(scenario)
    }

    /// `omar` and `dana` are developers. `lena` and `yara` send reports.
    pub fn person(&self, key: &str) -> &User {
        &self.people[key]
    }

    async fn insert_report(&self, row: &Value) -> laravel::Result<()> {
        let reporter = row["reporter"].as_str().map(|key| self.person(key));
        let (reporter_type, reporter_id) = self.columns(&row["reporter"]);
        let (assignee_type, assignee_id) = self.columns(&row["assignee"]);
        let pull_request = row["pull_request"].as_str();

        db::table("feedback_items")
            .insert(values! {
                id: row["id"].as_i64(),
                project: "default",
                reporter_type: reporter_type,
                reporter_id: reporter_id,
                reporter_name: reporter.map(|user| &user.name),
                reporter_email: reporter.map(|user| &user.email),
                title: row["title"].as_str(),
                description: row["description"].as_str(),
                r#type: row["type"].as_str(),
                status: row["status"].as_str(),
                priority: row["priority"].as_str(),
                assignee_type: assignee_type,
                assignee_id: assignee_id,
                meta: meta(&row["context"]),
                external_refs: pull_request.map(|url| json!({ "pr_url": url })),
                resolved_at: time(&row["resolved_at"]),
                reporter_activity_at: time(&row["activity_at"]),
                reporter_read_at: time(&row["read_at"]),
                reporter_answer: row["answer"].as_str(),
                reporter_answered_at: time(&row["answered_at"]),
                created_at: time(&row["created_at"]),
                updated_at: time(&row["activity_at"]),
            })
            .await?;

        Ok(())
    }

    async fn insert_comment(&self, row: &Value) -> laravel::Result<()> {
        let (author_type, author_id) = self.columns(&row["author"]);

        db::table("feedback_comments")
            .insert(values! {
                id: row["id"].as_i64(),
                feedback_item_id: row["report"].as_i64(),
                author_type: author_type,
                author_id: &author_id,
                author_role: row["role"].as_str(),
                body: row["body"].as_str(),
                is_internal: row["internal"].as_bool(),
                created_at: time(&row["created_at"]),
                updated_at: time(&row["created_at"]),
            })
            .await?;
        db::table("feedback_activities")
            .insert(values! {
                id: row["id"].as_i64().map(|id| REPLIED_FROM + id),
                feedback_item_id: row["report"].as_i64(),
                actor_type: author_type,
                actor_id: author_id,
                action: "replied",
                properties: json!({ "is_internal": row["internal"] }),
                created_at: time(&row["created_at"]),
            })
            .await?;

        Ok(())
    }

    async fn insert_attachment(&self, row: &Value) -> laravel::Result<()> {
        let path = self
            .write(
                &row["report"],
                &format!("attachment-{}", row["id"]),
                &row["name"],
            )
            .await?;

        db::table("feedback_attachments")
            .insert(values! {
                id: row["id"].as_i64(),
                feedback_item_id: row["report"].as_i64(),
                feedback_comment_id: row["comment"].as_i64(),
                disk: "local",
                path: path,
                original_name: row["name"].as_str(),
                mime: row["mime"].as_str(),
                size: row["size"].as_i64(),
                created_at: time(&row["created_at"]),
                updated_at: time(&row["created_at"]),
            })
            .await?;

        Ok(())
    }

    async fn insert_activity(&self, row: &Value) -> laravel::Result<()> {
        let (actor_type, actor_id) = self.columns(&row["actor"]);
        let action = row["action"].as_str().unwrap();
        let (from, to) = match action {
            "created" | "status_changed" => (row["from"].as_str(), row["to"].as_str()),
            _ => (None, None),
        };
        let properties = match action {
            "assigned" | "unassigned" => {
                let (assignee_type, assignee_id) = self.columns(&row["assignee"]);
                Some(json!({ "assignee_type": assignee_type, "assignee_id": assignee_id }))
            }
            "priority_changed" | "type_changed" => {
                Some(json!({ "from": row["from"], "to": row["to"] }))
            }
            "reporter_reopened" => Some(json!({ "comment_id": row["comment"] })),
            _ => None,
        };

        db::table("feedback_activities")
            .insert(values! {
                id: row["id"].as_i64(),
                feedback_item_id: row["report"].as_i64(),
                actor_type: actor_type,
                actor_id: actor_id,
                action: if action == "unassigned" { "assigned" } else { action },
                from_status: from,
                to_status: to,
                properties: properties,
                created_at: time(&row["created_at"]),
            })
            .await?;

        Ok(())
    }

    async fn insert_agent_key(&self, row: &Value) -> laravel::Result<()> {
        let (owner_type, owner_id) = self.columns(&row["owner"]);
        let used_at = time(&row["last_used_at"]);

        db::table("feedback_agent_keys")
            .insert(values! {
                id: row["id"].as_i64(),
                owner_type: owner_type,
                owner_id: owner_id,
                name: row["name"].as_str(),
                level: row["level"].as_str(),
                key_hash: hex::encode(Sha256::digest(format!("contract key {}", row["id"]))),
                last_used_at: used_at,
                created_at: time(&row["created_at"]),
                updated_at: used_at.or(time(&row["created_at"])),
            })
            .await?;

        Ok(())
    }

    async fn insert_prepared_reply(&self, row: &Value, key: &Value) -> laravel::Result<()> {
        let (prepared_by_type, prepared_by_id) = self.columns(&key["owner"]);
        let (approved_by_type, approved_by_id) = self.columns(&row["approved_by"]);
        let approved_at = time(&row["approved_at"]);
        let sent_at = time(&row["sent_at"]);
        let image = &row["image"];
        let path = match image.is_null() {
            true => None,
            false => Some(
                self.write(
                    &row["report"],
                    &format!("prepared-{}", row["id"]),
                    &image["name"],
                )
                .await?,
            ),
        };

        db::table("feedback_prepared_replies")
            .insert(values! {
                id: row["id"].as_i64(),
                feedback_item_id: row["report"].as_i64(),
                outcome: row["outcome"].as_str(),
                body: row["body"].as_str(),
                state: row["state"].as_str(),
                agent_key_id: key["id"].as_i64(),
                agent_key_name: key["name"].as_str(),
                prepared_by_type: prepared_by_type,
                prepared_by_id: prepared_by_id,
                approved_via: approved_by_type.map(|_| "board"),
                approved_by_type: approved_by_type,
                approved_by_id: approved_by_id,
                approved_at: approved_at,
                sent_via: sent_at.map(|_| "board"),
                sent_at: sent_at,
                feedback_comment_id: row["comment"].as_i64(),
                image_disk: path.as_ref().map(|_| "local"),
                image_path: path,
                image_name: image["name"].as_str(),
                image_mime: image["mime"].as_str(),
                image_size: image["size"].as_i64(),
                created_at: time(&row["created_at"]),
                updated_at: approved_at.or(time(&row["created_at"])),
            })
            .await?;

        Ok(())
    }

    async fn insert_read(&self, row: &Value) -> laravel::Result<()> {
        let (reader_type, reader_id) = self.columns(&row["reader"]);

        db::table("feedback_reads")
            .insert(values! {
                feedback_item_id: row["report"].as_i64(),
                reader_type: reader_type,
                reader_id: reader_id,
                read_at: time(&row["read_at"]),
            })
            .await?;

        Ok(())
    }

    /// The two columns that name a person.
    fn columns(&self, key: &Value) -> (Option<&'static str>, Option<String>) {
        let person = key.as_str().map(|key| self.person(key));

        (
            person.map(|_| "user"),
            person.map(|person| person.id.to_string()),
        )
    }

    /// Puts a file on the disk, whose content is its name without the extension.
    async fn write(&self, report: &Value, stem: &str, name: &Value) -> laravel::Result<String> {
        let extension = Path::new(name.as_str().unwrap())
            .extension()
            .unwrap()
            .to_str()
            .unwrap();
        let path = format!("feedback-board/{report}/{stem}.{extension}");
        self.disk.put(&path, stem).await?;

        Ok(path)
    }
}

fn last_id(rows: &Value) -> i64 {
    let rows = rows.as_array().unwrap();

    rows.iter()
        .filter_map(|row| row["id"].as_i64())
        .max()
        .unwrap()
}

/// Chooses the number of a table's next row. The recordings have the numbers of a new database,
/// and a database server counts on from the rows of earlier tests.
async fn count_from(table: &str, id: i64) -> laravel::Result<()> {
    let connection = db::default_connection()?.outside_transaction();
    let statement = match connection.driver() {
        Driver::Postgres => {
            format!("select setval(pg_get_serial_sequence('{table}', 'id'), {id}, false)")
        }
        Driver::MySql | Driver::MariaDb => format!("alter table {table} auto_increment = {id}"),
        Driver::Sqlite => return Ok(()),
    };
    connection
        .query(AssertSqlSafe(statement))
        .statement()
        .await?;

    Ok(())
}

/// The recordings are of an application with two kinds of users, whose numbers overlap. Here they
/// are in one table, so the reporters get the numbers after the developers'.
async fn insert_person(person: &Value) -> laravel::Result<User> {
    let id = person["id"].as_i64().unwrap();
    let is_developer = person["developer"].as_bool().unwrap();

    create!(User {
        id: if is_developer { id } else { id + 2 },
        name: person["name"].as_str().unwrap(),
        email: person["email"].as_str().unwrap(),
        is_developer,
        can_report: true,
        password: "password",
    })
    .await
}

fn time(text: &Value) -> Option<Timestamp> {
    Some(text.as_str()?.parse().unwrap())
}

/// What the package keeps about the page of a report.
fn meta(context: &Value) -> Value {
    let code = context["code"]
        .as_str()
        .and_then(|code| code.rsplit_once(':'));
    let frontend = context["frontend_file"].as_str().map(Path::new);
    let technical = compact(json!({
        "page": {
            "route": { "name": context["route"] },
            "handler": code.map(|(file, line)| {
                json!({ "kind": "controller", "file": file, "line": line.parse::<u32>().unwrap() })
            }),
            "inertia": {
                "component": frontend.map(|file| file.file_stem().unwrap().to_str()),
                "file": frontend,
            },
        },
        "app": { "version": context["app_version"] },
    }));

    let mut meta = json!({
        "url": context["page_url"],
        "user_agent": context["browser"],
        "locale": context["locale"],
    });
    if technical != json!({}) {
        meta["context"] = technical;
        meta["context"]["v"] = json!(1);
    }

    compact(meta)
}

/// A document without its empty parts.
fn compact(document: Value) -> Value {
    let Value::Object(parts) = document else {
        return document;
    };

    parts
        .into_iter()
        .map(|(name, part)| (name, compact(part)))
        .filter(|(_, part)| !part.is_null() && *part != json!({}))
        .collect()
}

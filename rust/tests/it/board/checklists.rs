use laravel::db;
use laravel::testing::prelude::*;
use serde_json::Value;

use super::BOARD;
use super::desk::{Desk, ids_of_tasks};
use crate::support::create;

#[laravel::test(app = create)]
async fn a_checklist_is_added_named_and_deleted_with_its_tasks(
    app: Application,
) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let (now, _) = desk.add_checklist("Now", &["Ask", "Fix"]).await;
    let (later, _) = desk.add_checklist("Later", &[]).await;

    desk.change(&format!("/checklists/{now}"), json!({ "title": "First" }))
        .await
        .assert_ok()
        .assert_json_path("data.checklists.0.title", "First")
        .assert_json_path("data.checklists.1.title", "Later");
    for _ in 0..2 {
        desk.change(&format!("/checklists/{now}/delete"), json!({}))
            .await
            .assert_ok()
            .assert_json_path(
                "data.checklists",
                json!([{ "id": later, "title": "Later", "tasks": [] }]),
            );
    }

    app.assert_database_empty("feedback_tasks").await;
    // Only that the report was sent.
    app.assert_database_count("feedback_activities", 1).await;
    Ok(())
}

#[laravel::test(app = create)]
async fn a_new_task_is_the_last_and_changes_one_thing_at_a_time(
    app: Application,
) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let (_, tasks) = desk
        .add_checklist("Now", &["One", "Two", "Ask <b>Lena</b>"])
        .await;
    let last = tasks[2];

    for (change, text, done) in [
        (json!({}), "Ask <b>Lena</b>", false),
        (json!({ "done": true }), "Ask <b>Lena</b>", true),
        (json!({ "text": "Ask her" }), "Ask her", true),
        (json!({ "text": "Ask", "done": "0" }), "Ask", false),
    ] {
        desk.change(&format!("/tasks/{last}"), change)
            .await
            .assert_ok()
            .assert_json_path(
                "data.checklists.0.tasks.2",
                json!({ "id": last, "text": text, "done": done }),
            );
    }
    for _ in 0..2 {
        let deleted = desk
            .change(&format!("/tasks/{last}/delete"), json!({}))
            .await;

        deleted.assert_ok();
        let lists = &deleted.json()["data"]["checklists"];
        assert_eq!(ids_of_tasks(&lists[0]), tasks[..2]);
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn a_task_stays_where_it_was_dropped(app: Application) -> laravel::Result<()> {
    // The first of three tasks, and another list with two. A number above that is a task that is gone.
    for (to_the_other, above, below, now, later) in [
        (false, Some(2), Some(3), vec![2, 1, 3], vec![4, 5]),
        (false, Some(3), None, vec![2, 3, 1], vec![4, 5]),
        (false, None, Some(2), vec![1, 2, 3], vec![4, 5]),
        (true, None, Some(4), vec![2, 3], vec![1, 4, 5]),
        (true, Some(4), Some(5), vec![2, 3], vec![4, 1, 5]),
        (true, Some(6), Some(5), vec![2, 3], vec![4, 1, 5]),
        (true, Some(6), Some(7), vec![2, 3], vec![4, 5, 1]),
        (false, Some(1), Some(1), vec![2, 3, 1], vec![4, 5]),
    ] {
        let desk = Desk::new(&app).await?;
        let (list, tasks) = desk.add_checklist("Now", &["1", "2", "3"]).await;
        let (other, others) = desk.add_checklist("Later", &["4", "5"]).await;
        let gone = [others[1] + 1, others[1] + 2];
        let tasks = [tasks, others, gone.to_vec()].concat();
        let id = |number: usize| tasks[number - 1];

        let place = json!({
            "checklist": if to_the_other { other } else { list },
            "above": above.map(id),
            "below": below.map(id),
        });
        let moved = desk
            .change(&format!("/tasks/{}/move", id(1)), place.clone())
            .await;

        moved.assert_ok();
        let lists = &moved.json()["data"]["checklists"];
        let expected = [now, later].map(|list| list.into_iter().map(id).collect::<Vec<_>>());
        let actual = [&lists[0], &lists[1]].map(ids_of_tasks);
        assert_eq!(actual, expected, "{above:?} {below:?}");
    }
    Ok(())
}

#[laravel::test(app = create)]
async fn nothing_of_another_report_is_changed(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let (list, tasks) = desk.add_checklist("Mine", &["My task"]).await;
    let other = Desk::new(&app).await?;
    let (theirs, their_tasks) = other.add_checklist("Theirs", &["Their task"]).await;
    let (task, their_task) = (tasks[0], their_tasks[0]);
    let rows = async || -> laravel::Result<_> {
        let lists: Vec<(i64, String)> = db::table("feedback_checklists")
            .select(["id", "title"])
            .order_by("id")
            .get()
            .await?;
        let tasks: Vec<(i64, i64, String, bool, i64)> = db::table("feedback_tasks")
            .select(["id", "feedback_checklist_id", "text", "done", "position"])
            .order_by("id")
            .get()
            .await?;

        Ok((lists, tasks))
    };
    let before = rows().await?;

    for (path, body, status) in [
        (
            format!("/checklists/{theirs}"),
            json!({ "title": "A" }),
            409,
        ),
        (format!("/checklists/{theirs}/delete"), json!({}), 200),
        (
            format!("/checklists/{theirs}/tasks"),
            json!({ "text": "A" }),
            409,
        ),
        (format!("/tasks/{their_task}"), json!({ "done": true }), 409),
        (
            format!("/tasks/{task}/move"),
            json!({ "checklist": theirs }),
            409,
        ),
        (
            format!("/tasks/{their_task}/move"),
            json!({ "checklist": list }),
            409,
        ),
        (format!("/tasks/{their_task}/delete"), json!({}), 200),
    ] {
        let answer = desk.change(&path, body).await;

        answer
            .assert_status(status)
            .assert_json_path("data.id", desk.report)
            .assert_json_path("data.checklists.0.title", "Mine");
        if status == 409 {
            answer.assert_json_path("code", "gone").assert_json_path(
                "message",
                "Somebody else has changed this in the meantime. This is how it stands now.",
            );
        }
    }

    assert_eq!(rows().await?, before);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_checklist_and_a_task_need_words(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let (list, tasks) = desk.add_checklist("Now", &["Ask"]).await;
    let (list, task) = (
        format!("/checklists/{list}"),
        format!("/tasks/{}", tasks[0]),
    );

    for (path, field, most) in [
        ("/checklists", "title", 120),
        (&list, "title", 120),
        (&format!("{list}/tasks"), "text", 500),
        (&task, "text", 500),
    ] {
        for words in [
            json!(null),
            json!(" "),
            json!("a\0b"),
            json!("a".repeat(most + 1)),
        ] {
            desk.change(path, json!({ field: words }))
                .await
                .assert_invalid(&[field]);
        }
        desk.change(path, json!({ field: "ص".repeat(most) }))
            .await
            .assert_successful();
    }
    for done in [json!("maybe"), json!(null)] {
        desk.change(&task, json!({ "done": done }))
            .await
            .assert_invalid(&["done"]);
    }
    let nowhere = json!({ "above": null });
    desk.change(&format!("{task}/move"), nowhere)
        .await
        .assert_invalid(&["checklist"]);
    Ok(())
}

#[laravel::test(app = create)]
async fn a_card_shows_how_much_is_done(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    let on_the_card = async || -> Value {
        let board = app.get(BOARD).acting_as(&desk.omar).await.json();
        board["data"]["reports"][0]["tasks"].clone()
    };
    desk.add_checklist("Empty", &[]).await;
    assert_eq!(on_the_card().await, json!(null));

    let (_, tasks) = desk.add_checklist("Now", &["Ask", "Fix"]).await;
    desk.add_checklist("Later", &["Tell"]).await;
    desk.change(&format!("/tasks/{}", tasks[1]), json!({ "done": true }))
        .await
        .assert_ok();

    assert_eq!(on_the_card().await, json!({ "done": 1, "total": 3 }));
    Ok(())
}

use laravel::testing::prelude::*;

use super::desk::Desk;
use crate::support::without_agents;

#[laravel::test(app = without_agents)]
async fn no_reply_waits_while_agents_prepare_none(app: Application) -> laravel::Result<()> {
    let desk = Desk::new(&app).await?;
    desk.prepare("Fixed.").await?;

    assert_eq!(desk.open().await["prepared"], json!(null));
    for action in ["send", "approve", "edit", "discard"] {
        let decision = json!({ "fingerprint": "seen", "body": "Fixed." });

        desk.change(&format!("/prepared/{action}"), decision)
            .await
            .assert_status(409)
            .assert_json_path("code", "gone");
    }

    app.assert_database_has("feedback_prepared_replies", json!({ "state": "draft" }))
        .await;
    Ok(())
}

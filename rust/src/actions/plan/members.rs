use laravel::db;
use laravel::model::{FoundOrCreated, create};
use serde_json::json;

use super::Gone;
use crate::current_user::CurrentUser;
use crate::models::{ActivityAction, FeedbackActivity, FeedbackItem, FeedbackMember};
use crate::team::{self, Teammate};

// `key` is the one that the team has for them.
pub async fn add(report_id: i64, key: &str, user: &CurrentUser) -> laravel::Result<()> {
    let team = team::team(user).await?;
    let teammate = team.into_iter().find(|teammate| teammate.key == key);
    let Teammate { id, .. } = teammate.ok_or(Gone)?;

    db::transaction(async |_| {
        FeedbackItem::locked(report_id).await?;
        let member = FeedbackMember::first_or_create(
            FeedbackMember::feedback_item_id.eq(report_id)
                & FeedbackMember::member_type.eq(&user.kind)
                & FeedbackMember::member_id.eq(&id),
            create!(FeedbackMember {
                feedback_item_id: report_id,
                member_type: &user.kind,
                member_id: &id,
            }),
        )
        .found_or_created()
        .await?;
        if let FoundOrCreated::Created(member) = member {
            record(&member, ActivityAction::MemberAdded, user).await?;
        }

        Ok(())
    })
    .await
}

// Also someone who has left the team since.
pub async fn remove(report_id: i64, key: &str, user: &CurrentUser) -> laravel::Result<()> {
    db::transaction(async |_| {
        FeedbackItem::locked(report_id).await?;
        let members = FeedbackMember::query()
            .filter(FeedbackMember::feedback_item_id.eq(report_id))
            .get()
            .await?;
        let member = members.into_iter().find(|member| member.key() == key);
        if let Some(member) = member {
            record(&member, ActivityAction::MemberRemoved, user).await?;
            member.delete().await?;
        }

        Ok(())
    })
    .await
}

async fn record(
    member: &FeedbackMember,
    action: ActivityAction,
    user: &CurrentUser,
) -> laravel::Result<()> {
    create!(FeedbackActivity {
        feedback_item_id: member.feedback_item_id,
        actor_type: Some(&user.kind),
        actor_id: Some(&user.id),
        action,
        // The names of an assignment, so that both are read alike.
        properties: Some(json!({
            "assignee_type": member.member_type,
            "assignee_id": member.member_id,
        })),
    })
    .await?;

    Ok(())
}

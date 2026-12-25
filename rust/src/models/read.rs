use laravel::db::Condition;
use laravel::model::{create, model, row};
use laravel::time::Timestamp;

use crate::current_user::CurrentUser;

#[model]
pub struct FeedbackRead {
    pub id: i64,
    // `None` is for the first time that a developer opened the board.
    pub feedback_item_id: Option<i64>,
    pub reader_type: String,
    pub reader_id: String,
    pub read_at: Timestamp,
}

impl FeedbackRead {
    pub fn of(reader: &CurrentUser) -> Condition {
        Self::reader_type.eq(&reader.kind) & Self::reader_id.eq(&reader.id)
    }

    // What came before a developer opened the board for the first time isn't new to them.
    pub async fn start(reader: &CurrentUser) -> laravel::Result<Timestamp> {
        let first = Self::query()
            .filter(Self::of(reader))
            .filter(Self::feedback_item_id.is_null())
            .min(Self::read_at)
            .await?;
        if let Some(first) = first {
            return Ok(first);
        }

        // Two first requests at once both leave a row, and the earlier one counts.
        let now = laravel::now().timestamp();
        create!(FeedbackRead {
            reader_type: &reader.kind,
            reader_id: &reader.id,
            read_at: now,
        })
        .await?;

        Ok(now)
    }

    pub async fn mark(report_id: i64, reader: &CurrentUser) -> laravel::Result<()> {
        let read = row!([FeedbackRead {
            feedback_item_id: Some(report_id),
            reader_type: &reader.kind,
            reader_id: &reader.id,
            read_at: laravel::now(),
        }]);
        Self::upsert(
            read,
            (Self::reader_type, Self::reader_id, Self::feedback_item_id),
            [Self::read_at],
        )
        .await?;

        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use laravel::testing::prelude::*;

    use super::*;
    use crate::factories::developer;
    use crate::models::FeedbackItem;
    use crate::support::create;

    #[laravel::test(app = create)]
    async fn the_first_visit_of_each_developer_is_kept(app: Application) -> laravel::Result<()> {
        app.freeze_second();
        let [omar, dana] = [developer().await?, developer().await?];
        let other_kind = CurrentUser {
            kind: "admin".to_owned(),
            ..omar.clone()
        };
        let first = laravel::now().timestamp();
        assert_eq!(FeedbackRead::start(&omar).await?, first);

        app.travel(1.hours());

        assert_eq!(FeedbackRead::start(&omar).await?, first);
        let now = laravel::now().timestamp();
        assert_eq!(FeedbackRead::start(&dana).await?, now);
        assert_eq!(FeedbackRead::start(&other_kind).await?, now);
        assert_eq!(FeedbackRead::query().count().await?, 3);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn the_earlier_of_two_first_requests_counts(app: Application) -> laravel::Result<()> {
        app.freeze_second();
        let omar = developer().await?;
        let now = laravel::now().timestamp();
        for read_at in [now + 1.seconds(), now, now + 2.seconds()] {
            create!(FeedbackRead {
                reader_type: &omar.kind,
                reader_id: &omar.id,
                read_at,
            })
            .await?;
        }

        assert_eq!(FeedbackRead::start(&omar).await?, now);
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn a_developer_has_one_read_of_each_report(app: Application) -> laravel::Result<()> {
        app.freeze_second();
        let [omar, dana] = [developer().await?, developer().await?];
        let [first, second] = [
            FeedbackItem::factory().create().await?,
            FeedbackItem::factory().create().await?,
        ];
        let start = FeedbackRead::start(&omar).await?;
        FeedbackRead::mark(first.id, &omar).await?;

        app.travel(1.minutes());
        FeedbackRead::mark(first.id, &omar).await?;
        FeedbackRead::mark(second.id, &omar).await?;
        app.travel(1.minutes());
        FeedbackRead::mark(first.id, &dana).await?;

        let reads: Vec<_> = FeedbackRead::query()
            .order_by(FeedbackRead::id)
            .get()
            .await?
            .into_iter()
            .map(|read| {
                let seconds = (read.read_at - start).as_secs();
                (read.feedback_item_id, read.reader_id, seconds)
            })
            .collect();
        assert_eq!(
            reads,
            [
                (None, omar.id.clone(), 0),
                (Some(first.id), omar.id.clone(), 60),
                (Some(second.id), omar.id, 60),
                (Some(first.id), dana.id, 120),
            ]
        );
        Ok(())
    }

    #[laravel::test(app = create)]
    async fn the_reads_of_a_deleted_report_go_with_it() -> laravel::Result<()> {
        let omar = developer().await?;
        let report = FeedbackItem::factory().create().await?;
        FeedbackRead::start(&omar).await?;
        FeedbackRead::mark(report.id, &omar).await?;

        report.delete().await?;

        // The first visit stays.
        let reads = FeedbackRead::all().await?;
        assert_eq!(reads.len(), 1);
        assert_eq!(reads[0].feedback_item_id, None);
        Ok(())
    }
}

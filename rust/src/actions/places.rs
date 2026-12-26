use std::cmp::Reverse;

use laravel::db::{self, col, values};
use laravel::time::Timestamp;

use crate::models::Status;

// In microseconds, as a report without a position stands at the time it was sent.
const STEP: i64 = 1000;

// Where a developer put a card in its column: right below one card, or else right above another.
// With neither, the report stands where it stood last, or at its date.
#[derive(Clone, Copy, Default)]
pub struct Place {
    pub above: Option<i64>,
    pub below: Option<i64>,
}

#[derive(db::FromRow)]
struct Card {
    id: i64,
    board_position: Option<i64>,
    created_at: Timestamp,
}

impl Card {
    fn position(&self) -> i64 {
        position(self.board_position, self.created_at)
    }
}

pub fn position(set: Option<i64>, sent: Timestamp) -> i64 {
    set.unwrap_or_else(|| sent.as_microsecond())
}

impl Place {
    pub fn is_given(self) -> bool {
        self.above.is_some() || self.below.is_some()
    }

    // The transaction of the caller has locked the report.
    pub async fn take(self, report_id: i64, column: Status) -> laravel::Result<()> {
        if !self.is_given() {
            return Ok(());
        }
        let mut others: Vec<Card> = db::table("feedback_items")
            .select(["id", "board_position", "created_at"])
            .filter(col("status").eq(column))
            .filter(col("id").ne(report_id))
            .order_by(col("created_at").desc())
            .order_by(col("id").desc())
            .get()
            .await?;
        others.sort_by_key(|card| Reverse(card.position()));
        let Some(index) = self.index(&others) else {
            return Ok(());
        };

        let lower = others.get(index).map(Card::position);
        let upper = index.checked_sub(1).map(|index| others[index].position());
        let mut position = match (upper, lower) {
            (Some(upper), Some(lower)) if upper - lower > 1 => lower + (upper - lower) / 2,
            (Some(upper), _) => upper - STEP,
            (None, lower) => {
                let now = laravel::now().timestamp().as_microsecond();
                lower.map_or(now, |lower| now.max(lower + STEP))
            }
        };
        set_position(report_id, position).await?;

        // There was no room between the two, so what is below moves down as far as needed.
        for other in &others[index..] {
            if other.position() < position {
                break;
            }
            position -= STEP;
            set_position(other.id, position).await?;
        }

        Ok(())
    }

    // `None` when neither card is in the column any more.
    fn index(self, others: &[Card]) -> Option<usize> {
        let at = |id: Option<i64>| others.iter().position(|other| Some(other.id) == id);

        at(self.above)
            .map(|above| above + 1)
            .or_else(|| at(self.below))
    }
}

// The `updated_at` of the report stays.
async fn set_position(report_id: i64, position: i64) -> laravel::Result<()> {
    db::table("feedback_items")
        .filter(col("id").eq(report_id))
        .update(values! { board_position: position })
        .await?;

    Ok(())
}

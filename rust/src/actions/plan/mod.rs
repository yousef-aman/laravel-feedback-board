pub mod checklists;
pub mod due_date;
pub mod labels;
pub mod members;

// Someone else deleted it, or it belongs to another report.
#[derive(Debug, thiserror::Error, laravel::errors::Status)]
#[error("What was to change is no longer there.")]
#[status(409)]
pub struct Gone;

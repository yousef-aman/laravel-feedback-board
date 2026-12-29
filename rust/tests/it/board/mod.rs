mod access;
mod changes;
mod checklists;
mod comments;
pub mod desk;
mod moves;
mod places;
mod plan;
mod prepared_images;
#[cfg(feature = "mcp")]
mod prepared_replies;
#[cfg(feature = "mcp")]
mod recorded;
mod without_agents;

pub const BOARD: &str = "/feedback-board/api/v1/board";

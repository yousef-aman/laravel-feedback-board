mod access;
mod changes;
mod comments;
mod desk;
mod moves;
mod prepared_images;
#[cfg(feature = "mcp")]
mod prepared_replies;
#[cfg(feature = "mcp")]
mod recorded;
mod without_agents;

const BOARD: &str = "/feedback-board/api/v1/board";

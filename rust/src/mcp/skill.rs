use rmcp::model::{
    ReadResourceResult, Resource, ResourceContents, Skill, SkillFrontmatter, SkillResource,
    SkillResources,
};
use sha2::{Digest, Sha256};

pub const URI: &str = "skill://feedback-board-reports/SKILL.md";

const TEXT: &str = include_str!("../../resources/skills/feedback-board-reports/SKILL.md");
const TYPE: &str = "text/markdown";

// What the file says about itself, in its first lines.
const NAME: &str = "feedback-board-reports";
const DESCRIPTION: &str = "Use when asked to fix, look at, or work on a feedback report, or to go through the open reports, in an app that uses Feedback Board.";

pub fn skill() -> Skill {
    let digest = format!("sha256:{}", hex::encode(Sha256::digest(TEXT)));
    let file = SkillResource::new(URI, digest, TEXT.len() as u64);

    Skill::new(
        URI,
        SkillFrontmatter::new(NAME, DESCRIPTION),
        SkillResources::Files(vec![file]),
    )
}

pub fn resource() -> Resource {
    Resource::new(URI, NAME)
        .with_title(NAME)
        .with_description(DESCRIPTION)
        .with_mime_type(TYPE)
}

pub fn contents() -> ReadResourceResult {
    ReadResourceResult::new(vec![ResourceContents::text(TEXT, URI).with_mime_type(TYPE)])
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_skill_is_described_as_in_its_file() {
        let first_lines = format!("---\nname: {NAME}\ndescription: {DESCRIPTION}\n---\n");

        assert!(TEXT.starts_with(&first_lines));
    }
}

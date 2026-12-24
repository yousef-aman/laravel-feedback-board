use laravel::prelude::*;
use laravel::process::Process;

// Whether a commit is part of the code in the working directory, or nothing when git can't tell.
pub async fn contains(commit: &str) -> Option<bool> {
    let is_commit = matches!(commit.len(), 40 | 64)
        && commit
            .bytes()
            .all(|byte| matches!(byte, b'0'..=b'9' | b'a'..=b'f'));
    if !is_commit {
        return None;
    }

    match git(&["merge-base", "--is-ancestor", commit, "HEAD"])
        .await?
        .0
    {
        0 => Some(true),
        1 => Some(false),
        // A commit that this repository doesn't know yet isn't part of it either.
        _ => {
            let (code, output) = git(&["rev-parse", "--is-inside-work-tree"]).await?;
            (code == 0 && output.trim() == "true").then_some(false)
        }
    }
}

async fn git(arguments: &[&str]) -> Option<(i32, String)> {
    let command = [&["git"], arguments].concat();
    let result = Process::new(command)
        .timeout(10.seconds())
        .run()
        .await
        .ok()?;

    Some((result.exit_code()?, result.output().to_string()))
}

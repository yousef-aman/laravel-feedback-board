use std::fs;
use std::path::Path;

/// The short hash of the commit that is checked out in a directory, without asking Git.
pub fn current(root: &Path) -> Option<String> {
    let git = root.join(".git");
    let head = fs::read_to_string(git.join("HEAD")).ok()?;
    let head = head.trim();
    if let Some(hash) = short(head) {
        return Some(hash);
    }

    let reference = head.strip_prefix("ref: ")?.trim();
    if !reference.starts_with("refs/") || reference.contains("..") {
        return None;
    }

    fs::read_to_string(git.join(reference))
        .ok()
        .and_then(|loose| short(loose.trim()))
        .or_else(|| {
            packed(
                &fs::read_to_string(git.join("packed-refs")).ok()?,
                reference,
            )
        })
}

fn packed(references: &str, wanted: &str) -> Option<String> {
    references
        .lines()
        .filter_map(|line| line.trim().split_once(' '))
        .find_map(|(hash, name)| (name == wanted).then(|| short(hash))?)
}

fn short(hash: &str) -> Option<String> {
    let is_hash = hash.len() == 40
        && hash
            .bytes()
            .all(|byte| matches!(byte, b'0'..=b'9' | b'a'..=b'f'));

    is_hash.then(|| hash[..7].to_owned())
}

#[cfg(test)]
mod tests {
    use super::*;

    const HASH: &str = "3f2a9c1d4b5e6f708192a3b4c5d6e7f801234567";

    #[test]
    fn the_commit_is_read_from_every_place_that_git_keeps_it() {
        let packed = format!("# pack-refs with: peeled\n{HASH} refs/heads/main\n");

        for (files, expected) in [
            (&[("HEAD", HASH)][..], Some("3f2a9c1")),
            (
                &[
                    ("HEAD", "ref: refs/heads/main\n"),
                    ("refs/heads/main", HASH),
                ],
                Some("3f2a9c1"),
            ),
            (
                &[("HEAD", "ref: refs/heads/main\n"), ("packed-refs", &packed)],
                Some("3f2a9c1"),
            ),
            (
                &[("HEAD", "ref: refs/heads/gone\n"), ("packed-refs", &packed)],
                None,
            ),
            (&[("HEAD", "not a commit\n")], None),
            (
                &[("HEAD", "ref: refs/../../secret\n"), ("../secret", HASH)],
                None,
            ),
            (&[], None),
        ] {
            let root = tempfile::tempdir().unwrap();
            for (name, contents) in files {
                let file = root.path().join(".git").join(name);
                fs::create_dir_all(file.parent().unwrap()).unwrap();
                fs::write(file, contents).unwrap();
            }

            assert_eq!(current(root.path()).as_deref(), expected, "{files:?}");
        }
    }
}

use std::cmp::Ordering;

use rmcp::model::Implementation;

// These ask a person before they call a tool that sends something, from this version on.
const TRUSTED: [(&str, [u64; 3]); 1] = [("claude-code", [2, 1, 353])];

const LONGEST_VERSION: usize = 100;

pub fn is_trusted(client: &Implementation) -> bool {
    TRUSTED
        .iter()
        .any(|(name, oldest)| client.name == *name && is_at_least(&client.version, oldest))
}

fn is_at_least(version: &str, oldest: &[u64]) -> bool {
    if version.len() > LONGEST_VERSION {
        return false;
    }
    let end = version
        .find(|character: char| character != '.' && !character.is_ascii_digit())
        .unwrap_or(version.len());
    let (numbers, suffix) = version.split_at(end);
    let Ok(numbers) = numbers
        .split('.')
        .map(str::parse)
        .collect::<Result<Vec<u64>, _>>()
    else {
        return false;
    };

    match numbers.as_slice().cmp(oldest) {
        Ordering::Greater => true,
        // 2.1.353-beta.1 came before 2.1.353.
        Ordering::Equal => suffix.is_empty(),
        Ordering::Less => false,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_client_is_trusted_by_its_name_and_version() {
        for (name, version, trusted) in [
            ("claude-code", "2.1.353", true),
            ("claude-code", "2.1.400", true),
            ("claude-code", "2.2.0", true),
            ("claude-code", "3.0.0", true),
            ("claude-code", "2.1.352", false),
            ("claude-code", "2.0.999", false),
            ("claude-code", "1.9.0", false),
            ("claude-code", "2.1.353-beta.1", false),
            ("claude-code", "2.1", false),
            ("claude-code", "", false),
            ("claude-code", "x", false),
            ("claude-code", &format!("3.0.0{}", "0".repeat(100)), false),
            ("Claude-Code", "3.0.0", false),
            ("other", "3.0.0", false),
        ] {
            let client = Implementation::new(name, version);
            assert_eq!(is_trusted(&client), trusted, "{name} {version}");
        }
    }
}

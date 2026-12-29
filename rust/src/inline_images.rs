use std::sync::LazyLock;

use regex::Regex;

static MENTION: LazyLock<Regex> =
    LazyLock::new(|| Regex::new("image:([a-z0-9]{8,32})").expect("the pattern is a constant"));

// The keys of the pictures that a text names, wherever they stand: only the picture of a key that is
// nowhere may go.
pub fn mentioned(text: &str) -> Vec<&str> {
    MENTION
        .captures_iter(text)
        .filter_map(|mention| Some(mention.get(1)?.as_str()))
        .collect()
}

#[cfg(test)]
mod tests {
    use super::mentioned;

    #[test]
    fn a_picture_is_mentioned_wherever_its_key_stands() {
        assert_eq!(
            mentioned("![a](image:abcd1234) `image:efgh5678`\nimage:short [b](image:ijkl9012mnop)"),
            ["abcd1234", "efgh5678", "ijkl9012mnop"]
        );
        assert!(mentioned("![a](https://example.com/abcd1234)").is_empty());
    }
}

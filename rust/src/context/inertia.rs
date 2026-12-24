use std::path::Path;

use tokio::fs;

const PAGES: &str = "resources/js/pages";
const EXTENSIONS: [&str; 6] = ["tsx", "jsx", "vue", "svelte", "ts", "js"];

/// The file of an Inertia page, from the root of the application. The name comes from a browser,
/// so it only finds a file that is one of the pages.
pub async fn page_file(root: &Path, component: &str) -> Option<String> {
    if !is_component(component) {
        return None;
    }

    let root = fs::canonicalize(root).await.ok()?;
    for extension in EXTENSIONS {
        let Ok(file) =
            fs::canonicalize(root.join(format!("{PAGES}/{component}.{extension}"))).await
        else {
            continue;
        };
        if let Ok(file) = file.strip_prefix(&root) {
            return Some(file.to_string_lossy().replace('\\', "/"));
        }
    }

    None
}

fn is_component(name: &str) -> bool {
    name.len() <= 255
        && name
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'_' | b'.' | b'/' | b'-'))
        && name.split('/').all(|part| !matches!(part, "" | "." | ".."))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[tokio::test]
    async fn only_a_page_of_the_application_is_found() {
        let root = Path::new(concat!(env!("CARGO_MANIFEST_DIR"), "/tests/host"));

        assert_eq!(
            page_file(root, "settings/profile").await.as_deref(),
            Some("resources/js/pages/settings/profile.tsx")
        );
        for name in [
            "",
            "settings/missing",
            "settings/profile.tsx",
            "/settings/profile",
            "settings//profile",
            "./settings/profile",
            "settings/../../../../src/lib",
            "settings\\profile",
            "a b",
            "ملف",
            &"a".repeat(256),
        ] {
            assert_eq!(page_file(root, name).await, None, "{name}");
        }
    }
}

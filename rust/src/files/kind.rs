use std::io;

use laravel::http::UploadedFile;
use tokio::fs::File;
use tokio::io::AsyncReadExt;

/// The pictures that browsers show, with the only type that each extension may have.
pub const IMAGES: [(&str, &str); 7] = [
    ("jpg", "image/jpeg"),
    ("jpeg", "image/jpeg"),
    ("png", "image/png"),
    ("gif", "image/gif"),
    ("webp", "image/webp"),
    ("jfif", "image/jpeg"),
    ("jpe", "image/jpeg"),
];

const TEXTS: [&str; 2] = ["txt", "log"];

/// The bytes that say whether a file is a text.
const SAMPLE: u64 = 8192;

/// Whether a file is a picture that is safe to show. A browser goes by the type or by the name, so
/// both have to say the same.
pub fn is_image(mime: Option<&str>, name: &str) -> bool {
    let extension = name.rsplit_once('.').map(|(_, extension)| extension);

    IMAGES.iter().any(|(image, only)| {
        extension.is_some_and(|extension| extension.eq_ignore_ascii_case(image))
            && mime.is_some_and(|mime| mime.eq_ignore_ascii_case(only))
    })
}

/// The content type of a file, or `None` for an empty file and for one of a type that isn't allowed.
/// The content decides: the name of a file can lie.
pub async fn allowed_type(file: &UploadedFile, allowed: &[String]) -> io::Result<Option<String>> {
    let allows = |extension: &str| {
        allowed
            .iter()
            .any(|allowed| usual(allowed) == usual(extension))
    };

    if file.size() == 0 {
        return Ok(None);
    }

    // An SVG picture is XML too, so for XML the name is needed.
    if let Some((extension, mime)) = file.extension().zip(file.content_type())
        && (extension != "xml" || allows("xml"))
    {
        return Ok(allows(extension).then(|| mime.to_owned()));
    }

    let Some(named) = file.client_extension().map(str::to_lowercase) else {
        return Ok(None);
    };
    let is_text = is_text(file).await?;
    let is_other = infer::is_supported(usual(&named)) || (TEXTS.contains(&&*named) && !is_text);
    if is_other || !allows(&named) {
        return Ok(None);
    }

    let mime = if is_text {
        "text/plain"
    } else {
        "application/octet-stream"
    };

    Ok(Some(mime.to_owned()))
}

/// The usual one of the extensions of a type.
fn usual(extension: &str) -> &str {
    match extension {
        "jpeg" | "jfif" | "jpe" => "jpg",
        "tiff" => "tif",
        "heic" => "heif",
        "htm" => "html",
        _ => extension,
    }
}

/// Only UTF-16 has zeros in its texts, and it starts with a mark.
async fn is_text(file: &UploadedFile) -> io::Result<bool> {
    let mut sample = Vec::new();
    File::open(file.path())
        .await?
        .take(SAMPLE)
        .read_to_end(&mut sample)
        .await?;

    Ok(!sample.contains(&0) || sample.starts_with(b"\xFF\xFE") || sample.starts_with(b"\xFE\xFF"))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_type_and_the_name_of_a_picture_agree() {
        for (mime, name, expected) in [
            (Some("image/png"), "photo.png", true),
            (Some("image/jpeg"), "photo.JPG", true),
            (Some("IMAGE/JPEG"), "photo.jfif", true),
            (Some("image/jpeg"), "photo.png", false),
            (Some("text/html"), "page.png", false),
            (Some("image/svg+xml"), "logo.svg", false),
            (Some("application/pdf"), "invoice.pdf", false),
            (Some("image/png"), "png", false),
            (None, "photo.png", false),
        ] {
            assert_eq!(is_image(mime, name), expected, "{name}");
        }
    }
}

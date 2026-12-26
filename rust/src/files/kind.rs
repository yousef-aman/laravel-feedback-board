use std::io;

use laravel::http::UploadedFile;
use tokio::fs::File;
use tokio::io::AsyncReadExt;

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

const TEXT_SAMPLE: u64 = 8192;

// A browser goes by the type or by the name, so both have to say the same.
pub fn is_image(mime: Option<&str>, name: &str) -> bool {
    let extension = name.rsplit_once('.').map(|(_, extension)| extension);

    IMAGES.iter().any(|(image, only)| {
        extension.is_some_and(|extension| extension.eq_ignore_ascii_case(image))
            && mime.is_some_and(|mime| mime.eq_ignore_ascii_case(only))
    })
}

#[derive(Debug)]
pub struct Kind {
    pub extension: String,
    pub mime: String,
}

// The content decides, because the name of a file can lie.
pub async fn allowed_kind(
    file: &UploadedFile,
    allowed: &[impl AsRef<str>],
) -> io::Result<Option<Kind>> {
    let find = |extension: &str| {
        allowed
            .iter()
            .map(AsRef::as_ref)
            .find(|allowed| usual(allowed) == usual(extension))
    };

    if file.size() == 0 {
        return Ok(None);
    }

    // An SVG picture is XML too, so for XML the name is needed.
    if let Some((extension, mime)) = file.extension().zip(file.content_type())
        && (extension != "xml" || find("xml").is_some())
    {
        return Ok(find(extension).map(|_| Kind {
            extension: extension.to_owned(),
            mime: mime.to_owned(),
        }));
    }

    let Some(named) = file.client_extension().map(str::to_lowercase) else {
        return Ok(None);
    };
    let is_text = is_text(file).await?;
    let is_other = infer::is_supported(usual(&named)) || (TEXTS.contains(&&*named) && !is_text);
    let Some(extension) = find(&named).filter(|_| !is_other) else {
        return Ok(None);
    };

    let mime = if is_text {
        "text/plain"
    } else {
        "application/octet-stream"
    };

    Ok(Some(Kind {
        extension: extension.to_owned(),
        mime: mime.to_owned(),
    }))
}

fn usual(extension: &str) -> &str {
    match extension {
        "jpeg" | "jfif" | "jpe" => "jpg",
        "tiff" => "tif",
        "heic" => "heif",
        "htm" => "html",
        _ => extension,
    }
}

// Only UTF-16 has zeros in its texts, and it starts with a mark.
async fn is_text(file: &UploadedFile) -> io::Result<bool> {
    let mut sample = Vec::new();
    File::open(file.path())
        .await?
        .take(TEXT_SAMPLE)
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

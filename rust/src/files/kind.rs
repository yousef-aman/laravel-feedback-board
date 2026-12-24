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

/// Whether a file is a picture that is safe to show. A browser goes by the type or by the name, so
/// both have to say the same.
pub fn is_image(mime: Option<&str>, name: &str) -> bool {
    let extension = name.rsplit_once('.').map(|(_, extension)| extension);

    IMAGES.iter().any(|(image, only)| {
        extension.is_some_and(|extension| extension.eq_ignore_ascii_case(image))
            && mime.is_some_and(|mime| mime.eq_ignore_ascii_case(only))
    })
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

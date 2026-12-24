mod jpeg;
mod png;
mod webp;

const REMOVABLE: [&str; 3] = ["image/jpeg", "image/png", "image/webp"];

pub fn is_removable(mime: &str) -> bool {
    REMOVABLE.contains(&mime)
}

// The picture itself is copied as it is, because drawing it again would lose quality.
pub fn remove(picture: &[u8]) -> Option<Vec<u8>> {
    jpeg::remove(picture)
        .or_else(|| png::remove(picture))
        .or_else(|| webp::remove(picture))
}

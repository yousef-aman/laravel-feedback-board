//! Removes the location, the camera, comments, and thumbnails from pictures. The picture itself is
//! copied as it is, without a loss of quality.

mod jpeg;
mod png;
mod webp;

const REMOVABLE: [&str; 3] = ["image/jpeg", "image/png", "image/webp"];

pub fn is_removable(mime: &str) -> bool {
    REMOVABLE.contains(&mime)
}

/// The picture without its metadata, or `None` for bytes that are damaged or not a picture.
pub fn remove(picture: &[u8]) -> Option<Vec<u8>> {
    jpeg::remove(picture)
        .or_else(|| png::remove(picture))
        .or_else(|| webp::remove(picture))
}

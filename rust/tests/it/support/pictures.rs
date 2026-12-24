/// A picture of one pixel.
pub const PNG: &[u8] = b"\x89PNG\r\n\x1A\n\0\0\0\x0DIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1F\x15\xC4\x89\0\0\0\x0DIDATx\xDAcd\xF8\xCFP\x0F\0\x03\x86\x01\x80Z4}k\0\0\0\0IEND\xAEB`\x82";

/// What a camera wrote into [`JPEG`].
pub const LOCATION: &[u8] = b"GPS 24.7136N 46.6753E";

pub const JPEG: &[u8] = b"\xFF\xD8\xFF\xE1\0\x1DExif\0\0GPS 24.7136N 46.6753E\xFF\xDA\0\x08\x01\x01\0\0\x3F\0pixels\xFF\xD9";

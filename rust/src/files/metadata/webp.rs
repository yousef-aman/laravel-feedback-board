/// The chunks of the picture itself, of its animation, and of its colours.
const KEPT: [&[u8; 4]; 7] = [
    b"VP8 ", b"VP8L", b"VP8X", b"ANIM", b"ANMF", b"ALPH", b"ICCP",
];

/// The bits of the extended header that announce EXIF and XMP chunks.
const ANNOUNCED: u8 = 0x0C;

pub fn remove(picture: &[u8]) -> Option<Vec<u8>> {
    let (length, content) = picture.strip_prefix(b"RIFF")?.split_first_chunk()?;
    let length = usize::try_from(u32::from_le_bytes(*length)).ok()?;
    let mut rest = content
        .get(..length)
        .unwrap_or(content)
        .strip_prefix(b"WEBP")?;
    let mut clean = b"WEBP".to_vec();

    while let Some((header, after)) = rest.split_first_chunk::<8>() {
        let (name, length) = header.split_first_chunk()?;
        let length = usize::try_from(u32::from_le_bytes(*length.first_chunk()?)).ok()?;
        let (data, after) = after.split_at_checked(length)?;
        // Every chunk starts at an even place.
        let padding = length % 2;
        rest = after.get(padding..).unwrap_or_default();

        if KEPT.contains(&name) {
            clean.extend(header);
            let start = clean.len();
            clean.extend(data);
            clean.resize(clean.len() + padding, 0);
            if name == b"VP8X" && !data.is_empty() {
                clean[start] &= !ANNOUNCED;
            }
        }
    }

    if clean.len() == 4 {
        return None;
    }
    let length = u32::try_from(clean.len()).ok()?.to_le_bytes();

    Some([b"RIFF", &length[..], &clean].concat())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn chunk(name: &[u8; 4], data: &[u8]) -> Vec<u8> {
        let length = u32::try_from(data.len()).unwrap().to_le_bytes();
        let padding = &[0; 1][..data.len() % 2];

        [&name[..], &length, data, padding].concat()
    }

    fn webp(chunks: &[Vec<u8>]) -> Vec<u8> {
        let content = [&b"WEBP"[..], &chunks.concat()].concat();
        let length = u32::try_from(content.len()).unwrap().to_le_bytes();

        [&b"RIFF"[..], &length, &content].concat()
    }

    #[test]
    fn metadata_goes_and_nothing_announces_it() {
        let header = |flags: u8| chunk(b"VP8X", &[flags, 0, 0, 0, 0, 0, 0, 0, 0, 0]);
        let picture = chunk(b"VP8 ", b"pixels!");
        let dirty = webp(&[
            header(0x3C),
            picture.clone(),
            chunk(b"EXIF", b"GPS"),
            chunk(b"XMP ", b"GPS"),
            chunk(b"what", b"GPS"),
        ]);

        assert_eq!(remove(&dirty).unwrap(), webp(&[header(0x30), picture]));
    }

    #[test]
    fn what_follows_the_picture_goes() {
        let picture = webp(&[chunk(b"VP8L", b"pixels")]);

        assert_eq!(remove(&[&picture[..], b"GPS"].concat()).unwrap(), picture);
    }

    #[test]
    fn damaged_bytes_are_left_alone() {
        for bytes in [
            &b""[..],
            b"RIFF",
            b"RIFF\x04\0\0\0WEBP",
            b"RIFF\x04\0\0\0WAVE",
            b"RIFF\x10\0\0\0WEBPVP8 \xFF\0\0\0ab",
            b"RIFF\xFF\xFF\xFF\xFFWEBPVP8 \xFF\xFF\xFF\xFF",
        ] {
            assert_eq!(remove(bytes), None, "{bytes:?}");
        }
    }
}

const SIGNATURE: &[u8] = b"\x89PNG\r\n\x1A\n";

/// The optional chunks that change how a picture looks.
const KEPT: [&[u8; 4]; 16] = [
    b"tRNS", b"gAMA", b"cHRM", b"sRGB", b"iCCP", b"sBIT", b"cICP", b"mDCV", b"cLLI", b"bKGD",
    b"pHYs", b"sPLT", b"hIST", b"acTL", b"fcTL", b"fdAT",
];

/// The bytes of a chunk around its data: its length, its name, and a checksum.
const FRAME: usize = 12;

pub fn remove(picture: &[u8]) -> Option<Vec<u8>> {
    let mut rest = picture.strip_prefix(SIGNATURE)?;
    let mut clean = SIGNATURE.to_vec();

    loop {
        let (length, name) = rest.first_chunk::<8>()?.split_first_chunk()?;
        let length = usize::try_from(u32::from_be_bytes(*length)).ok()?;
        let (chunk, after) = rest.split_at_checked(length.checked_add(FRAME)?)?;
        rest = after;

        // A picture can't be read without the chunks that start with a capital letter.
        if name[0].is_ascii_uppercase() || KEPT.iter().any(|kept| *kept == name) {
            clean.extend(chunk);
        }
        if name == b"IEND" {
            return Some(clean);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn chunk(name: &[u8; 4], data: &[u8]) -> Vec<u8> {
        let length = u32::try_from(data.len()).unwrap().to_be_bytes();

        [&length[..], name, data, b"crc!"].concat()
    }

    fn png(extra: &[Vec<u8>]) -> Vec<u8> {
        [
            SIGNATURE.to_vec(),
            chunk(b"IHDR", &[0; 13]),
            extra.concat(),
            chunk(b"IDAT", b"pixels"),
            chunk(b"IEND", b""),
        ]
        .concat()
    }

    #[test]
    fn metadata_goes_and_the_picture_stays() {
        let density = chunk(b"pHYs", b"\0\0\x0B\x13\0\0\x0B\x13\x01");
        let mut dirty = png(&[
            chunk(b"eXIf", b"GPS"),
            chunk(b"tEXt", b"Comment\0GPS"),
            chunk(b"iTXt", b"XML:com.adobe.xmp\0\0\0\0\0GPS"),
            chunk(b"tIME", b"\x07\xEA\x0C\x18\0\0\0"),
            density.clone(),
        ]);
        dirty.extend(b"GPS");

        assert_eq!(remove(&dirty).unwrap(), png(&[density]));
    }

    #[test]
    fn damaged_bytes_are_left_alone() {
        let whole = png(&[]);

        for bytes in [
            &b""[..],
            b"GIF89a",
            SIGNATURE,
            b"\x89PNG\r\n\x1A\n\0\0\0\x0DIHDR",
            b"\x89PNG\r\n\x1A\n\xFF\xFF\xFF\xFFIHDR",
            &whole[..whole.len() - 1],
        ] {
            assert_eq!(remove(bytes), None);
        }
    }
}

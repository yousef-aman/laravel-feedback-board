const START: [u8; 2] = [0xFF, 0xD8];
const END: u8 = 0xD9;
const SCAN: u8 = 0xDA;
const JFIF: u8 = 0xE0;
const EXIF: u8 = 0xE1;
const PROFILE: u8 = 0xE2;
const ADOBE: u8 = 0xEE;
const COMMENT: u8 = 0xFE;

const ORIENTATION: u16 = 0x0112;

pub fn remove(picture: &[u8]) -> Option<Vec<u8>> {
    let mut rest = picture.strip_prefix(&START)?;
    let mut jfif = Vec::new();
    let mut orientation = None;
    let mut body = Vec::new();
    let mut has_scan = false;

    while let Some((marker, after)) = split_marker(rest) {
        // What follows the end is something else, such as the video of a motion photo.
        if marker == END {
            body.extend([0xFF, END]);
            break;
        }
        let Some((segment, after)) = split_segment(after) else {
            break;
        };
        rest = after;

        let payload = &segment[2..];
        match marker {
            JFIF => jfif = without_thumbnail(payload).unwrap_or(jfif),
            EXIF if payload.starts_with(b"Exif\0\0") => {
                orientation = orientation.or(orientation_in(&payload[6..]))
            }
            _ if is_kept(marker, payload) => {
                body.extend([0xFF, marker]);
                body.extend(segment);
            }
            _ => {}
        }

        if marker == SCAN {
            has_scan = true;
            let (scan, after) = split_scan(rest);
            body.extend(scan);
            rest = after;
        }
    }

    has_scan.then(|| {
        let upright = orientation.map(orientation_segment).unwrap_or_default();

        [START.to_vec(), jfif, upright, body].concat()
    })
}

/// Splits a marker from what follows it. Any number of fill bytes can be in front of it.
fn split_marker(bytes: &[u8]) -> Option<(u8, &[u8])> {
    let fill = bytes.iter().take_while(|&&byte| byte == 0xFF).count();
    let (&marker, after) = bytes[fill..].split_first()?;

    (fill > 0).then_some((marker, after))
}

/// Splits a segment, with the two bytes of its length, from what follows it.
fn split_segment(bytes: &[u8]) -> Option<(&[u8], &[u8])> {
    let length = usize::from(u16::from_be_bytes(*bytes.first_chunk()?));

    if length < 2 {
        None
    } else {
        bytes.split_at_checked(length)
    }
}

/// Splits the data of a picture from the next marker. A few markers belong to the data.
fn split_scan(bytes: &[u8]) -> (&[u8], &[u8]) {
    let end = bytes
        .windows(2)
        .position(|pair| pair[0] == 0xFF && !matches!(pair[1], 0x00 | 0xFF | 0xD0..=0xD7));

    bytes.split_at(end.unwrap_or(bytes.len()))
}

fn is_kept(marker: u8, payload: &[u8]) -> bool {
    match marker {
        PROFILE => payload.starts_with(b"ICC_PROFILE\0"),
        // It says how the colours are stored: without it, they come out wrong.
        ADOBE => payload.starts_with(b"Adobe"),
        COMMENT | 0xE0..=0xEF => false,
        _ => true,
    }
}

fn without_thumbnail(payload: &[u8]) -> Option<Vec<u8>> {
    let density = payload.strip_prefix(b"JFIF\0")?.first_chunk::<7>()?;

    Some([&[0xFF, JFIF, 0, 16], &b"JFIF\0"[..], density, &[0, 0]].concat())
}

/// How the camera was held, if it wasn't upright.
fn orientation_in(tiff: &[u8]) -> Option<u8> {
    let is_big_endian = match tiff.get(..2)? {
        b"MM" => true,
        b"II" => false,
        _ => return None,
    };
    let short = |at: usize| {
        let bytes = *tiff.get(at..)?.first_chunk()?;
        Some(if is_big_endian {
            u16::from_be_bytes(bytes)
        } else {
            u16::from_le_bytes(bytes)
        })
    };
    let long = |at: usize| {
        let bytes = *tiff.get(at..)?.first_chunk()?;
        Some(if is_big_endian {
            u32::from_be_bytes(bytes)
        } else {
            u32::from_le_bytes(bytes)
        })
    };

    let directory = usize::try_from(long(4)?).ok()?;
    let count = usize::from(short(directory)?);
    let entry = (0..count)
        .map(|index| directory + 2 + index * 12)
        .find(|&entry| short(entry) == Some(ORIENTATION))?;

    u8::try_from(short(entry + 8)?)
        .ok()
        .filter(|orientation| (2..=8).contains(orientation))
}

/// The smallest EXIF segment, so that the photo of a phone still stands upright.
fn orientation_segment(orientation: u8) -> Vec<u8> {
    let mut segment = vec![0xFF, EXIF, 0, 34];
    segment.extend(b"Exif\0\0MM\0\x2A\0\0\0\x08");
    segment.extend(b"\0\x01\x01\x12\0\x03\0\0\0\x01");
    segment.extend([0, orientation, 0, 0, 0, 0, 0, 0]);

    segment
}

#[cfg(test)]
mod tests {
    use super::*;

    const SECRET: &[u8] = b"GPS 24.7136N 46.6753E";

    fn segment(marker: u8, payload: &[u8]) -> Vec<u8> {
        let length = u16::try_from(payload.len() + 2).unwrap().to_be_bytes();

        [&[0xFF, marker], &length[..], payload].concat()
    }

    /// EXIF data with an orientation, then bytes that stand for the location.
    fn exif(orientation: u8, is_big_endian: bool) -> Vec<u8> {
        let tiff: [&[u8]; 3] = if is_big_endian {
            [
                b"MM\0\x2A\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0",
                &[orientation],
                b"\0\0\0\0\0\0",
            ]
        } else {
            [
                b"II\x2A\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0",
                &[orientation],
                b"\0\0\0\0\0\0\0",
            ]
        };

        [b"Exif\0\0", &tiff.concat()[..], SECRET].concat()
    }

    /// A picture's own segments: a table, a frame, and two scans with a restart marker in the first.
    fn picture() -> Vec<u8> {
        [
            segment(0xDB, &[1; 65]),
            segment(0xC2, b"\x08\0\x18\0\x28\x03"),
            segment(SCAN, b"\x01\x01\0\0\x3F\0"),
            b"first\xFF\0scan\xFF\xD0data".to_vec(),
            segment(0xC4, &[2; 20]),
            segment(SCAN, b"\x01\x02\0\0\x3F\0"),
            b"second scan".to_vec(),
        ]
        .concat()
    }

    fn jpeg(segments: &[Vec<u8>]) -> Vec<u8> {
        [&START[..], &segments.concat(), &picture(), &[0xFF, END]].concat()
    }

    fn contains(bytes: &[u8], wanted: &[u8]) -> bool {
        bytes.windows(wanted.len()).any(|window| window == wanted)
    }

    #[test]
    fn every_kind_of_metadata_goes_and_the_picture_stays() {
        let dirty = jpeg(&[
            segment(EXIF, &exif(1, true)),
            segment(EXIF, &[b"http://ns.adobe.com/xap/1.0/\0", SECRET].concat()),
            segment(PROFILE, &[b"MPF\0", SECRET].concat()),
            segment(0xED, &[b"Photoshop 3.0\0", SECRET].concat()),
            segment(COMMENT, SECRET),
        ]);

        assert_eq!(remove(&dirty).unwrap(), jpeg(&[]));
    }

    #[test]
    fn a_photo_stays_upright() {
        for is_big_endian in [true, false] {
            let photo = jpeg(&[
                segment(EXIF, &exif(6, is_big_endian)),
                segment(EXIF, &exif(3, true)),
            ]);
            let clean = remove(&photo).unwrap();

            assert_eq!(clean, jpeg(&[orientation_segment(6)]));
            assert_eq!(orientation_in(&clean[12..]), Some(6));
        }
    }

    #[test]
    fn an_orientation_that_makes_no_sense_is_dropped() {
        for tiff in [
            &b""[..],
            b"MM",
            b"XX\0\x2A\0\0\0\x08",
            b"MM\0\x2A\xFF\xFF\xFF\xFF",
            b"MM\0\x2A\0\0\0\x08\xFF\xFF\x01\x12",
            &exif(9, true)[6..],
            &exif(0, false)[6..],
        ] {
            assert_eq!(orientation_in(tiff), None, "{tiff:?}");
        }
    }

    #[test]
    fn colours_stay_and_a_thumbnail_goes() {
        let profile = segment(PROFILE, b"ICC_PROFILE\0\x01\x01profile");
        let adobe = segment(ADOBE, b"Adobe\0\x64\0\0\0\0\x01");
        let jfif = |thumbnail: &[u8], size: u8| {
            segment(
                JFIF,
                &[
                    &b"JFIF\0\x01\x01\0\0\x01\0\x01"[..],
                    &[size, size],
                    thumbnail,
                ]
                .concat(),
            )
        };

        let clean = remove(&jpeg(&[jfif(b"TTT", 1), profile.clone(), adobe.clone()])).unwrap();

        assert_eq!(clean, jpeg(&[jfif(b"", 0), profile, adobe]));
    }

    #[test]
    fn what_follows_the_picture_goes() {
        let motion_photo = [&jpeg(&[])[..], b"ftypmp42", SECRET].concat();

        assert_eq!(remove(&motion_photo).unwrap(), jpeg(&[]));
    }

    #[test]
    fn a_picture_without_an_end_keeps_what_it_has() {
        let whole = jpeg(&[segment(COMMENT, SECRET)]);
        let cut = remove(&whole[..whole.len() - 5]).unwrap();

        assert!(!contains(&cut, SECRET));
        assert!(jpeg(&[]).starts_with(&cut));
    }

    #[test]
    fn bytes_without_a_picture_are_left_alone() {
        for bytes in [
            &b""[..],
            b"hello",
            b"\xFF\xD8\xFF\xE1\x40\0Exif",
            b"\xFF\xD8\xFF\xD9",
            b"\xFF\xD8\xFF\xDA\0\x01",
        ] {
            assert_eq!(remove(bytes), None, "{bytes:?}");
        }
    }

    #[test]
    fn a_file_full_of_markers_is_read_in_one_pass() {
        let head = [&START[..], &segment(SCAN, b"\x01\x01\0\0\x3F\0")].concat();
        let started = std::time::Instant::now();

        assert!(remove(&[head, vec![0xFF; 4_000_000]].concat()).is_some());
        assert!(started.elapsed().as_secs() < 2);
    }
}

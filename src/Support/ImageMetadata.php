<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

/** Removes EXIF, GPS, XMP, comments and thumbnails from JPEG, PNG and WebP bytes, without re-encoding the picture. */
final class ImageMetadata
{
    public const MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    private const PNG = "\x89PNG\r\n\x1A\n";

    private const PNG_CHUNKS = [
        'tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'sBIT', 'cICP', 'mDCV', 'cLLI', 'bKGD', 'pHYs', 'sPLT', 'hIST', 'acTL', 'fcTL', 'fdAT',
    ];

    private const WEBP_CHUNKS = ['VP8 ', 'VP8L', 'VP8X', 'ANIM', 'ANMF', 'ALPH', 'ICCP'];

    /** The bytes come back unchanged when they are not one of the three formats, or are too damaged to read. */
    public static function strip(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => self::jpeg($bytes),
            str_starts_with($bytes, self::PNG) => self::png($bytes),
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => self::webp($bytes),
            default => null,
        } ?? $bytes;
    }

    private static function jpeg(string $bytes): ?string
    {
        $length = strlen($bytes);
        $jfif = $body = '';
        $orientation = 1;
        $scanned = $ended = false;
        $at = 2;

        while ($at < $length && ! $ended) {
            $fill = strspn($bytes, "\xFF", $at);
            $at += $fill;

            if ($fill === 0 || $at >= $length) {
                break;
            }

            $marker = ord($bytes[$at++]);

            // Whatever follows the end is not this picture: a motion photo's video, a second image.
            if ($marker === 0xD9) {
                $ended = true;

                break;
            }

            if ($at + 2 > $length || ($size = unpack('n', $bytes, $at)[1]) < 2 || $at + $size > $length) {
                break;
            }

            $payload = substr($bytes, $at + 2, $size - 2);
            $segment = "\xFF".chr($marker).substr($bytes, $at, $size);
            $at += $size;

            if ($marker === 0xE0) {
                if (str_starts_with($payload, "JFIF\0") && strlen($payload) >= 14) {
                    $jfif = "\xFF\xE0\0\x10".substr($payload, 0, 12)."\0\0";
                }
            } elseif ($marker === 0xE1 && str_starts_with($payload, "Exif\0\0")) {
                $orientation = $orientation === 1 ? self::orientation(substr($payload, 6)) : $orientation;
            } elseif (self::keepsSegment($marker, $payload)) {
                $body .= $segment;
            }

            if ($marker === 0xDA) {
                $scanned = true;
                $end = preg_match('/\xFF[^\x00\xFF\xD0-\xD7]/', $bytes, $match, PREG_OFFSET_CAPTURE, $at) === 1 ? $match[0][1] : $length;
                $body .= substr($bytes, $at, $end - $at);
                $at = $end;
            }
        }

        if (! $scanned) {
            return null;
        }

        return "\xFF\xD8".$jfif.self::orientationSegment($orientation).$body.($ended ? "\xFF\xD9" : '');
    }

    private static function keepsSegment(int $marker, string $payload): bool
    {
        return match (true) {
            $marker === 0xE2 => str_starts_with($payload, "ICC_PROFILE\0"),
            // Adobe's segment says how the colours are stored; without it they come out wrong.
            $marker === 0xEE => str_starts_with($payload, 'Adobe'),
            default => $marker !== 0xFE && ($marker < 0xE0 || $marker > 0xEF),
        };
    }

    private static function orientation(string $tiff): int
    {
        $formats = ['MM' => ['n', 'N'], 'II' => ['v', 'V']][substr($tiff, 0, 2)] ?? null;
        $length = strlen($tiff);

        if ($formats === null || $length < 8) {
            return 1;
        }

        [$short, $long] = $formats;
        $at = unpack($long, $tiff, 4)[1];

        if ($at + 2 > $length) {
            return 1;
        }

        $entries = unpack($short, $tiff, $at)[1];

        for ($entry = $at + 2; $entries > 0 && $entry + 12 <= $length; $entry += 12, $entries--) {
            if (unpack($short, $tiff, $entry)[1] === 0x0112) {
                $value = unpack($short, $tiff, $entry + 8)[1];

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /** An EXIF segment that holds the orientation alone, so a phone's photo still shows upright. */
    private static function orientationSegment(int $orientation): string
    {
        if ($orientation === 1) {
            return '';
        }

        $payload = "Exif\0\0MM".pack('nNnnnNnnN', 42, 8, 1, 0x0112, 3, 1, $orientation, 0, 0);

        return "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
    }

    private static function png(string $bytes): ?string
    {
        $length = strlen($bytes);
        $out = self::PNG;
        $at = 8;

        while ($at + 12 <= $length) {
            $size = unpack('N', $bytes, $at)[1] + 12;
            $type = substr($bytes, $at + 4, 4);

            if ($at + $size > $length) {
                return null;
            }

            // An uppercase first letter marks a chunk the picture cannot be read without.
            if (ctype_upper($type[0]) || in_array($type, self::PNG_CHUNKS, true)) {
                $out .= substr($bytes, $at, $size);
            }

            if ($type === 'IEND') {
                return $out;
            }

            $at += $size;
        }

        return null;
    }

    private static function webp(string $bytes): ?string
    {
        $end = min(strlen($bytes), 8 + unpack('V', $bytes, 4)[1]);
        $body = 'WEBP';
        $at = 12;

        while ($at + 8 <= $end) {
            $type = substr($bytes, $at, 4);
            $size = unpack('V', $bytes, $at + 4)[1];

            if ($at + 8 + $size > $end) {
                return null;
            }

            if (in_array($type, self::WEBP_CHUNKS, true)) {
                $data = substr($bytes, $at + 8, $size);

                if ($type === 'VP8X' && $size > 0) {
                    $data[0] = chr(ord($data[0]) & ~0x0C); // the flags that announce EXIF and XMP
                }

                $body .= $type.pack('V', $size).$data.($size % 2 ? "\0" : '');
            }

            $at += 8 + $size + $size % 2;
        }

        return $body === 'WEBP' ? null : 'RIFF'.pack('V', strlen($body)).$body;
    }
}

<?php

use YousefAman\FeedbackBoard\Support\ImageMetadata;

const SECRET = 'GPS 24.7136N 46.6753E';

function jpegSegment(int $marker, string $payload): string
{
    return "\xFF".chr($marker).pack('n', strlen($payload) + 2).$payload;
}

/** An EXIF payload: an orientation in IFD0, then free bytes that stand for the GPS data. */
function exif(int $orientation, string $order = 'MM'): string
{
    [$short, $long] = $order === 'MM' ? ['n', 'N'] : ['v', 'V'];

    return "Exif\0\0".$order.pack($short, 42).pack($long, 8).pack($short, 1)
        .pack($short, 0x0112).pack($short, 3).pack($long, 1).pack($short, $orientation).pack($short, 0)
        .pack($long, 0).SECRET;
}

function plainJpeg(bool $progressive = false): string
{
    $image = imagecreatetruecolor(40, 24);
    imagefilledrectangle($image, 5, 5, 30, 18, imagecolorallocate($image, 200, 30, 90));
    imageinterlace($image, $progressive);
    ob_start();
    imagejpeg($image, null, 90);

    return ob_get_clean();
}

function jpegWith(string $segments, bool $progressive = false): string
{
    return "\xFF\xD8".$segments.substr(plainJpeg($progressive), 2);
}

function pixels(string $bytes): string
{
    $image = imagecreatefromstring($bytes);
    $out = '';

    for ($x = 0; $x < imagesx($image); $x++) {
        for ($y = 0; $y < imagesy($image); $y++) {
            $out .= pack('N', imagecolorat($image, $x, $y));
        }
    }

    return imagesx($image).'x'.imagesy($image).':'.md5($out);
}

function pngChunk(string $type, string $data): string
{
    return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
}

function plainPng(): string
{
    $image = imagecreatetruecolor(12, 9);
    imagefilledrectangle($image, 2, 2, 8, 6, imagecolorallocate($image, 10, 180, 90));
    ob_start();
    imagepng($image);

    return ob_get_clean();
}

function webpChunk(string $type, string $data): string
{
    return $type.pack('V', strlen($data)).$data.(strlen($data) % 2 ? "\0" : '');
}

it('removes every kind of JPEG metadata and keeps the picture', function (bool $progressive) {
    $jpeg = jpegWith(
        jpegSegment(0xE1, exif(1))
        .jpegSegment(0xE1, "http://ns.adobe.com/xap/1.0/\0<x>".SECRET.'</x>')
        .jpegSegment(0xE2, "MPF\0".SECRET)
        .jpegSegment(0xED, "Photoshop 3.0\0".SECRET)
        .jpegSegment(0xFE, SECRET),
        $progressive,
    );

    $clean = ImageMetadata::strip($jpeg);

    expect($clean)->not->toContain('GPS')->not->toContain('Exif')
        ->and(pixels($clean))->toBe(pixels($jpeg));
})->with(['baseline' => false, 'progressive' => true]);

it('keeps a JPEG upright', function (string $order) {
    $clean = ImageMetadata::strip(jpegWith(jpegSegment(0xE1, exif(6, $order))));

    expect($clean)->not->toContain('GPS')
        ->and(substr_count($clean, "Exif\0\0"))->toBe(1)
        ->and(exif_read_data('data://image/jpeg;base64,'.base64_encode($clean))['Orientation'])->toBe(6);
})->with(['MM', 'II'])->skip(! function_exists('exif_read_data'), 'Needs ext-exif to read the result back.');

it('drops what follows the end of a JPEG, such as a motion photo', function () {
    $clean = ImageMetadata::strip(plainJpeg().'ftypmp42'.SECRET);

    expect($clean)->not->toContain('GPS')->toEndWith("\xFF\xD9");
});

it('keeps the colour profile and drops an embedded thumbnail', function () {
    $icc = jpegSegment(0xE2, "ICC_PROFILE\0\x01\x01profile");
    $jfif = jpegSegment(0xE0, "JFIF\0\x01\x01\0\0\x01\0\x01\x01\x02".str_repeat('T', 6));

    $clean = ImageMetadata::strip("\xFF\xD8".$jfif.$icc.substr(plainJpeg(), 2));

    expect($clean)->toContain($icc)->not->toContain('TTTTTT');
});

it('removes PNG metadata and keeps the picture', function () {
    $png = plainPng();
    $dirty = substr($png, 0, 33)
        .pngChunk('eXIf', substr(exif(1), 6)).pngChunk('tEXt', "Comment\0".SECRET).pngChunk('iTXt', "XML:com.adobe.xmp\0\0\0\0\0".SECRET)
        .pngChunk('tIME', "\x07\xEA\x0C\x18\0\0\0").pngChunk('pHYs', pack('NNC', 2835, 2835, 1))
        .substr($png, 33).SECRET;

    $clean = ImageMetadata::strip($dirty);

    expect($clean)->not->toContain('GPS')->not->toContain('tIME')->toContain('pHYs')
        ->and(pixels($clean))->toBe(pixels($png));
});

it('removes WebP metadata, clears its flags and corrects the size', function () {
    $image = substr(base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEADsD+JaQAA3AAAAAA'), 12);
    $body = 'WEBP'.webpChunk('VP8X', "\x0C\0\0\0".str_repeat("\0", 6)).$image.webpChunk('EXIF', SECRET).webpChunk('XMP ', SECRET);

    $clean = ImageMetadata::strip('RIFF'.pack('V', strlen($body)).$body);

    expect($clean)->not->toContain('GPS')
        ->and(ord($clean[20]))->toBe(0)
        ->and(unpack('V', $clean, 4)[1])->toBe(strlen($clean) - 8)
        ->and(getimagesizefromstring($clean)[0])->toBe(1);
});

it('returns anything it cannot read unchanged', function (string $bytes) {
    expect(ImageMetadata::strip($bytes))->toBe($bytes);
})->with([
    'empty' => '',
    'text' => 'hello',
    'gif' => "GIF89a\x01\0\x01\0\0\0\0;",
    'cut JPEG header' => "\xFF\xD8\xFF\xE1\x40\0Exif",
    'JPEG without a picture' => "\xFF\xD8\xFF\xD9",
    'cut PNG' => "\x89PNG\r\n\x1A\n\0\0\0\x0DIHDR",
    'cut WebP' => "RIFF\x10\0\0\0WEBPVP8 \xFF\0\0\0ab",
]);

it('reads a large JPEG full of marker bytes in linear time', function () {
    $sos = strpos(plainJpeg(), "\xFF\xDA");
    $head = substr(plainJpeg(), 0, $sos + 14);
    $start = microtime(true);

    ImageMetadata::strip($head.str_repeat("\xFF", 4_000_000)."\0");

    expect(microtime(true) - $start)->toBeLessThan(2.0);
});

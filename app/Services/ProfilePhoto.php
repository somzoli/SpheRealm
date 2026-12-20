<?php

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;

/** Turns an uploaded image into a picture the directory accepts. */
class ProfilePhoto
{
    private const SIZE = 400;

    /** Active Directory allows at most 100 KB in thumbnailPhoto. */
    private const MAX_BYTES = 100 * 1024;

    private const MAX_PIXELS = 50_000_000;

    /** Square JPEG, cropped from the middle. */
    public static function toJpeg(string $image): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new RuntimeException('The gd extension of PHP is needed to process pictures.');
        }
        [$width, $height] = @getimagesizefromstring($image) ?: throw new InvalidArgumentException('The file is not a readable image.');
        if ($width * $height > self::MAX_PIXELS) {
            throw new InvalidArgumentException('The image has too many pixels.');
        }
        ini_set('memory_limit', '1024M'); // an image needs about 5 bytes per pixel
        $source = @imagecreatefromstring($image) ?: throw new InvalidArgumentException('The file is not a readable image.');

        $side = min($width, $height);
        $size = min($side, self::SIZE);
        $photo = imagecreatetruecolor($size, $size);
        imagefill($photo, 0, 0, imagecolorallocate($photo, 255, 255, 255)); // JPEG has no transparency
        imagecopyresampled(
            $photo, $source, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $size, $size, $side, $side,
        );
        $photo = imagerotate($photo, self::rotation($image), 0);

        $quality = 90;
        do {
            ob_start();
            imagejpeg($photo, null, $quality);
            $jpeg = ob_get_clean();
            $quality -= 10;
        } while (strlen($jpeg) > self::MAX_BYTES && $quality > 0);

        return $jpeg;
    }

    /** Phones store photos sideways and note the orientation in the EXIF data. */
    private static function rotation(string $image): int
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($image, "\xFF\xD8")) {
            return 0;
        }
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $image);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        return [3 => 180, 6 => 270, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
    }
}

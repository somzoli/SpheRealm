<?php

namespace Tests\Unit;

use App\Services\ProfilePhoto;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ProfilePhotoTest extends TestCase
{
    public function test_image_becomes_a_small_square_jpeg(): void
    {
        $image = imagecreatetruecolor(1600, 900);
        for ($i = 0; $i < 40000; $i++) { // noise compresses badly
            imagefilledrectangle($image, $x = mt_rand(0, 1600), $y = mt_rand(0, 900), $x + 6, $y + 6, mt_rand(0, 0xFFFFFF));
        }
        ob_start();
        imagepng($image);
        $jpeg = ProfilePhoto::toJpeg(ob_get_clean());

        $info = getimagesizefromstring($jpeg);
        $this->assertSame([400, 400, 'image/jpeg'], [$info[0], $info[1], $info['mime']]);
        $this->assertLessThanOrEqual(100 * 1024, strlen($jpeg));
    }

    public function test_sideways_phone_photo_is_turned_upright(): void
    {
        $image = imagecreatetruecolor(100, 100);
        imagefilledrectangle($image, 0, 0, 49, 99, 0xFF0000); // the left half is red
        ob_start();
        imagejpeg($image, null, 100);
        $tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00";
        $exif = "\xFF\xE1".pack('n', strlen($tiff) + 8)."Exif\x00\x00".$tiff;
        $result = imagecreatefromstring(ProfilePhoto::toJpeg("\xFF\xD8".$exif.substr(ob_get_clean(), 2)));

        // Orientation 6: turned clockwise, so the left side becomes the top.
        $this->assertGreaterThan(200, imagecolorat($result, 50, 10) >> 16 & 0xFF);
        $this->assertLessThan(50, imagecolorat($result, 50, 90) >> 16 & 0xFF);
    }

    public function test_other_files_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ProfilePhoto::toJpeg('<?php echo 1;');
    }
}

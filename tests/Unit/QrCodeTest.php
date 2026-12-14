<?php

namespace Tests\Unit;

use App\Support\QrCode;
use chillerlan\QRCode\QRCode as QrReader;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class QrCodeTest extends TestCase
{
    public function test_it_generates_a_black_and_white_png_data_uri_that_decodes_to_the_payload(): void
    {
        $url = 'https://evidentia.us.es/certificados/verificar/ABCD-EFGH-JKMN';

        $dataUri = QrCode::pngDataUri($url);

        $this->assertStringStartsWith('data:image/png;base64,', $dataUri);

        $png = base64_decode(substr($dataUri, strlen('data:image/png;base64,')), true);
        $this->assertIsString($png);
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);

        $decoded = (new QrReader)->readFromBlob($png);
        $this->assertSame($url, (string) $decoded);

        // Pure black and white pixels with a white quiet zone so it prints cleanly in monochrome
        $image = imagecreatefromstring($png);
        $this->assertNotFalse($image);

        $width = imagesx($image);
        $height = imagesy($image);
        $this->assertSame($width, $height);

        $corner = imagecolorsforindex($image, imagecolorat($image, 0, 0));
        $this->assertSame([255, 255, 255], [$corner['red'], $corner['green'], $corner['blue']]);

        $colours = [];
        for ($y = 0; $y < $height; $y += 3) {
            for ($x = 0; $x < $width; $x += 3) {
                $rgb = imagecolorsforindex($image, imagecolorat($image, $x, $y));
                $colours[sprintf('#%02x%02x%02x', $rgb['red'], $rgb['green'], $rgb['blue'])] = true;
            }
        }
        imagedestroy($image);

        $palette = array_keys($colours);
        sort($palette);

        $this->assertSame(['#000000', '#ffffff'], $palette);
    }

    public function test_it_rejects_an_empty_payload(): void
    {
        $this->expectException(InvalidArgumentException::class);

        QrCode::pngDataUri('   ');
    }
}

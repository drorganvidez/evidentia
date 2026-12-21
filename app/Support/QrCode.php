<?php

namespace App\Support;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode as QRCodeGenerator;
use chillerlan\QRCode\QROptions;
use InvalidArgumentException;

/**
 * Generates high-contrast black-and-white QR codes on the server without external services,
 * encoded as PNG data URIs so dompdf and browsers render them reliably and they print cleanly in monochrome.
 */
final class QrCode
{
    public static function pngDataUri(string $payload, int $scale = 6): string
    {
        if (trim($payload) === '') {
            throw new InvalidArgumentException('The QR code payload cannot be empty.');
        }

        $options = new QROptions;
        $options->outputInterface = QRGdImagePNG::class;
        $options->eccLevel = EccLevel::M;
        $options->scale = $scale;
        $options->quietzoneSize = 4;
        $options->imageTransparent = false;
        $options->bgColor = [255, 255, 255];
        $options->drawLightModules = true;
        $options->outputBase64 = true;

        return (new QRCodeGenerator($options))->render($payload);
    }
}

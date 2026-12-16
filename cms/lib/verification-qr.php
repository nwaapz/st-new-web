<?php
declare(strict_types=1);

require_once __DIR__ . '/site-base.php';
require_once __DIR__ . '/tcpdf/tcpdf_barcodes_2d.php';

function verification_public_url(string $code): string
{
    return cms_public_site_base() . '/verification.php?code=' . rawurlencode($code);
}

function verification_qr_matrix(string $code): array
{
    $barcode = new TCPDF2DBarcode(verification_public_url($code), 'QRCODE,M');
    $matrix = $barcode->getBarcodeArray();
    if (empty($matrix['num_rows']) || empty($matrix['num_cols'])) {
        throw new RuntimeException('QR generation failed.');
    }
    $matrix['label'] = $code;
    return $matrix;
}

function verification_qr_label_font_size(string $label, int $width): int
{
    $characterCount = max(1, strlen($label));
    return max(12, min(48, (int) floor(($width - 10) / ($characterCount * 0.62))));
}

function verification_qr_font_path(): ?string
{
    foreach ([
        'C:/Windows/Fonts/arialbd.ttf',
        'C:/Windows/Fonts/arial.ttf',
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/truetype/liberation2/LiberationSans-Bold.ttf',
    ] as $path) {
        if (is_file($path)) {
            return $path;
        }
    }
    return null;
}

function verification_qr_svg(array $matrix): string
{
    $module = 10;
    $quiet = 4;
    $qrSize = ((int) $matrix['num_rows'] + ($quiet * 2)) * $module;
    $label = (string) $matrix['label'];
    $fontSize = verification_qr_label_font_size($label, $qrSize);
    $labelHeight = $fontSize + 8;
    $gap = 5;
    $width = $qrSize;
    $height = $labelHeight + $gap + $qrSize;
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" shape-rendering="crispEdges">';
    $svg .= '<rect width="100%" height="100%" fill="white"/>';
    $svg .= '<text x="50%" y="' . ($fontSize + 2) . '" text-anchor="middle" textLength="' . ($qrSize - 10) . '" lengthAdjust="spacingAndGlyphs" fill="black" font-family="Arial,sans-serif" font-size="' . $fontSize . '" font-weight="bold">' . htmlspecialchars($label, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</text>';
    $svg .= '<g fill="black">';
    foreach ($matrix['bcode'] as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $svg .= '<rect x="' . (($x + $quiet) * $module) . '" y="' . ($labelHeight + $gap + (($y + $quiet) * $module)) . '" width="' . $module . '" height="' . $module . '"/>';
            }
        }
    }
    return $svg . '</g></svg>';
}

function verification_qr_png(array $matrix): string
{
    $scale = 10;
    $quiet = 4;
    $qrSize = ((int) $matrix['num_rows'] + ($quiet * 2)) * $scale;
    $label = (string) $matrix['label'];
    $fontSize = verification_qr_label_font_size($label, $qrSize);
    $labelHeight = $fontSize + 8;
    $gap = 5;
    $image = imagecreatetruecolor($qrSize, $labelHeight + $gap + $qrSize);
    if ($image === false) {
        throw new RuntimeException('QR image creation failed.');
    }
    $white = imagecolorallocate($image, 255, 255, 255);
    $black = imagecolorallocate($image, 0, 0, 0);
    imagefill($image, 0, 0, $white);
    $fontPath = verification_qr_font_path();
    if ($fontPath !== null && function_exists('imagettftext')) {
        $size = $fontSize;
        $bounds = imagettfbbox($size, 0, $fontPath, $label);
        $textWidth = max(1, $bounds[2] - $bounds[0]);
        $targetWidth = $qrSize - 10;
        if ($textWidth > $targetWidth) {
            $size = max(8, (int) floor($size * $targetWidth / $textWidth));
            $bounds = imagettfbbox($size, 0, $fontPath, $label);
            $textWidth = max(1, $bounds[2] - $bounds[0]);
        }
        $x = (int) (($qrSize - $textWidth) / 2) - $bounds[0];
        $baseline = $fontSize + 2;
        imagettftext($image, $size, 0, $x, $baseline, $black, $fontPath, $label);
    } else {
        $font = 5;
        $textWidth = imagefontwidth($font) * strlen($label);
        $x = max(0, (int) (($qrSize - $textWidth) / 2));
        imagestring($image, $font, $x, max(0, (int) (($labelHeight - imagefontheight($font)) / 2)), $label, $black);
    }
    foreach ($matrix['bcode'] as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $left = ($x + $quiet) * $scale;
                $top = $labelHeight + $gap + (($y + $quiet) * $scale);
                imagefilledrectangle($image, $left, $top, $left + $scale - 1, $top + $scale - 1, $black);
            }
        }
    }
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();
    imagedestroy($image);
    return $png;
}

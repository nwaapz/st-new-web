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
    $tekoPath = __DIR__ . '/Orbitron.ttf';
    if (is_file($tekoPath)) {
        return $tekoPath;
    }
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

function verification_qr_brand_font_path(): ?string
{
    $path = __DIR__ . '/ChangaOne-Regular.ttf';
    return is_file($path) ? $path : verification_qr_font_path();
}

{
    $path = __DIR__ . '/ChangaOne-Regular.ttf';
    return is_file($path) ? $path : verification_qr_font_path();
}

function verification_qr_svg(array $matrix): string
{
    $module = 10;
    $quiet = 4;
    $brandWidth = 36;
    $qrSize = ((int) $matrix['num_rows'] + ($quiet * 2)) * $module;
    $patternWidth = (int) $matrix['num_cols'] * $module;
    $label = (string) $matrix['label'];
    $fontSize = verification_qr_label_font_size($label, $patternWidth);
    $topPadding = 30;
    $labelHeight = $fontSize + 13 + $topPadding;
    $gap = 5;
    $width = $brandWidth + $qrSize + $brandWidth;
    $height = $labelHeight + $gap + $qrSize - ($quiet * $module) + 30;
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" shape-rendering="crispEdges">';
    $svg .= '<rect width="100%" height="100%" fill="white"/>';
    $svg .= '<text x="' . ($brandWidth + $quiet * $module) . '" y="' . ($fontSize + $topPadding - 5) . '" text-anchor="start" textLength="' . $patternWidth . '" lengthAdjust="spacingAndGlyphs" fill="black" font-family="Orbitron,Arial,sans-serif" font-size="' . $fontSize . '" font-weight="600">' . htmlspecialchars($label, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</text>';
    $brandCenterY = $labelHeight + $gap + ($patternWidth / 2);
    $svg .= '<text transform="translate(' . (($brandWidth / 2) + 20) . ' ' . $brandCenterY . ') rotate(-90)" text-anchor="middle" dominant-baseline="middle" fill="black" font-family="\'Changa One\',Arial,sans-serif" font-size="24" font-weight="bold" letter-spacing="2">STARTECH</text>';
    $svg .= '<g fill="black">';
    foreach ($matrix['bcode'] as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $svg .= '<rect x="' . ($brandWidth + (($x + $quiet) * $module)) . '" y="' . ($labelHeight + $gap + ($y * $module)) . '" width="' . $module . '" height="' . $module . '"/>';
            }
        }
    }
    return $svg . '</g></svg>';
}

function verification_qr_png(array $matrix): string
{
    $scale = 10;
    $quiet = 4;
    $brandWidth = 36;
    $qrSize = ((int) $matrix['num_rows'] + ($quiet * 2)) * $scale;
    $patternWidth = (int) $matrix['num_cols'] * $scale;
    $label = (string) $matrix['label'];
    $fontPath = verification_qr_font_path();
    $fontSize = verification_qr_label_font_size($label, $patternWidth);
    if ($fontPath !== null && function_exists('imagettfbbox')) {
        // Fit the printed characters to the black QR pattern, excluding its quiet zone.
        for ($candidate = $fontSize; $candidate <= 96; $candidate++) {
            $candidateBounds = imagettfbbox($candidate, 0, $fontPath, $label);
            if ($candidateBounds[2] - $candidateBounds[0] > $patternWidth) {
                break;
            }
            $fontSize = $candidate;
        }
    }
    $topPadding = 30;
    $labelHeight = $fontSize + 13 + $topPadding;
    $gap = 5;
    $image = imagecreatetruecolor($brandWidth + $qrSize + $brandWidth, $labelHeight + $gap + $qrSize - ($quiet * $scale) + 30);
    if ($image === false) {
        throw new RuntimeException('QR image creation failed.');
    }
    $white = imagecolorallocate($image, 255, 255, 255);
    $black = imagecolorallocate($image, 0, 0, 0);
    imagefill($image, 0, 0, $white);
    if ($fontPath !== null && function_exists('imagettftext')) {
        $size = $fontSize;
        $bounds = imagettfbbox($size, 0, $fontPath, $label);
        $textWidth = max(1, $bounds[2] - $bounds[0]);
        $targetWidth = $patternWidth;
        if ($textWidth > $targetWidth) {
            $size = max(8, (int) floor($size * $targetWidth / $textWidth));
            $bounds = imagettfbbox($size, 0, $fontPath, $label);
            $textWidth = max(1, $bounds[2] - $bounds[0]);
        }
        $x = $brandWidth + ($quiet * $scale) + (int) (($patternWidth - $textWidth) / 2) - $bounds[0];
        $baseline = $fontSize + $topPadding - 5;
        imagettftext($image, $size, 0, $x, $baseline, $black, $fontPath, $label);
    } else {
        $font = 5;
        $textWidth = imagefontwidth($font) * strlen($label);
        $x = $brandWidth + max(0, (int) (($qrSize - $textWidth) / 2));
        imagestring($image, $font, $x, max(0, (int) (($labelHeight - imagefontheight($font)) / 2)), $label, $black);
    }
    $brandCenterY = $labelHeight + $gap + (int) ($patternWidth / 2);
    $brandFontPath = verification_qr_brand_font_path();
    if ($brandFontPath !== null && function_exists('imagettftext')) {
        $brandBounds = imagettfbbox(24, 90, $brandFontPath, 'STARTECH');
        $brandMinX = min($brandBounds[0], $brandBounds[2], $brandBounds[4], $brandBounds[6]);
        $brandMaxX = max($brandBounds[0], $brandBounds[2], $brandBounds[4], $brandBounds[6]);
        $brandMinY = min($brandBounds[1], $brandBounds[3], $brandBounds[5], $brandBounds[7]);
        $brandMaxY = max($brandBounds[1], $brandBounds[3], $brandBounds[5], $brandBounds[7]);
        $brandX = (int) (($brandWidth - ($brandMaxX - $brandMinX)) / 2) - $brandMinX + 20;
        $brandY = $brandCenterY - (int) (($brandMinY + $brandMaxY) / 2);
        imagettftext($image, 24, 90, $brandX, $brandY, $black, $brandFontPath, 'STARTECH');
    } else {
        $brandFont = 5;
        $brandHeight = imagefontwidth($brandFont) * strlen('STARTECH');
        imagestringup($image, $brandFont, (int) (($brandWidth - imagefontheight($brandFont)) / 2) + 20, $brandCenterY + (int) ($brandHeight / 2), 'STARTECH', $black);
    }
    foreach ($matrix['bcode'] as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $left = $brandWidth + (($x + $quiet) * $scale);
                $top = $labelHeight + $gap + ($y * $scale);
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

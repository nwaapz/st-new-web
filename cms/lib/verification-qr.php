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

function verification_qr_svg(array $matrix): string
{
    $module = 10;
    $quiet = 4;
    $qrSize = ((int) $matrix['num_rows'] + ($quiet * 2)) * $module;
    $labelHeight = 18;
    $gap = 5;
    $width = $qrSize;
    $height = $labelHeight + $gap + $qrSize;
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" shape-rendering="crispEdges">';
    $svg .= '<rect width="100%" height="100%" fill="white"/>';
    $svg .= '<text x="50%" y="14" text-anchor="middle" fill="black" font-family="Arial,sans-serif" font-size="14" font-weight="bold">' . htmlspecialchars((string) $matrix['label'], ENT_QUOTES | ENT_XML1, 'UTF-8') . '</text>';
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
    $labelHeight = 18;
    $gap = 5;
    $image = imagecreatetruecolor($qrSize, $labelHeight + $gap + $qrSize);
    if ($image === false) {
        throw new RuntimeException('QR image creation failed.');
    }
    $white = imagecolorallocate($image, 255, 255, 255);
    $black = imagecolorallocate($image, 0, 0, 0);
    imagefill($image, 0, 0, $white);
    $font = 5;
    $label = (string) $matrix['label'];
    $labelWidth = imagefontwidth($font) * strlen($label);
    imagestring($image, $font, max(0, (int) (($qrSize - $labelWidth) / 2)), 2, $label, $black);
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

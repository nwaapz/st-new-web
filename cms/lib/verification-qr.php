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
    return $matrix;
}

function verification_qr_svg(array $matrix): string
{
    $size = (int) $matrix['num_rows'] + 8;
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . ($size * 10) . '" height="' . ($size * 10) . '" viewBox="0 0 ' . $size . ' ' . $size . '" shape-rendering="crispEdges">';
    $svg .= '<rect width="100%" height="100%" fill="white"/><g fill="black">';
    foreach ($matrix['bcode'] as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $svg .= '<rect x="' . ($x + 4) . '" y="' . ($y + 4) . '" width="1" height="1"/>';
            }
        }
    }
    return $svg . '</g></svg>';
}

function verification_qr_png(array $matrix): string
{
    $scale = 10;
    $size = ((int) $matrix['num_rows'] + 8) * $scale;
    $image = imagecreatetruecolor($size, $size);
    if ($image === false) {
        throw new RuntimeException('QR image creation failed.');
    }
    $white = imagecolorallocate($image, 255, 255, 255);
    $black = imagecolorallocate($image, 0, 0, 0);
    imagefill($image, 0, 0, $white);
    foreach ($matrix['bcode'] as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $left = ($x + 4) * $scale;
                $top = ($y + 4) * $scale;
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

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
    $tekoPath = __DIR__ . '/Digits-Bold.ttf';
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

function verification_qr_persian_font_path(): ?string
{
    $vazirmatnPath = __DIR__ . '/Vazirmatn.ttf';
    if (is_file($vazirmatnPath)) return $vazirmatnPath;
    foreach ([
        'C:/Windows/Fonts/arial.ttf',
        '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/truetype/freefont/FreeSans.ttf',
    ] as $path) {
        if (is_file($path)) return $path;
    }
    return null;
}

function verification_qr_shape_persian(string $text): string
{
    $forms = [
        'ا'=>['FE8D','FE8E'],'آ'=>['FE81','FE82'],'ب'=>['FE8F','FE90','FE91','FE92'],'پ'=>['FB56','FB57','FB58','FB59'],
        'ت'=>['FE95','FE96','FE97','FE98'],'ث'=>['FE99','FE9A','FE9B','FE9C'],'ج'=>['FE9D','FE9E','FE9F','FEA0'],
        'چ'=>['FB7A','FB7B','FB7C','FB7D'],'ح'=>['FEA1','FEA2','FEA3','FEA4'],'خ'=>['FEA5','FEA6','FEA7','FEA8'],
        'د'=>['FEA9','FEAA'],'ذ'=>['FEAB','FEAC'],'ر'=>['FEAD','FEAE'],'ز'=>['FEAF','FEB0'],'ژ'=>['FB8A','FB8B'],
        'س'=>['FEB1','FEB2','FEB3','FEB4'],'ش'=>['FEB5','FEB6','FEB7','FEB8'],'ص'=>['FEB9','FEBA','FEBB','FEBC'],
        'ض'=>['FEBD','FEBE','FEBF','FEC0'],'ط'=>['FEC1','FEC2','FEC3','FEC4'],'ظ'=>['FEC5','FEC6','FEC7','FEC8'],
        'ع'=>['FEC9','FECA','FECB','FECC'],'غ'=>['FECD','FECE','FECF','FED0'],'ف'=>['FED1','FED2','FED3','FED4'],
        'ق'=>['FED5','FED6','FED7','FED8'],'ک'=>['FB8E','FB8F','FB90','FB91'],'گ'=>['FB92','FB93','FB94','FB95'],
        'ل'=>['FEDD','FEDE','FEDF','FEE0'],'م'=>['FEE1','FEE2','FEE3','FEE4'],'ن'=>['FEE5','FEE6','FEE7','FEE8'],
        'ه'=>['FEE9','FEEA','FEEB','FEEC'],'و'=>['FEED','FEEE'],'ی'=>['FEF1','FEF2','FEF3','FEF4'],
        'ة'=>['FE93','FE94'],'ئ'=>['FE89','FE8A','FE8B','FE8C'],
    ];
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $joinsPrev = static fn(string $c): bool => isset($forms[$c]) && count($forms[$c]) > 2;
    $shaped = [];
    foreach ($chars as $i => $char) {
        if (!isset($forms[$char])) { $shaped[] = $char; continue; }
        $prev = $chars[$i - 1] ?? '';
        $next = $chars[$i + 1] ?? '';
        $connectPrev = $joinsPrev($prev) && isset($forms[$char]) && count($forms[$char]) > 1;
        $connectNext = isset($forms[$next]) && count($forms[$char]) > 2;
        $index = $connectPrev ? ($connectNext ? 3 : 1) : ($connectNext ? 2 : 0);
        $hex = $forms[$char][min($index, count($forms[$char]) - 1)];
        $shaped[] = html_entity_decode('&#x' . $hex . ';', ENT_QUOTES, 'UTF-8');
    }
    return implode('', array_reverse($shaped));
}

function verification_qr_svg(array $matrix): string
{
    $module = 5;
    $quiet = 4;
    $brandWidth = 32;
    $qrSize = ((int) $matrix['num_rows'] + ($quiet * 2)) * $module;
    $patternWidth = (int) $matrix['num_cols'] * $module;
    $labelTargetWidth = (int) round($patternWidth * 2.2);
    $label = (string) $matrix['label'];
    $fontSize = verification_qr_label_font_size($label, $labelTargetWidth);
    $topPadding = 30;
    $labelHeight = $fontSize + 13 + $topPadding;
    $gap = 5;
    $width = 450;
    $contentLeft = (int) (($width - ($brandWidth + $qrSize + 8)) / 2);
    $height = 300;
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="45mm" height="30mm" viewBox="0 0 450 300" shape-rendering="crispEdges">';
    $svg .= '<rect width="100%" height="100%" fill="white"/>';
    $svg .= '<text x="' . ($contentLeft + $brandWidth + $quiet * $module - (int) (($labelTargetWidth - $patternWidth) / 2)) . '" y="' . ($fontSize + $topPadding - 5) . '" text-anchor="start" textLength="' . $labelTargetWidth . '" lengthAdjust="spacingAndGlyphs" fill="black" font-family="Rajdhani,Arial,sans-serif" font-size="' . $fontSize . '" font-weight="700">' . htmlspecialchars($label, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</text>';
    $brandCenterY = $labelHeight + $gap + ($patternWidth / 2) - 10;
    $svg .= '<text transform="translate(' . ($contentLeft + ($brandWidth / 2) - 60) . ' ' . $brandCenterY . ') rotate(-90)" text-anchor="middle" dominant-baseline="middle" fill="black" font-family="\'Changa One\',Arial,sans-serif" font-size="16" font-weight="normal" letter-spacing="1">STARTECH</text>';
    $category = trim((string) ($matrix['category'] ?? ''));
    if ($category !== '') {
        $svg .= '<text x="' . ($contentLeft + $brandWidth + ($qrSize / 2)) . '" y="' . ($height - 22) . '" text-anchor="middle" direction="rtl" unicode-bidi="plaintext" fill="black" font-family="Vazirmatn,Tahoma,sans-serif" font-size="24">' . htmlspecialchars($category, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</text>';
    }
    $svg .= '<g fill="black">';
    foreach ($matrix['bcode'] as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $svg .= '<rect x="' . ($contentLeft + $brandWidth + (($x + $quiet) * $module) - 75) . '" y="' . ($labelHeight + $gap + ($y * $module) - 10) . '" width="' . $module . '" height="' . $module . '"/>';
            }
        }
    }
    $logoPath = __DIR__ . '/qr-side-logo.png';
    if (is_file($logoPath)) {
        $logoData = base64_encode((string) file_get_contents($logoPath));
        $logoImage = imagecreatefrompng($logoPath);
        $logoHeight = 108;
        $logoWidth = $logoImage ? (int) round($logoHeight * imagesx($logoImage) / imagesy($logoImage)) : $logoHeight;
        if ($logoImage) imagedestroy($logoImage);
        $logoX = $contentLeft + $brandWidth + $qrSize - 84;
        $logoY = $labelHeight + $gap + ($quiet * $module) - 1;
        $svg .= '<image x="' . $logoX . '" y="' . $logoY . '" width="' . $logoWidth . '" height="' . $logoHeight . '" href="data:image/png;base64,' . $logoData . '"/>';
    }
    return $svg . '</g></svg>';
}

function verification_qr_png(array $matrix): string
{
    $scale = 5;
    $quiet = 4;
    $brandWidth = 32;
    $qrSize = ((int) $matrix['num_rows'] + ($quiet * 2)) * $scale;
    $patternWidth = (int) $matrix['num_cols'] * $scale;
    $labelTargetWidth = (int) round($patternWidth * 2.2);
    $label = (string) $matrix['label'];
    $fontPath = verification_qr_font_path();
    $fontSize = verification_qr_label_font_size($label, $labelTargetWidth);
    if ($fontPath !== null && function_exists('imagettfbbox')) {
        // Fit the printed characters to the black QR pattern, excluding its quiet zone.
        for ($candidate = $fontSize; $candidate <= 96; $candidate++) {
            $candidateBounds = imagettfbbox($candidate, 0, $fontPath, $label);
            if ($candidateBounds[2] - $candidateBounds[0] > $labelTargetWidth) {
                break;
            }
            $fontSize = $candidate;
        }
    }
    $topPadding = 30;
    $labelHeight = $fontSize + 13 + $topPadding;
    $gap = 5;
    $image = imagecreatetruecolor(450, 300);
    $contentLeft = (int) ((450 - ($brandWidth + $qrSize + 8)) / 2);
    if (function_exists('imageresolution')) imageresolution($image, 254, 254);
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
        $targetWidth = $labelTargetWidth;
        if ($textWidth > $targetWidth) {
            $size = max(8, (int) floor($size * $targetWidth / $textWidth));
            $bounds = imagettfbbox($size, 0, $fontPath, $label);
            $textWidth = max(1, $bounds[2] - $bounds[0]);
        }
        $x = $contentLeft + $brandWidth + ($quiet * $scale) - (int) (($labelTargetWidth - $patternWidth) / 2) + (int) (($labelTargetWidth - $textWidth) / 2) - $bounds[0];
        $baseline = $fontSize + $topPadding - 5;
        imagettftext($image, $size, 0, $x, $baseline, $black, $fontPath, $label);
        imagettftext($image, $size, 0, $x + 1, $baseline, $black, $fontPath, $label);
    } else {
        $font = 5;
        $textWidth = imagefontwidth($font) * strlen($label);
        $x = $brandWidth + max(0, (int) (($qrSize - $textWidth) / 2));
        imagestring($image, $font, $x, max(0, (int) (($labelHeight - imagefontheight($font)) / 2)), $label, $black);
    }
    $brandCenterY = $labelHeight + $gap + (int) ($patternWidth / 2) - 10;
    $category = trim((string) ($matrix['category'] ?? ''));
    $persianFont = verification_qr_persian_font_path();
    if ($category !== '' && $persianFont !== null && function_exists('imagettftext')) {
        $categorySize = 24;
        $categoryBounds = imagettfbbox($categorySize, 0, $persianFont, verification_qr_shape_persian($category));
        $categoryWidth = max(1, $categoryBounds[2] - $categoryBounds[0]);
        $categoryX = $contentLeft + $brandWidth + (int) (($qrSize - $categoryWidth) / 2) - $categoryBounds[0];
        imagettftext($image, $categorySize, 0, $categoryX, imagesy($image) - 22, $black, $persianFont, verification_qr_shape_persian($category));
    }
    $brandFontPath = verification_qr_brand_font_path();
    if ($brandFontPath !== null && function_exists('imagettftext')) {
        $brandBounds = imagettfbbox(16, 90, $brandFontPath, 'STARTECH');
        $brandMinX = min($brandBounds[0], $brandBounds[2], $brandBounds[4], $brandBounds[6]);
        $brandMaxX = max($brandBounds[0], $brandBounds[2], $brandBounds[4], $brandBounds[6]);
        $brandMinY = min($brandBounds[1], $brandBounds[3], $brandBounds[5], $brandBounds[7]);
        $brandMaxY = max($brandBounds[1], $brandBounds[3], $brandBounds[5], $brandBounds[7]);
        $brandX = $contentLeft + (int) (($brandWidth - ($brandMaxX - $brandMinX)) / 2) - $brandMinX - 60;
        $brandY = $brandCenterY - (int) (($brandMinY + $brandMaxY) / 2);
        imagettftext($image, 16, 90, $brandX, $brandY, $black, $brandFontPath, 'STARTECH');
    } else {
        $brandFont = 5;
        $brandHeight = imagefontwidth($brandFont) * strlen('STARTECH');
        imagestringup($image, $brandFont, (int) (($brandWidth - imagefontheight($brandFont)) / 2) - 60, $brandCenterY + (int) ($brandHeight / 2), 'STARTECH', $black);
    }
    foreach ($matrix['bcode'] as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $left = $contentLeft + $brandWidth + (($x + $quiet) * $scale) - 75;
                $top = $labelHeight + $gap + ($y * $scale) - 10;
                imagefilledrectangle($image, $left, $top, $left + $scale - 1, $top + $scale - 1, $black);
            }
        }
    }
    $logoPath = __DIR__ . '/qr-side-logo.png';
    if (is_file($logoPath)) {
        $logoImage = imagecreatefrompng($logoPath);
        if ($logoImage !== false) {
            $logoHeight = 108;
            $logoWidth = (int) round($logoHeight * imagesx($logoImage) / imagesy($logoImage));
            $logoX = $contentLeft + $brandWidth + $qrSize - 84;
            $logoY = $labelHeight + $gap + ($quiet * $scale) - 1;
            imagecopyresampled($image, $logoImage, $logoX, $logoY, 0, 0, $logoWidth, $logoHeight, imagesx($logoImage), imagesy($logoImage));
            imagedestroy($logoImage);
        }
    }
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();
    imagedestroy($image);
    return $png;
}

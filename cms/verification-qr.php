<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
cms_require_login();
require_once __DIR__ . '/lib/verification-qr.php';

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$format = $_GET['format'] ?? 'svg';
if (!$id || !in_array($format, ['png', 'svg'], true)) {
    http_response_code(400);
    exit('Invalid QR request.');
}
try {
    $stmt = cms_pdo()->prepare('SELECT code FROM product_verification_codes WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $record = $stmt->fetch();
    if (!$record) {
        http_response_code(404);
        exit('Code not found.');
    }
    $code = (string) $record['code'];
    $matrix = verification_qr_matrix($code);
    $categoryId = filter_var($_GET['category_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($categoryId) {
        $categoryStmt = cms_pdo()->prepare('SELECT c.name FROM product_verification_code_categories vcc JOIN categories c ON c.id = vcc.category_id WHERE vcc.verification_code_id = ? AND c.id = ? LIMIT 1');
        $categoryStmt->execute([$id, $categoryId]);
        $categoryName = $categoryStmt->fetchColumn();
        if ($categoryName === false) {
            http_response_code(404);
            exit('Category not assigned to this code.');
        }
        $matrix['category'] = (string) $categoryName;
    } else {
        $categoryStmt = cms_pdo()->prepare('SELECT c.name FROM product_verification_code_categories vcc JOIN categories c ON c.id = vcc.category_id WHERE vcc.verification_code_id = ? ORDER BY c.name');
        $categoryStmt->execute([$id]);
        $matrix['category'] = implode('، ', array_map('strval', $categoryStmt->fetchAll(PDO::FETCH_COLUMN)));
    }
    $data = $format === 'png' ? verification_qr_png($matrix) : verification_qr_svg($matrix);
    $filename = 'startech-qr-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $code) . '.' . $format;
    header('Content-Type: ' . ($format === 'png' ? 'image/png' : 'image/svg+xml; charset=utf-8'));
    header('Content-Disposition: ' . (isset($_GET['download']) ? 'attachment' : 'inline') . '; filename="' . $filename . '"');
    echo $data;
} catch (Throwable $e) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'QR generation is temporarily unavailable.';
}

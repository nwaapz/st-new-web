<?php
declare(strict_types=1);

// Run from the server scheduler at least once a minute. Delivery requires --send.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/cms/bootstrap.php';
require_once dirname(__DIR__) . '/cms/lib/sales-push.php';

$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran'));
$due = $now->modify('+2 days')->format('Y-m-d');
$send = in_array('--send', $argv, true);
if ($now->format('H:i') < '10:00') {
    echo "Before 10:00 Tehran time\n";
    exit;
}
$pdo = cms_pdo();
sales_push_ensure_schema($pdo);
$query = $pdo->prepare(
    'SELECT c.id, c.order_id, c.due_on, o.public_code, o.sales_user_id
     FROM order_cheques c JOIN orders o ON o.id = c.order_id
     WHERE c.due_on = ? AND c.bank_result IS NULL AND o.sales_user_id IS NOT NULL
     ORDER BY c.id'
);
$query->execute([$due]);
$rows = $query->fetchAll(PDO::FETCH_ASSOC);
if (!$send) {
    echo 'Dry run: ' . count($rows) . " cheques due $due\n";
    exit;
}
$pdo->exec('CREATE TABLE IF NOT EXISTS sales_cheque_push_delivery (
    cheque_id INT UNSIGNED NOT NULL,
    due_on DATE NOT NULL,
    token_hash CHAR(64) NOT NULL,
    sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (cheque_id, due_on, token_hash)
) ENGINE=InnoDB');
$lock = $pdo->query("SELECT GET_LOCK('sales_cheque_push_2d', 0)")->fetchColumn();
if ((int) $lock !== 1) {
    exit;
}
try {
    $exists = $pdo->prepare('SELECT 1 FROM sales_cheque_push_delivery WHERE cheque_id=? AND due_on=? AND token_hash=?');
    $record = $pdo->prepare('INSERT INTO sales_cheque_push_delivery (cheque_id,due_on,token_hash) VALUES (?,?,?)');
    $failed = 0;
    foreach ($rows as $row) {
        foreach (sales_push_tokens_for_user($pdo, (int) $row['sales_user_id']) as $token) {
            $key = [(int) $row['id'], $due, hash('sha256', $token)];
            $exists->execute($key);
            if ($exists->fetchColumn()) {
                continue;
            }
            $data = [
                'type' => 'cheque_due_soon',
                'cheque_id' => (string) $row['id'],
                'order_id' => (string) $row['order_id'],
            ];
            if (admin_push_send_to_token($token, 'یادآوری سررسید چک',
                'چک سفارش ' . $row['public_code'] . ' دو روز دیگر سررسید می‌شود.', $data, $pdo)) {
                $record->execute($key);
            } else {
                $failed++;
            }
        }
    }
    echo "Failed deliveries: $failed\n";
    exit($failed > 0 ? 1 : 0);
} finally {
    $pdo->query("SELECT RELEASE_LOCK('sales_cheque_push_2d')");
}

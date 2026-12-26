<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/lib/sales-push.php';
cms_require_login();
cms_session_start();

$pdo = cms_pdo();
sales_push_ensure_schema($pdo);
if (empty($_SESSION['sales_push_test_csrf'])) {
    $_SESSION['sales_push_test_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['sales_push_test_csrf'];
$users = $pdo->query(
    'SELECT u.id, u.username, u.display_name, COUNT(DISTINCT t.fcm_token) AS devices
     FROM sales_users u JOIN sales_push_tokens t ON t.sales_user_id = u.id
     WHERE u.published = 1 GROUP BY u.id, u.username, u.display_name ORDER BY u.username'
)->fetchAll(PDO::FETCH_ASSOC);
$result = '';
$selected = 0;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('درخواست نامعتبر است');
    }
    $selected = (int) ($_POST['sales_user_id'] ?? 0);
    $allowed = array_column($users, 'id');
    if ($selected <= 0 || !in_array($selected, array_map('intval', $allowed), true)) {
        $result = 'نماینده دارای دستگاه ثبت‌شده انتخاب کنید.';
    } else {
        $sent = 0;
        $failed = 0;
        foreach (sales_push_tokens_for_user($pdo, $selected) as $token) {
            if (admin_push_send_to_token($token, 'تست اعلان استارتک', 'این یک اعلان آزمایشی برای اپ فروش است.', ['type' => 'test'], $pdo)) {
                $sent++;
            } else {
                $failed++;
            }
        }
        $result = "ارسال موفق: $sent، ناموفق: $failed";
        if ($failed && admin_push_last_fcm_error()) {
            $result .= ' | ' . admin_push_last_fcm_error();
        }
        $_SESSION['sales_push_test_csrf'] = bin2hex(random_bytes(32));
        $csrf = (string) $_SESSION['sales_push_test_csrf'];
    }
}
function sales_push_test_h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="fa" dir="rtl"><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>تست اعلان نمایندگان</title>
<body style="font-family:Tahoma,sans-serif;max-width:650px;margin:40px auto;padding:16px">
<h1>تست اعلان نمایندگان</h1>
<p>یک نماینده را انتخاب کنید. اعلان به دستگاه‌های ثبت‌شده همان حساب ارسال می‌شود.</p>
<form method="post">
<input type="hidden" name="csrf_token" value="<?= sales_push_test_h($csrf) ?>">
<select name="sales_user_id" required style="padding:10px;max-width:100%">
<option value="">انتخاب نماینده</option>
<?php foreach ($users as $user): ?>
<option value="<?= (int) $user['id'] ?>" <?= $selected === (int) $user['id'] ? 'selected' : '' ?>><?= sales_push_test_h((string) ($user['display_name'] ?: $user['username'])) ?> (<?= sales_push_test_h((string) $user['username']) ?>) · <?= (int) $user['devices'] ?> دستگاه</option>
<?php endforeach; ?>
</select>
<button type="submit" <?= !$users ? 'disabled' : '' ?> style="padding:10px">ارسال اعلان تست</button>
</form>
<?php if (!$users): ?><p>هیچ دستگاه فروشی ثبت نشده است.</p><?php endif; ?>
<?php if ($result !== ''): ?><p role="status"><?= sales_push_test_h($result) ?></p><?php endif; ?>
</body></html>

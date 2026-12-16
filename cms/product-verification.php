<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/admin-audit.php';

cms_require_login();
$pdo = cms_pdo();

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS product_verification_codes (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      code VARCHAR(32) NOT NULL,
      product_id INT UNSIGNED NOT NULL,
      category_text VARCHAR(191) NOT NULL DEFAULT '',
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      UNIQUE KEY uq_product_verification_code (code),
      KEY idx_product_verification_product (product_id),
      KEY idx_product_verification_active (is_active),
      CONSTRAINT fk_product_verification_product
        FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
$categoryTextColumn = $pdo->query("SHOW COLUMNS FROM product_verification_codes LIKE 'category_text'")->fetch();
if (!$categoryTextColumn) {
    $pdo->exec("ALTER TABLE product_verification_codes ADD COLUMN category_text VARCHAR(191) NOT NULL DEFAULT '' AFTER product_id");
}

if (empty($_SESSION['product_verification_csrf'])) {
    $_SESSION['product_verification_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['product_verification_csrf'];
$baseUrl = 'product-verification.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf, $postedToken)) {
        cms_flash('نشست شما منقضی شده است؛ صفحه را دوباره بارگذاری کنید.', 'error');
        cms_redirect($baseUrl);
    }

    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'create') {
            $productId = (int) ($_POST['product_id'] ?? 0);
            $categoryText = trim((string) ($_POST['category_text'] ?? ''));
            $rawCodes = trim((string) ($_POST['codes'] ?? ''));
            $codesToAdd = preg_split('/\R/u', $rawCodes) ?: [];
            $codesToAdd = array_values(array_filter(array_map('trim', $codesToAdd), static fn(string $code): bool => $code !== ''));
            if ($productId <= 0) {
                throw new RuntimeException('یک محصول انتخاب کنید.');
            }
            if ($categoryText === '' || mb_strlen($categoryText, 'UTF-8') > 191) {
                throw new RuntimeException('متن دسته‌بندی را وارد کنید؛ حداکثر ۱۹۱ نویسه.');
            }
            if ($codesToAdd === [] || count($codesToAdd) > 500) {
                throw new RuntimeException('حداقل یک کد و حداکثر ۵۰۰ کد در هر بار وارد کنید.');
            }
            $seenCodes = [];
            foreach ($codesToAdd as $code) {
                if (!preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', $code)) {
                    throw new RuntimeException('هر کد باید ۱ تا ۳۲ نویسه و فقط شامل حروف انگلیسی، عدد، خط تیره یا زیرخط باشد.');
                }
                $normalized = strtolower($code);
                if (isset($seenCodes[$normalized])) {
                    throw new RuntimeException('کد تکراری در فهرست واردشده وجود دارد: ' . $code);
                }
                $seenCodes[$normalized] = true;
            }
            $productStmt = $pdo->prepare('SELECT id, name FROM products WHERE id = ? LIMIT 1');
            $productStmt->execute([$productId]);
            $product = $productStmt->fetch();
            if (!$product) {
                throw new RuntimeException('محصول انتخاب‌شده پیدا نشد.');
            }

            $pdo->beginTransaction();
            $insert = $pdo->prepare(
                'INSERT INTO product_verification_codes (code, product_id, category_text) VALUES (?, ?, ?)'
            );
            foreach ($codesToAdd as $code) {
                try {
                    $insert->execute([$code, $productId, $categoryText]);
                } catch (PDOException $e) {
                    if ((string) $e->getCode() === '23000') {
                        throw new RuntimeException('این کد قبلاً ثبت شده است: ' . $code);
                    }
                    throw $e;
                }
            }
            $pdo->commit();
            cms_audit_simple(
                $pdo,
                'product_verification.create',
                cms_current_username() . ' ' . count($codesToAdd) . ' کد برای محصول «' . $product['name'] . '» ثبت کرد',
                'product',
                $productId,
                (string) $product['name']
            );
            cms_flash(count($codesToAdd) . ' کد برای «' . $product['name'] . '» ثبت شد.');
        } elseif ($action === 'toggle') {
            $id = (int) ($_POST['id'] ?? 0);
            $stmt = $pdo->prepare(
                'UPDATE product_verification_codes SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?'
            );
            $stmt->execute([$id]);
            cms_flash($stmt->rowCount() > 0 ? 'وضعیت کد به‌روز شد.' : 'تغییری انجام نشد.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        cms_flash($e->getMessage(), 'error');
    }
    cms_redirect($baseUrl);
}

$products = $pdo->query('SELECT id, name, visual_id FROM products ORDER BY name ASC')->fetchAll() ?: [];
$query = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = 50;
$where = '';
$params = [];
if ($query !== '') {
    $where = 'WHERE (v.code LIKE ? OR p.name LIKE ? OR p.visual_id LIKE ?)';
    $like = '%' . $query . '%';
    $params = [$like, $like, $like];
}
$countStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM product_verification_codes v JOIN products p ON p.id = v.product_id ' . $where
);
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();
$pages = max(1, (int) ceil($total / $pageSize));
$page = min($page, $pages);
$listStmt = $pdo->prepare(
    'SELECT v.id, v.code, v.product_id, v.is_active, v.created_at, p.name AS product_name, p.visual_id
            , v.category_text
     FROM product_verification_codes v
     JOIN products p ON p.id = v.product_id ' . $where . '
     ORDER BY v.id DESC LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize)
);
$listStmt->execute($params);
$codes = $listStmt->fetchAll() ?: [];

cms_layout_start('کدهای اصالت محصول', cms_current_username(), 'shop');
?>
<div class="cms-page-head">
  <div>
    <h1 style="margin:0">کدهای اصالت محصول</h1>
    <p class="cms-muted" style="margin:.35rem 0 0">کدهای خودتان را وارد کنید تا به محصول وصل شوند. اتصال QR و صفحه نمایش نتیجه در مرحله بعد انجام می‌شود.</p>
  </div>
</div>

<form class="cms-panel" method="post" style="margin-bottom:1.25rem">
  <h2 style="margin-top:0">ثبت کد برای محصول</h2>
  <input type="hidden" name="csrf_token" value="<?= cms_h($csrf) ?>">
  <input type="hidden" name="action" value="create">
  <label class="cms-field"><span class="cms-label">محصول</span>
      <select class="cms-select" name="product_id" required>
        <option value="">انتخاب محصول</option>
        <?php foreach ($products as $product): ?>
          <option value="<?= (int) $product['id'] ?>"><?= cms_h((string) $product['name']) ?><?= !empty($product['visual_id']) ? ' — ' . cms_h((string) $product['visual_id']) : '' ?></option>
        <?php endforeach; ?>
      </select>
  </label>
  <label class="cms-field"><span class="cms-label">متن دسته‌بندی (دستی)</span>
    <input class="cms-input" name="category_text" maxlength="191" required placeholder="مثال: قطعات سیستم تایمینگ TU5">
  </label>
  <label class="cms-field"><span class="cms-label">کدها (هر کد در یک خط)</span>
    <textarea class="cms-textarea" name="codes" rows="6" required dir="ltr" style="text-align:left" placeholder="ST-EXAMPLE-001&#10;ST-EXAMPLE-002"></textarea>
  </label>
  <p class="cms-muted" style="margin:.25rem 0 1rem">هر کد باید یکتا و ۱ تا ۳۲ نویسه باشد؛ فقط حروف انگلیسی، عدد، خط تیره و زیرخط پذیرفته می‌شود. در هر بار حداکثر ۵۰۰ کد ثبت کنید.</p>
  <div class="cms-btn-row"><button class="cms-btn" type="submit">ثبت کدها</button></div>
</form>

<form class="cms-search" method="get" action="product-verification.php">
  <input class="cms-input" name="q" value="<?= cms_h($query) ?>" placeholder="جست‌وجوی کد، نام محصول یا شناسه" style="min-width:18rem">
  <button class="cms-btn" type="submit">جست‌وجو</button>
  <?php if ($query !== ''): ?><a class="cms-btn cms-btn--ghost" href="product-verification.php">پاک کردن</a><?php endif; ?>
</form>

<div class="cms-panel">
  <?php if ($codes === []): ?>
    <p class="cms-empty">کدی برای نمایش وجود ندارد.</p>
  <?php else: ?>
  <table class="cms-table">
    <thead><tr><th>کد</th><th>محصول</th><th>متن دسته‌بندی</th><th>شناسه محصول</th><th>وضعیت</th><th>تاریخ ساخت</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($codes as $item): ?>
      <tr>
        <td dir="ltr" style="font-family:monospace;font-weight:700"><?= cms_h((string) $item['code']) ?></td>
        <td><?= cms_h((string) $item['product_name']) ?></td>
        <td><?= cms_h((string) $item['category_text']) ?></td>
        <td><?= cms_h((string) ($item['visual_id'] ?? '—')) ?></td>
        <td><?= (int) $item['is_active'] === 1 ? 'فعال' : 'غیرفعال' ?></td>
        <td><?= cms_h((string) $item['created_at']) ?></td>
        <td>
          <form method="post" style="margin:0">
            <input type="hidden" name="csrf_token" value="<?= cms_h($csrf) ?>">
            <input type="hidden" name="action" value="toggle">
            <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
            <button class="cms-btn cms-btn--secondary" type="submit"><?= (int) $item['is_active'] === 1 ? 'غیرفعال‌کردن' : 'فعال‌کردن' ?></button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <p class="cms-muted" style="margin:.75rem 0 0">مجموع کدها: <?= $total ?></p>
  <?php if ($pages > 1): ?>
  <div class="cms-btn-row" style="margin-top:1rem">
    <?php if ($page > 1): ?><a class="cms-btn cms-btn--secondary" href="<?= cms_h($baseUrl . '?page=' . ($page - 1) . ($query !== '' ? '&q=' . rawurlencode($query) : '')) ?>">قبلی</a><?php endif; ?>
    <span class="cms-muted">صفحه <?= $page ?> از <?= $pages ?></span>
    <?php if ($page < $pages): ?><a class="cms-btn cms-btn--secondary" href="<?= cms_h($baseUrl . '?page=' . ($page + 1) . ($query !== '' ? '&q=' . rawurlencode($query) : '')) ?>">بعدی</a><?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<?php cms_layout_end(); ?>

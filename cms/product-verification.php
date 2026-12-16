<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/admin-audit.php';
require_once __DIR__ . '/lib/verification-qr.php';

cms_require_login();
$pdo = cms_pdo();

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS product_verification_codes (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      code VARCHAR(32) NOT NULL,
      is_active TINYINT(1) NOT NULL DEFAULT 1,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      UNIQUE KEY uq_product_verification_code (code),
      KEY idx_product_verification_active (is_active)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
// Keep legacy product IDs for existing records, but remove their dependency.
$legacyProductColumn = $pdo->query("SHOW COLUMNS FROM product_verification_codes LIKE 'product_id'")->fetch();
if ($legacyProductColumn) {
    $foreignKeys = $pdo->query(
        "SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_verification_codes'
           AND COLUMN_NAME = 'product_id' AND REFERENCED_TABLE_NAME IS NOT NULL"
    )->fetchAll();
    foreach ($foreignKeys as $foreignKey) {
        $constraint = str_replace('`', '``', (string) $foreignKey['CONSTRAINT_NAME']);
        $pdo->exec('ALTER TABLE product_verification_codes DROP FOREIGN KEY `' . $constraint . '`');
    }
    if ($legacyProductColumn['Null'] !== 'YES') {
        $pdo->exec('ALTER TABLE product_verification_codes MODIFY product_id INT UNSIGNED NULL DEFAULT NULL');
    }
}
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS product_verification_code_categories (
      verification_code_id BIGINT UNSIGNED NOT NULL,
      category_id INT UNSIGNED NOT NULL,
      PRIMARY KEY (verification_code_id, category_id),
      KEY idx_verification_code_categories_category (category_id),
      CONSTRAINT fk_verification_code_categories_code
        FOREIGN KEY (verification_code_id) REFERENCES product_verification_codes (id) ON DELETE CASCADE,
      CONSTRAINT fk_verification_code_categories_category
        FOREIGN KEY (category_id) REFERENCES categories (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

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
            $code = trim((string) ($_POST['code'] ?? ''));
            $categoryIds = isset($_POST['category_ids']) && is_array($_POST['category_ids'])
                ? array_values(array_unique(array_filter(array_map('intval', $_POST['category_ids']), static fn(int $id): bool => $id > 0)))
                : [];
            if (!preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', $code)) {
                throw new RuntimeException('کد باید ۱ تا ۳۲ نویسه و فقط شامل حروف انگلیسی، عدد، خط تیره یا زیرخط باشد.');
            }
            if ($categoryIds === []) {
                throw new RuntimeException('حداقل یک دسته‌بندی انتخاب کنید.');
            }
            $categoryPlaceholders = implode(',', array_fill(0, count($categoryIds), '?'));
            $validCategoriesStmt = $pdo->prepare('SELECT id FROM categories WHERE id IN (' . $categoryPlaceholders . ')');
            $validCategoriesStmt->execute($categoryIds);
            $validCategoryIds = array_map('intval', array_column($validCategoriesStmt->fetchAll(), 'id'));
            if (count($validCategoryIds) !== count($categoryIds)) {
                throw new RuntimeException('یکی از دسته‌بندی‌های انتخاب‌شده معتبر نیست.');
            }

            $pdo->beginTransaction();
            try {
                $insert = $pdo->prepare('INSERT INTO product_verification_codes (code) VALUES (?)');
                $insert->execute([$code]);
            } catch (PDOException $e) {
                if ((string) $e->getCode() === '23000') {
                    throw new RuntimeException('این کد قبلاً ثبت شده است: ' . $code);
                }
                throw $e;
            }
            $verificationCodeId = (int) $pdo->lastInsertId();
            $linkCategory = $pdo->prepare(
                'INSERT INTO product_verification_code_categories (verification_code_id, category_id) VALUES (?, ?)'
            );
            foreach ($validCategoryIds as $categoryId) {
                $linkCategory->execute([$verificationCodeId, $categoryId]);
            }
            $pdo->commit();
            cms_audit_simple(
                $pdo,
                'product_verification.create',
                cms_current_username() . ' کد «' . $code . '» را با دسته‌بندی‌های انتخاب‌شده ثبت کرد',
                'product_verification',
                $verificationCodeId,
                $code
            );
            cms_flash('کد و دسته‌بندی‌های انتخاب‌شده ثبت شدند.');
        } elseif ($action === 'save_categories') {
            $verificationCodeId = (int) ($_POST['id'] ?? 0);
            $categoryIds = isset($_POST['category_ids']) && is_array($_POST['category_ids'])
                ? array_values(array_unique(array_filter(array_map('intval', $_POST['category_ids']), static fn(int $id): bool => $id > 0)))
                : [];
            if ($verificationCodeId <= 0 || $categoryIds === []) {
                throw new RuntimeException('حداقل یک دسته‌بندی انتخاب کنید.');
            }
            $categoryPlaceholders = implode(',', array_fill(0, count($categoryIds), '?'));
            $validCategoriesStmt = $pdo->prepare('SELECT id FROM categories WHERE id IN (' . $categoryPlaceholders . ')');
            $validCategoriesStmt->execute($categoryIds);
            $validCategoryIds = array_map('intval', array_column($validCategoriesStmt->fetchAll(), 'id'));
            if (count($validCategoryIds) !== count($categoryIds)) {
                throw new RuntimeException('یکی از دسته‌بندی‌های انتخاب‌شده معتبر نیست.');
            }
            $pdo->beginTransaction();
            $existsStmt = $pdo->prepare('SELECT id FROM product_verification_codes WHERE id = ? LIMIT 1');
            $existsStmt->execute([$verificationCodeId]);
            if (!$existsStmt->fetch()) {
                throw new RuntimeException('کد پیدا نشد.');
            }
            $deleteCategories = $pdo->prepare('DELETE FROM product_verification_code_categories WHERE verification_code_id = ?');
            $deleteCategories->execute([$verificationCodeId]);
            $linkCategory = $pdo->prepare(
                'INSERT INTO product_verification_code_categories (verification_code_id, category_id) VALUES (?, ?)'
            );
            foreach ($validCategoryIds as $categoryId) {
                $linkCategory->execute([$verificationCodeId, $categoryId]);
            }
            $pdo->commit();
            cms_flash('دسته‌بندی‌های کد به‌روز شد.');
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

$categories = $pdo->query('SELECT id, name FROM categories ORDER BY sort_order ASC, name ASC')->fetchAll() ?: [];
$editId = max(0, (int) ($_GET['edit'] ?? 0));
$editCode = null;
$selectedCategoryIds = [];
if ($editId > 0) {
    $editStmt = $pdo->prepare(
        'SELECT v.id, v.code
         FROM product_verification_codes v
         WHERE v.id = ? LIMIT 1'
    );
    $editStmt->execute([$editId]);
    $editCode = $editStmt->fetch() ?: null;
    if ($editCode) {
        $selectedStmt = $pdo->prepare(
            'SELECT category_id FROM product_verification_code_categories WHERE verification_code_id = ?'
        );
        $selectedStmt->execute([$editId]);
        $selectedCategoryIds = array_map('intval', array_column($selectedStmt->fetchAll(), 'category_id'));
    }
}
$query = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = 50;
$where = '';
$params = [];
if ($query !== '') {
    $where = 'WHERE (v.code LIKE ? OR EXISTS (
        SELECT 1 FROM product_verification_code_categories vc
        JOIN categories c ON c.id = vc.category_id
        WHERE vc.verification_code_id = v.id AND c.name LIKE ?
    ))';
    $like = '%' . $query . '%';
    $params = [$like, $like];
}
$countStmt = $pdo->prepare(
    'SELECT COUNT(*) FROM product_verification_codes v ' . $where
);
$countStmt->execute($params);
$total = (int) $countStmt->fetchColumn();
$pages = max(1, (int) ceil($total / $pageSize));
$page = min($page, $pages);
$listStmt = $pdo->prepare(
    'SELECT v.id, v.code, v.is_active, v.created_at
     FROM product_verification_codes v ' . $where . '
     ORDER BY v.id DESC LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize)
);
$listStmt->execute($params);
$codes = $listStmt->fetchAll() ?: [];
$categoryNamesByCode = [];
$categoryItemsByCode = [];
if ($codes !== []) {
    $visibleCodeIds = array_map(static fn(array $item): int => (int) $item['id'], $codes);
    $codePlaceholders = implode(',', array_fill(0, count($visibleCodeIds), '?'));
    $codeCategoriesStmt = $pdo->prepare(
        'SELECT vcc.verification_code_id, c.id, c.name
         FROM product_verification_code_categories vcc
         JOIN categories c ON c.id = vcc.category_id
         WHERE vcc.verification_code_id IN (' . $codePlaceholders . ')
         ORDER BY c.sort_order ASC, c.name ASC'
    );
    $codeCategoriesStmt->execute($visibleCodeIds);
    foreach ($codeCategoriesStmt->fetchAll() as $row) {
        $categoryNamesByCode[(int) $row['verification_code_id']][] = (string) $row['name'];
        $categoryItemsByCode[(int) $row['verification_code_id']][] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
    }
}

cms_layout_start('کدهای اصالت محصول', cms_current_username(), 'shop');
?>
<div class="cms-page-head">
  <div>
    <h1 style="margin:0">کدهای اصالت محصول</h1>
    <p class="cms-muted" style="margin:.35rem 0 0">یک کد وارد کنید و هر تعداد از دسته‌بندی‌های تعریف‌شده در CMS را به آن اختصاص دهید.</p>
  </div>
</div>

<?php if ($editCode): ?>
<form class="cms-panel" method="post" style="margin-bottom:1.25rem">
  <h2 style="margin-top:0">ویرایش دسته‌بندی کد <?= cms_h((string) $editCode['code']) ?></h2>
  <input type="hidden" name="csrf_token" value="<?= cms_h($csrf) ?>">
  <input type="hidden" name="action" value="save_categories">
  <input type="hidden" name="id" value="<?= (int) $editCode['id'] ?>">
  <fieldset class="cms-panel" style="margin:0;padding:1rem">
    <legend class="cms-label">دسته‌بندی‌ها (چند مورد قابل انتخاب است)</legend>
    <?php if ($categories === []): ?>
      <p class="cms-empty">ابتدا در CMS دسته‌بندی تعریف کنید.</p>
    <?php else: foreach ($categories as $category): ?>
      <label class="cms-check" style="margin:.5rem 0">
        <input type="checkbox" name="category_ids[]" value="<?= (int) $category['id'] ?>" <?= in_array((int) $category['id'], $selectedCategoryIds, true) ? 'checked' : '' ?>>
        <?= cms_h((string) $category['name']) ?>
      </label>
    <?php endforeach; endif; ?>
  </fieldset>
  <div class="cms-btn-row">
    <button class="cms-btn" type="submit">ذخیره دسته‌بندی‌ها</button>
    <a class="cms-btn cms-btn--secondary" href="product-verification.php">انصراف</a>
  </div>
</form>
<?php else: ?>
<form class="cms-panel" method="post" style="margin-bottom:1.25rem">
  <h2 style="margin-top:0">ثبت کد و دسته‌بندی‌ها</h2>
  <input type="hidden" name="csrf_token" value="<?= cms_h($csrf) ?>">
  <input type="hidden" name="action" value="create">
  <label class="cms-field"><span class="cms-label">کد</span>
    <input class="cms-input" name="code" maxlength="32" required dir="ltr" style="text-align:left" placeholder="ST-EXAMPLE-001">
  </label>
  <fieldset class="cms-panel" style="margin:0;padding:1rem">
    <legend class="cms-label">دسته‌بندی‌ها (چند مورد قابل انتخاب است)</legend>
    <?php if ($categories === []): ?>
      <p class="cms-empty">ابتدا در CMS دسته‌بندی تعریف کنید.</p>
    <?php else: foreach ($categories as $category): ?>
      <label class="cms-check" style="margin:.5rem 0">
        <input type="checkbox" name="category_ids[]" value="<?= (int) $category['id'] ?>">
        <?= cms_h((string) $category['name']) ?>
      </label>
    <?php endforeach; endif; ?>
  </fieldset>
  <p class="cms-muted" style="margin:.75rem 0 1rem">هر کد باید یکتا و ۱ تا ۳۲ نویسه باشد؛ فقط حروف انگلیسی، عدد، خط تیره و زیرخط پذیرفته می‌شود.</p>
  <div class="cms-btn-row"><button class="cms-btn" type="submit">ثبت کد</button></div>
</form>
<?php endif; ?>

<form class="cms-search" method="get" action="product-verification.php">
  <input class="cms-input" name="q" value="<?= cms_h($query) ?>" placeholder="جست‌وجوی کد یا دسته‌بندی" style="min-width:18rem">
  <button class="cms-btn" type="submit">جست‌وجو</button>
  <?php if ($query !== ''): ?><a class="cms-btn cms-btn--ghost" href="product-verification.php">پاک کردن</a><?php endif; ?>
</form>

<div class="cms-panel">
  <?php if ($codes === []): ?>
    <p class="cms-empty">کدی برای نمایش وجود ندارد.</p>
  <?php else: ?>
  <table class="cms-table">
    <thead><tr><th>کد</th><th>QR</th><th>دسته‌بندی‌ها</th><th>وضعیت</th><th>تاریخ ساخت</th><th></th></tr></thead>
    <tbody>
      <?php foreach ($codes as $item): ?>
      <tr>
        <td dir="ltr" style="font-family:monospace;font-weight:700"><?= cms_h((string) $item['code']) ?></td>
        <td>
          <?php foreach ($categoryItemsByCode[(int) $item['id']] ?? [] as $categoryItem): ?>
          <div style="display:inline-block;vertical-align:top;margin:0 12px 12px 0;text-align:center">
            <img src="verification-qr.php?id=<?= (int) $item['id'] ?>&amp;category_id=<?= (int) $categoryItem['id'] ?>&amp;format=png&amp;v=32" width="120" loading="lazy" alt="QR <?= cms_h((string) $categoryItem['name']) ?>" style="display:block;background:white">
            <strong><?= cms_h((string) $categoryItem['name']) ?></strong>
            <div class="cms-btn-row">
              <a class="cms-btn cms-btn--secondary" href="verification-qr.php?id=<?= (int) $item['id'] ?>&amp;category_id=<?= (int) $categoryItem['id'] ?>&amp;format=png&amp;download=1">PNG</a>
              <a class="cms-btn cms-btn--secondary" href="verification-qr.php?id=<?= (int) $item['id'] ?>&amp;category_id=<?= (int) $categoryItem['id'] ?>&amp;format=svg&amp;download=1">SVG</a>
            </div>
          </div>
          <?php endforeach; ?>
          <small dir="ltr" style="display:block;max-width:20rem;overflow-wrap:anywhere"><?= cms_h(verification_public_url((string) $item['code'])) ?></small>
        </td>
        <td><?= cms_h(implode('، ', $categoryNamesByCode[(int) $item['id']] ?? [])) ?: '—' ?></td>
        <td><?= (int) $item['is_active'] === 1 ? 'فعال' : 'غیرفعال' ?></td>
        <td><?= cms_h((string) $item['created_at']) ?></td>
        <td>
          <div class="cms-btn-row" style="margin:0">
          <a class="cms-btn cms-btn--secondary" href="<?= cms_h(verification_public_url((string) $item['code'])) ?>" target="_blank" rel="noopener">لینک QR / مشاهده</a>
          <a class="cms-btn cms-btn--secondary" href="product-verification.php?edit=<?= (int) $item['id'] ?>">دسته‌بندی‌ها</a>
          <form method="post" style="margin:0">
            <input type="hidden" name="csrf_token" value="<?= cms_h($csrf) ?>">
            <input type="hidden" name="action" value="toggle">
            <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
            <button class="cms-btn cms-btn--secondary" type="submit"><?= (int) $item['is_active'] === 1 ? 'غیرفعال‌کردن' : 'فعال‌کردن' ?></button>
          </form>
          </div>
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

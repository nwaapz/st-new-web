<?php
declare(strict_types=1);

require_once __DIR__ . '/cms/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

// This page lives at the site root (including installations under /test2).
$base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/verification.php'))), '/');
$base = $base === '.' ? '' : $base;
$rawCode = $_GET['code'] ?? '';
$code = is_string($rawCode) ? trim($rawCode) : '';
$categories = [];
$state = 'empty';
$title = 'مشاهده دسته‌بندی‌های محصول';
$message = 'کد روی برچسب را وارد کنید یا QR روی بسته‌بندی را اسکن کنید.';

if (isset($_GET['code'])) {
    if (!is_string($rawCode) || !preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', $code)) {
        http_response_code(400);
        $state = 'error';
        $title = 'کد معتبر نیست';
        $message = 'کد را بررسی کنید و دوباره وارد کنید.';
    } else {
        try {
            $pdo = cms_pdo();
            // Read only: schema creation belongs to the CMS, never a public scan.
            $stmt = $pdo->prepare(
                'SELECT id, code FROM product_verification_codes WHERE code = ? AND is_active = 1 LIMIT 1'
            );
            $stmt->execute([$code]);
            $record = $stmt->fetch();
            if (!$record) {
                http_response_code(404);
                $state = 'error';
                $title = 'کد پیدا نشد';
                $message = 'این کد در حال حاضر فعال نیست یا در سامانه ثبت نشده است. کد را بررسی کنید یا با پشتیبانی تماس بگیرید.';
            } else {
                $code = (string) $record['code'];
                $stmt = $pdo->prepare(
                    'SELECT c.id, c.name, c.description, c.image
                     FROM product_verification_code_categories vc
                     JOIN categories c ON c.id = vc.category_id
                     JOIN product_verification_codes v ON v.id = vc.verification_code_id
                     WHERE vc.verification_code_id = ? AND v.is_active = 1 AND c.published = 1
                     ORDER BY c.sort_order ASC, c.name ASC'
                );
                $stmt->execute([(int) $record['id']]);
                $categories = $stmt->fetchAll() ?: [];
                $state = 'found';
                $title = 'دسته‌بندی‌های مرتبط با کد شما';
                $message = $categories === []
                    ? 'برای این کد هنوز دسته‌بندی قابل نمایشی ثبت نشده است.'
                    : 'دسته‌بندی‌های زیر در سامانه استارتک به این کد اختصاص داده شده‌اند.';
            }
        } catch (Throwable $e) {
            http_response_code(503);
            $state = 'error';
            $title = 'سامانه موقتاً در دسترس نیست';
            $message = 'لطفاً کمی بعد دوباره تلاش کنید.';
            error_log('Product category verification lookup failed.');
        }
    }
}

function verification_image_url(string $path, string $base): string
{
    $path = trim($path);
    if ($path === '') {
        return '';
    }
    if (preg_match('~^https?://~i', $path)) {
        return $path;
    }
    if (strpos($path, ':') !== false || strpos($path, '//') === 0 || strpos($path, '\\') !== false) {
        return '';
    }
    if ($base !== '' && strpos($path, $base . '/') === 0) {
        return $path;
    }
    return $base . '/' . ltrim($path, '/');
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <meta name="theme-color" content="#121212">
  <title><?= cms_h($title) ?> | استارتک</title>
  <link rel="stylesheet" href="<?= cms_h($base . '/verification.css') ?>">
</head>
<body>
  <header class="header">
    <a class="brand" href="<?= cms_h($base . '/') ?>" aria-label="صفحه اصلی استارتک">STARTECH<span>استارتک</span></a>
    <a href="<?= cms_h($base . '/contact/') ?>">تماس با ما</a>
  </header>
  <main>
    <section class="intro" aria-labelledby="page-title">
      <p class="eyebrow">شناسه محصول · استارتک</p>
      <h1 id="page-title"><?= cms_h($title) ?></h1>
      <p class="message <?= $state === 'error' ? 'message--error' : '' ?>"><?= cms_h($message) ?></p>
      <?php if ($state === 'found'): ?>
        <p class="code-label">کد ثبت‌شده <bdi class="code"><?= cms_h($code) ?></bdi></p>
      <?php endif; ?>
    </section>

    <?php if ($categories !== []): ?>
    <section class="categories" aria-label="دسته‌بندی‌های مرتبط">
      <?php foreach ($categories as $category): $imageUrl = verification_image_url((string) ($category['image'] ?? ''), $base); ?>
      <article class="category">
        <?php if ($imageUrl !== ''): ?>
          <div class="category-image"><img src="<?= cms_h($imageUrl) ?>" alt="<?= cms_h((string) $category['name']) ?>" loading="lazy"></div>
        <?php endif; ?>
        <div class="category-copy">
          <h2><?= cms_h((string) $category['name']) ?></h2>
          <?php if (trim((string) ($category['description'] ?? '')) !== ''): ?>
          <p><?= nl2br(cms_h((string) $category['description'])) ?></p>
          <?php endif; ?>
        </div>
      </article>
      <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <form class="lookup" method="get" action="<?= cms_h($base . '/verification.php') ?>">
      <label for="code"><?= $state === 'found' ? 'بررسی کد دیگر' : 'کد محصول' ?></label>
      <div class="lookup-fields">
        <input id="code" name="code" type="text" dir="ltr" maxlength="32" pattern="[A-Za-z0-9_-]{1,32}" required autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="کد روی برچسب" value="<?= cms_h(strlen($code) <= 32 ? $code : '') ?>">
        <button type="submit">مشاهده دسته‌بندی‌ها</button>
      </div>
    </form>
    <a class="shop-link" href="<?= cms_h($base . '/products/') ?>">مشاهده فروشگاه استارتک ←</a>
  </main>
  <footer>استارتک · همراه شما در بازار قطعات خودرو</footer>
</body>
</html>

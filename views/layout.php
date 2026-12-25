<?php
/** Layout: receives $title, $meta_description, $breadcrumbs (optional), $content. Pure black theme is the default. */
$user = function_exists('current_user') ? current_user() : null;
/* Site identity from admin settings (site_setting()/site_name() when the
   settings layer is loaded), with hard defaults otherwise. */
$defaultSiteName = 'Minecraft Plugin + Discord Bot Dev Auto Agent';
$setting = static function (string $key, mixed $default = ''): mixed {
    if (!function_exists('site_setting')) { return $default; }
    $value = site_setting($key, $default);
    return $value ?? $default;
};
$settingTruthy = static fn (mixed $value): bool =>
    $value === true || $value === 1 || $value === '1' || $value === 'true' || $value === 'on';
$siteName = function_exists('site_name') ? trim((string) site_name()) : trim((string) $setting('site_name', $defaultSiteName));
if ($siteName === '') { $siteName = $defaultSiteName; }
$logoText = trim((string) $setting('logo_text', ''));
if ($logoText === '') { $logoText = $siteName; }
$tagline = trim((string) $setting('tagline', 'Describe it. Build it. Ship it. Real projects from a plain-language prompt — Paper plugins, Discord bots, websites, APIs and tools.'));
$supportEmail = trim((string) $setting('support_email', 'support@rozhost.in'));
$announcementBar = trim((string) $setting('announcement_bar', ''));
$testMode = function_exists('test_mode_enabled')
    ? (bool) test_mode_enabled()
    : $settingTruthy($setting('test_mode', 0));
$maintenanceMode = $settingTruthy($setting('maintenance_mode', 0));
$title = $title ?? $siteName;
$meta_description = $meta_description ?? ($tagline !== '' ? $tagline : 'Describe it. Build it. Ship it. ' . $siteName . ' turns a prompt into a real project.');
$breadcrumbs = $breadcrumbs ?? [];
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$base = '';
if (function_exists('env')) { $base = rtrim((string) (env('APP_URL', '') ?? ''), '/'); }
if ($base === '' && !empty($_SERVER['HTTP_HOST'])) {
    $base = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
}
$canonical = $base . $path;
$flashes = function_exists('peek_flashes') ? peek_flashes() : [];
if (session_status() === PHP_SESSION_ACTIVE) { unset($_SESSION['_flashes']); }
$seo_key = $seo_key ?? (match (true) {
    $path === '/' => 'home',
    str_starts_with($path, '/about') => 'about',
    str_starts_with($path, '/features') => 'features',
    str_starts_with($path, '/pricing') => 'pricing',
    str_starts_with($path, '/contact') => 'contact',
    str_starts_with($path, '/docs') => 'docs',
    str_starts_with($path, '/blog') => 'blog',
    str_contains($path, 'privacy') => 'privacy',
    str_contains($path, 'refund') => 'refund',
    str_contains($path, 'cookies') => 'cookies',
    str_contains($path, 'acceptable') => 'acceptable-use',
    str_starts_with($path, '/legal') || str_starts_with($path, '/terms') => 'terms',
    str_starts_with($path, '/builder') || str_starts_with($path, '/projects') => 'builder',
    str_starts_with($path, '/login') => 'login',
    str_starts_with($path, '/register') => 'register',
    default => 'home',
});
$seo_overrides = $seo_overrides ?? [];
if (!isset($seo_overrides['title']) && isset($title) && $title !== $siteName) { $seo_overrides['title'] = $title; }
if (!isset($seo_overrides['description']) && !empty($meta_description)) { $seo_overrides['description'] = $meta_description; }
if (str_starts_with($path, '/admin') || str_starts_with($path, '/dashboard') || str_starts_with($path, '/settings') || str_starts_with($path, '/profile') || str_starts_with($path, '/credits') || str_starts_with($path, '/buy-credits')) { $seo_overrides['robots'] = 'noindex,nofollow'; }
$nav = [['/', 'Home'], ['/features', 'Features'], ['/pricing', 'Pricing'], ['/docs', 'Docs'], ['/blog', 'Blog'], ['/about', 'About'], ['/contact', 'Contact']];
?>
<!DOCTYPE html>
<html lang="en" data-theme="black">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if (function_exists('render_seo_tags')): ?><?= render_seo_tags(page_seo($seo_key, $seo_overrides)) ?><?php endif; ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@400;500;600;700&family=JetBrains+Mono:wght@400;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/style.css">
</head>
<body>
<?php if ($announcementBar !== ''): ?>
<div class="announcement-bar" role="status"><?= e($announcementBar) ?></div>
<?php endif; ?>
<?php if ($testMode): ?>
<div class="test-mode-banner" role="status">TEST MODE — test keys are active, no real payments are processed.</div>
<?php endif; ?>
<?php if ($maintenanceMode && ($user['role'] ?? '') === 'admin'): ?>
<div class="maintenance-banner" role="status">Maintenance mode is ON — visitors see a maintenance notice. Manage it in <a href="/admin/settings">Site Settings</a>.</div>
<?php endif; ?>
<header class="site-header">
  <div class="container">
    <a class="logo" href="/" aria-label="<?= e($siteName) ?> home"><?= e($logoText) ?></a>
    <button class="nav-toggle" type="button" aria-label="Toggle navigation" aria-expanded="false" aria-controls="site-nav" data-nav-toggle>&#9776;</button>
    <nav id="site-nav" class="site-nav" aria-label="Main navigation">
      <?php foreach ($nav as [$url, $label]): ?>
        <a href="<?= e($url) ?>"<?= $path === $url ? ' aria-current="page" class="active"' : '' ?>><?= e($label) ?></a>
      <?php endforeach; ?>
      <?php if ($user): ?>
        <a href="/dashboard">Dashboard</a>
        <a href="/builder">Builder</a>
        <a href="/ai-docs"<?= str_starts_with($path, '/ai-docs') ? ' aria-current="page" class="active"' : '' ?>>AI Docs</a>
        <a href="/settings/api-keys">API Keys</a>
        <?php if (($user['role'] ?? '') === 'admin'): ?><a href="/admin">Admin</a><?php endif; ?>
        <form method="post" action="/logout" style="display:inline"><?= csrf_field() ?><button class="btn btn-ghost" type="submit">Logout</button></form>
      <?php else: ?>
        <a href="/login">Login</a>
        <a class="btn" href="/register">Get started</a>
      <?php endif; ?>
    </nav>
  </div>
</header>

<main>
  <div class="container">
    <?php if ($breadcrumbs): ?>
    <nav class="breadcrumbs" aria-label="Breadcrumb">
      <ol>
        <?php foreach ($breadcrumbs as $crumb): ?>
          <li><?php if (!empty($crumb['url'])): ?><a href="<?= e($crumb['url']) ?>"><?= e($crumb['label']) ?></a><?php else: ?><span aria-current="page"><?= e($crumb['label']) ?></span><?php endif; ?></li>
        <?php endforeach; ?>
      </ol>
    </nav>
    <?php endif; ?>
    <?php foreach ($flashes as $flash): ?>
      <div class="alert alert-<?= e($flash['type']) ?>" role="status"><?= e($flash['message']) ?></div>
    <?php endforeach; ?>
  </div>
  <?= $content ?? '' ?>
</main>

<footer class="site-footer">
  <div class="container grid grid-3">
    <div>
      <a class="logo" href="/"><?= e($logoText) ?></a>
      <?php if ($tagline !== ''): ?><p class="muted"><?= e($tagline) ?></p><?php endif; ?>
      <p class="muted">Built by <a href="https://its2pawan.us.ci" rel="noopener">Its2Pawan</a>, Delhi, India.</p>
    </div>
    <nav aria-label="Product">
      <h3>Product</h3>
      <ul>
        <li><a href="/">Home</a></li>
        <li><a href="/features">Features</a></li>
        <li><a href="/pricing">Pricing</a></li>
        <li><a href="/docs">Documentation</a></li>
        <li><a href="/docs/getting-started">Getting Started</a></li>
        <li><a href="/about">About</a></li>
        <li><a href="/contact">Contact</a></li>
        <li><a href="/blog">Blog</a></li>
        <li><a href="/tags">Tags</a></li>
        <li><a href="/buy-credits">Buy Credits</a></li>
        <li><a href="/ai-docs">AI Docs</a></li>
        <li><a href="/settings/api-keys">Bring Your Own API Key</a></li>
      </ul>
    </nav>
    <nav aria-label="Legal and support">
      <h3>Legal &amp; Support</h3>
      <ul>
        <li><a href="/legal/terms">Terms of Service</a></li>
        <li><a href="/legal/privacy">Privacy Policy</a></li>
        <li><a href="/legal/refund">Refund Policy</a></li>
        <li><a href="/legal/cookies">Cookie Policy</a></li>
        <li><a href="/legal/acceptable-use">Acceptable Use</a></li>
        <?php if ($supportEmail !== ''): ?><li><a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a></li><?php endif; ?>
        <li><a href="https://github.com/Its2Pawan" rel="noopener">github.com/Its2Pawan</a></li>
        <li><a href="https://its2pawan.us.ci" rel="noopener">its2pawan.us.ci</a></li>
      </ul>
    </nav>
  </div>
  <div class="container">
    <p class="muted">&copy; <?= e(date('Y')) ?> <?= e($siteName) ?>. All rights reserved.</p>
  </div>
</footer>
<script src="/assets/app.js" defer></script>
</body>
</html>

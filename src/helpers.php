<?php
/**
 * Its2Pawan AI Builder — core helpers.
 *
 * Contract used by every controller:
 *   env(k, def)                  read an environment value
 *   e(s)                         HTML-escape a value
 *   csrf_token() / csrf_field()  CSRF token + hidden form field
 *   csrf_check()                 verify CSRF on POST, 419 on failure
 *   redirect(path)               send Location header and stop
 *   flash(msg, type)             queue a flash message
 *   render_flashes()             HTML for queued flashes (clears them)
 *   current_user()               logged-in user row or null
 *   require_login()              bounce guests to /login
 *   require_admin()              bounce non-admins with 403
 *   view(name, data)             render views/{name}.php inside layout.php
 *   seo(title, desc)             SEO data array for view()
 *   json_response(data, status)  JSON response and stop
 *   add_credits(uid, amt, why)   atomic balance change + ledger row
 *   rate_limit(key, max, secs)   fixed-window rate limit, bool
 *   now()                        UTC timestamp 'Y-m-d H:i:s'
 *
 * Sandbox helpers (per-user, per-project isolated file storage):
 *   sandbox_dir(uid, pid)              storage/sandboxes/{uid}/{pid}
 *   project_files_dir(pid, uid = null) sandbox_dir(...)/files
 *   sandbox_size(uid, pid)             bytes used (recursive)
 *   sandbox_quota_bytes()              SANDBOX_QUOTA_MB (default 50) in bytes
 *   sandbox_over_quota(uid, pid, add)  would this exceed the quota?
 *   safe_sandbox_path(uid, pid, rel)   absolute path or null on traversal
 */

declare(strict_types=1);

/* --------------------------------------------------------------------- env */

/**
 * Read an environment value (from .env via bootstrap, or the real
 * environment). Returns $default when the key is missing or empty-string
 * values are kept as '' only when the key is actually set.
 */
function env(string $key, mixed $default = null): mixed
{
    if (array_key_exists($key, $_ENV)) {
        return $_ENV[$key];
    }
    if (array_key_exists($key, $_SERVER) && is_string($_SERVER[$key])) {
        return $_SERVER[$key];
    }
    $value = getenv($key);
    return $value === false ? $default : $value;
}

function env_bool(string $key, bool $default = false): bool
{
    $value = env($key, null);
    if ($value === null) {
        return $default;
    }
    if (is_bool($value)) {
        return $value;
    }
    return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
}

function env_int(string $key, int $default = 0): int
{
    $value = env($key, null);
    return $value === null || $value === '' ? $default : (int) $value;
}

/* ---------------------------------------------------------------- escaping */

/** HTML-escape any value for safe output in templates. */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Current UTC time as 'Y-m-d H:i:s' (matches SQLite datetime('now')). */
function now(): string
{
    return gmdate('Y-m-d H:i:s');
}

/* -------------------------------------------------------------------- CSRF */

function csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        // CLI / tests: keep a process-local token.
        static $cliToken = null;
        return $cliToken ??= bin2hex(random_bytes(32));
    }
    if (empty($_SESSION['_csrf']) || !is_string($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

/** Hidden form field carrying the CSRF token. Include in every POST form. */
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/**
 * Verify the CSRF token on POST requests (form field _csrf or the
 * X-CSRF-Token header for fetch() calls). Non-POST requests pass.
 * On failure the request stops with HTTP 419.
 */
function csrf_check(): bool
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        return true;
    }

    $sent = '';
    if (isset($_POST['_csrf']) && is_string($_POST['_csrf'])) {
        $sent = $_POST['_csrf'];
    } elseif (isset($_SERVER['HTTP_X_CSRF_TOKEN']) && is_string($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        $sent = $_SERVER['HTTP_X_CSRF_TOKEN'];
    }

    if ($sent === '' || !hash_equals(csrf_token(), $sent)) {
        http_response_code(419);
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=UTF-8');
        }
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>419 — Session expired</title></head>'
            . '<body style="background:#050505;color:#f5f5f5;font-family:system-ui,sans-serif;'
            . 'display:grid;place-items:center;min-height:100vh;margin:0;text-align:center">'
            . '<main><h1>419</h1><p>Your session expired or the form token is missing. '
            . 'Please go back, refresh the page and try again.</p>'
            . '<p><a href="/" style="color:#fff">Back to home</a></p></main></body></html>';
        exit;
    }

    return true;
}

/* --------------------------------------------------------------- redirects */

/** Redirect to a local path (or absolute URL) and stop execution. */
function redirect(string $path, int $status = 302)
{
    if (!headers_sent()) {
        header('Location: ' . $path, true, $status);
    } else {
        echo '<script>window.location.href = ' . json_encode($path) . ';</script>';
    }
    exit;
}

/** Send a JSON response and stop execution. */
function json_response(mixed $data, int $status = 200)
{
    http_response_code($status);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=UTF-8');
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/* ------------------------------------------------------------------ flashes */

/** Queue a flash message for the next rendered page. Types: success|error|info */
function flash(string $message, string $type = 'info'): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['_flashes'][] = ['message' => $message, 'type' => $type];
    }
}

/** Return queued flashes as HTML and clear them. */
function render_flashes(): string
{
    $flashes = [];
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['_flashes'])) {
        $flashes = (array) $_SESSION['_flashes'];
        unset($_SESSION['_flashes']);
    }

    $html = '';
    foreach ($flashes as $item) {
        $type = preg_replace('/[^a-z]/', '', strtolower((string) ($item['type'] ?? 'info')));
        $html .= '<div class="flash flash-' . e($type !== '' ? $type : 'info') . '" role="status">'
            . e($item['message'] ?? '') . '</div>' . "\n";
    }
    return $html;
}

/** Raw queued flashes without clearing (layout may render them itself). */
function peek_flashes(): array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return [];
    }
    return array_values((array) ($_SESSION['_flashes'] ?? []));
}

/* --------------------------------------------------------------------- auth */

/**
 * The logged-in user row (id, email, username, role, credits, created_at)
 * or null for guests. Cached per request; pass true to force a re-read
 * (e.g. right after a credit change).
 */
function current_user(bool $refresh = false): ?array
{
    static $cached = false;
    static $user = null;

    if ($cached && !$refresh) {
        return $user;
    }
    $cached = true;
    $user = null;

    $id = (int) ($_SESSION['user_id'] ?? 0);
    if ($id <= 0) {
        return null;
    }

    try {
        $stmt = db()->prepare(
            'SELECT id, email, username, role, credits, created_at
             FROM users WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        $user = is_array($row) ? $row : null;
    } catch (Throwable) {
        $user = null;
    }

    if ($user === null && session_status() === PHP_SESSION_ACTIVE) {
        unset($_SESSION['user_id']);
    }

    return $user;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function is_admin(): bool
{
    $user = current_user();
    return $user !== null && ($user['role'] ?? 'user') === 'admin';
}

/** Require a logged-in user; guests are sent to /login. Returns the user. */
function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        flash('Please log in to continue.', 'error');
        redirect('/login');
    }
    return $user;
}

/** Require an admin user; everyone else gets a 403. Returns the user. */
function require_admin(): array
{
    $user = require_login();
    if (($user['role'] ?? 'user') !== 'admin') {
        http_response_code(403);
        $viewFile = BASE_PATH . '/views/pages/errors/403.php';
        if (is_file($viewFile)) {
            view('pages/errors/403', ['title' => '403 — Forbidden']);
        } else {
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
                . '<title>403 — Forbidden</title></head>'
                . '<body style="background:#050505;color:#f5f5f5;font-family:system-ui,sans-serif;'
                . 'display:grid;place-items:center;min-height:100vh;margin:0;text-align:center">'
                . '<main><h1>403</h1><p>You do not have access to this page.</p>'
                . '<p><a href="/" style="color:#fff">Back to home</a></p></main></body></html>';
        }
        exit;
    }
    return $user;
}

/* ------------------------------------------------- site settings (contract) */

/** Default public site name when nothing is configured. */
const DEFAULT_SITE_NAME = 'Minecraft Plugin + Discord Bot Dev Auto Agent';
/** Pre-rename brand string still present in registry/controller titles. */
const LEGACY_SITE_NAME = 'Its2Pawan AI Builder';

/**
 * Effective site name: admin Site Settings (site_name() from
 * src/site_settings.php) win, then SITE_NAME / a customised APP_NAME env,
 * then DEFAULT_SITE_NAME. Never returns the legacy brand by default.
 */
function resolved_site_name(): string
{
    if (function_exists('site_name')) {
        try {
            $name = trim((string) site_name());
            if ($name !== '') {
                return $name;
            }
        } catch (Throwable) {
            // Settings store not ready (pre-install) — fall through to env.
        }
    }
    foreach (['SITE_NAME', 'APP_NAME'] as $key) {
        $name = trim((string) env($key, ''));
        if ($name !== '' && $name !== LEGACY_SITE_NAME) {
            return $name;
        }
    }
    return DEFAULT_SITE_NAME;
}

/** Swap the legacy brand in a title/description for the effective name. */
function brand_replace_site_name(string $text): string
{
    return str_replace(LEGACY_SITE_NAME, resolved_site_name(), $text);
}

/** Testing mode: Site Settings contract, else TEST_MODE env (default off). */
function resolved_test_mode(): bool
{
    if (function_exists('test_mode_enabled')) {
        try {
            return (bool) test_mode_enabled();
        } catch (Throwable) {
        }
    }
    return env_bool('TEST_MODE', false);
}

/** Maintenance mode: Site Settings contract, else MAINTENANCE_MODE env. */
function resolved_maintenance_mode(): bool
{
    if (function_exists('maintenance_enabled')) {
        try {
            return (bool) maintenance_enabled();
        } catch (Throwable) {
        }
    }
    return env_bool('MAINTENANCE_MODE', false);
}

/** Registration open? Site Settings contract, else REGISTRATION_ENABLED. */
function resolved_registration_enabled(): bool
{
    if (function_exists('registration_enabled')) {
        try {
            return (bool) registration_enabled();
        } catch (Throwable) {
        }
    }
    return env_bool('REGISTRATION_ENABLED', true);
}

/* ---------------------------------------------------------------------- SEO */

/**
 * Build SEO data for view():
 *   view('pages/home', seo('Title', 'Description') + ['plans' => $plans]);
 * or pass it nested: view('pages/home', ['seo' => seo('Title', 'Desc')]);
 *
 * Returns title + meta_description + a meta array (description, Open Graph,
 * Twitter card, canonical) that layout.php can print.
 */
function seo(string $title, string $description = '', array $extra = []): array
{
    $appName = resolved_site_name();
    $title = brand_replace_site_name($title);
    $description = brand_replace_site_name($description);
    $baseUrl = rtrim((string) env('APP_URL', ''), '/');
    $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
    $canonical = $extra['canonical'] ?? ($baseUrl !== '' ? $baseUrl . $path : $path);

    $meta = [
        'description'        => $description,
        'canonical'          => $canonical,
        'og:title'           => $title,
        'og:description'     => $description,
        'og:type'            => $extra['og:type'] ?? 'website',
        'og:url'             => $canonical,
        'og:site_name'       => $appName,
        'twitter:card'       => 'summary_large_image',
        'twitter:title'      => $title,
        'twitter:description' => $description,
    ];
    if (!empty($extra['og:image'])) {
        $meta['og:image'] = $extra['og:image'];
        $meta['twitter:image'] = $extra['og:image'];
    }
    foreach ($extra as $key => $value) {
        if (!isset($meta[$key]) && is_string($value)) {
            $meta[$key] = $value;
        }
    }

    return [
        'title'            => $title,
        'meta_description' => $description,
        'meta'             => $meta,
        'canonical'        => $canonical,
    ];
}

/* --------------------------------------------------------------------- view */

/**
 * Render views/{$name}.php inside views/layout.php and echo the result.
 *
 * $data keys become template variables. The layout always receives:
 *   $title            page title (data['title'] or APP_NAME)
 *   $meta             SEO meta array (see seo())
 *   $meta_description plain description string
 *   $content          rendered inner view HTML
 *   $user             current_user() or null
 *   $flashes          queued flash messages (raw array)
 *   $breadcrumbs      data['breadcrumbs'] or []
 *   $canonical        canonical URL
 *
 * Pass ['layout' => false] in $data to render the view without the layout.
 */
function view(string $name, array $data = [])
{
    $name = trim(str_replace('\\', '/', $name), '/');
    if ($name === '' || str_contains($name, '..') || !preg_match('#^[A-Za-z0-9_/-]+$#', $name)) {
        throw new InvalidArgumentException("Invalid view name: {$name}");
    }

    // Accept seo() output nested under 'seo' as well as flat keys.
    if (isset($data['seo']) && is_array($data['seo'])) {
        $data = array_merge($data['seo'], $data);
        unset($data['seo']);
    }

    $viewFile = BASE_PATH . '/views/' . $name . '.php';
    if (!is_file($viewFile)) {
        throw new RuntimeException("View not found: views/{$name}.php");
    }

    $appName = resolved_site_name();
    $title = brand_replace_site_name((string) ($data['title'] ?? $appName));
    $metaDescription = (string) ($data['meta_description']
        ?? (is_array($data['meta'] ?? null) ? ($data['meta']['description'] ?? '') : '')
        ?? '');
    $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [
        'description' => $metaDescription,
    ];
    $canonical = (string) ($data['canonical'] ?? ($meta['canonical'] ?? ''));

    if (isset($meta['og:site_name'])) {
        $meta['og:site_name'] = $appName;
    }
    $data['title'] = $title;
    $data['site_name'] = $data['site_name'] ?? $appName;
    $data['test_mode'] = $data['test_mode'] ?? resolved_test_mode();
    $data['maintenance_mode'] = $data['maintenance_mode'] ?? resolved_maintenance_mode();
    $data['meta'] = $meta;
    $data['meta_description'] = $metaDescription;
    $data['canonical'] = $canonical;
    if (!array_key_exists('user', $data)) {
        $data['user'] = current_user();
    }
    if (!array_key_exists('breadcrumbs', $data)) {
        $data['breadcrumbs'] = [];
    }

    // Render the inner view.
    $render = static function (string $__file, array $__data): string {
        extract($__data, EXTR_SKIP);
        ob_start();
        try {
            require $__file;
        } catch (Throwable $ex) {
            ob_end_clean();
            throw $ex;
        }
        return (string) ob_get_clean();
    };

    $content = $render($viewFile, $data);

    $useLayout = ($data['layout'] ?? true) !== false;
    $layoutFile = BASE_PATH . '/views/layout.php';
    if (!$useLayout || !is_file($layoutFile)) {
        echo $content;
        return null;
    }

    $layoutData = $data;
    $layoutData['content'] = $content;
    $layoutData['title'] = $title;
    $layoutData['meta'] = $meta;
    $layoutData['meta_description'] = $metaDescription;
    $layoutData['canonical'] = $canonical;
    $layoutData['flashes'] = peek_flashes();
    $layoutData['flash'] = $layoutData['flashes'];

    echo $render($layoutFile, $layoutData);

    // Flashes are consumed by rendering a page. If the layout did not print
    // them itself, they still clear here so they never repeat forever.
    if (session_status() === PHP_SESSION_ACTIVE) {
        unset($_SESSION['_flashes']);
    }

    return null;
}

/* ------------------------------------------------------------------ credits */

/**
 * Atomically change a user's credit balance and write the ledger row.
 *
 * Returns the new balance, or false when the user does not exist or the
 * change would push the balance below zero (nothing is written then).
 * Positive $amount grants credits, negative $amount spends them.
 */
function add_credits(int $userId, int $amount, string $reason): int|false
{
    $pdo = db();
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        // BEGIN IMMEDIATE takes the write lock up front, so two parallel
        // requests cannot both pass the balance check.
        $pdo->exec('BEGIN IMMEDIATE');
    }

    try {
        $stmt = $pdo->prepare('SELECT credits FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $current = $stmt->fetchColumn();
        if ($current === false) {
            if ($ownTransaction) {
                $pdo->exec('ROLLBACK');
            }
            return false;
        }

        $newBalance = (int) $current + $amount;
        if ($newBalance < 0) {
            if ($ownTransaction) {
                $pdo->exec('ROLLBACK');
            }
            return false;
        }

        $update = $pdo->prepare('UPDATE users SET credits = ? WHERE id = ?');
        $update->execute([$newBalance, $userId]);

        $ledger = $pdo->prepare(
            'INSERT INTO credit_transactions (user_id, amount, reason, created_at)
             VALUES (?, ?, ?, ?)'
        );
        $ledger->execute([$userId, $amount, $reason, now()]);

        if ($ownTransaction) {
            $pdo->exec('COMMIT');
        }
        return $newBalance;
    } catch (Throwable $ex) {
        if ($ownTransaction) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // Transaction already gone; surface the original error.
            }
        }
        throw $ex;
    }
}

/* -------------------------------------------------------------- rate limit */

/**
 * Fixed-window rate limit backed by the attempts table.
 * Returns true when the action is allowed (and counts it), false when the
 * caller has already hit $max attempts inside the current $windowSec window.
 *
 * Example: if (!rate_limit('login:' . $ip, 5, 900)) { ...too many... }
 */
function rate_limit(string $key, int $max, int $windowSec): bool
{
    if ($max <= 0 || $windowSec <= 0) {
        return false;
    }

    $pdo = db();
    $nowTs = time();
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->exec('BEGIN IMMEDIATE');
    }

    try {
        $stmt = $pdo->prepare('SELECT count, window_start FROM attempts WHERE key = ? LIMIT 1');
        $stmt->execute([$key]);
        $row = $stmt->fetch();

        if (!is_array($row) || ($nowTs - (int) $row['window_start']) >= $windowSec) {
            $reset = $pdo->prepare(
                'INSERT INTO attempts (key, count, window_start) VALUES (?, 1, ?)
                 ON CONFLICT(key) DO UPDATE SET count = 1, window_start = excluded.window_start'
            );
            $reset->execute([$key, $nowTs]);
            if ($ownTransaction) {
                $pdo->exec('COMMIT');
            }
            return true;
        }

        if ((int) $row['count'] >= $max) {
            if ($ownTransaction) {
                $pdo->exec('COMMIT');
            }
            return false;
        }

        $bump = $pdo->prepare('UPDATE attempts SET count = count + 1 WHERE key = ?');
        $bump->execute([$key]);
        if ($ownTransaction) {
            $pdo->exec('COMMIT');
        }
        return true;
    } catch (Throwable $ex) {
        if ($ownTransaction) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // Ignore; surface the original error.
            }
        }
        throw $ex;
    }
}

/* ------------------------------------------------------------------ sandbox */

/**
 * Isolated per-user, per-project sandbox directory:
 *   storage/sandboxes/{user_id}/{project_id}
 * The directory is NOT created here; use ensure_sandbox() for that.
 */
function sandbox_dir(int $userId, int $projectId): string
{
    return STORAGE_PATH . '/sandboxes/' . $userId . '/' . $projectId;
}

/**
 * Where a project's generated files live: inside its sandbox.
 *   project_files_dir($projectId)            owner looked up from the DB
 *   project_files_dir($projectId, $userId)   explicit owner (preferred)
 */
function project_files_dir(int $projectId, ?int $userId = null): string
{
    if ($userId === null) {
        try {
            $stmt = db()->prepare('SELECT user_id FROM projects WHERE id = ? LIMIT 1');
            $stmt->execute([$projectId]);
            $owner = $stmt->fetchColumn();
            $userId = $owner === false ? 0 : (int) $owner;
        } catch (Throwable) {
            $userId = 0;
        }
    }
    return sandbox_dir($userId, $projectId) . '/files';
}

/** Create the sandbox + files directories when missing. Returns files dir. */
function ensure_sandbox(int $userId, int $projectId): string
{
    $filesDir = sandbox_dir($userId, $projectId) . '/files';
    if (!is_dir($filesDir) && !mkdir($filesDir, 0775, true) && !is_dir($filesDir)) {
        throw new RuntimeException("Cannot create sandbox directory: {$filesDir}");
    }
    return $filesDir;
}

/** Total bytes used by a sandbox (recursive). 0 when it does not exist. */
function sandbox_size(int $userId, int $projectId): int
{
    $dir = sandbox_dir($userId, $projectId);
    if (!is_dir($dir)) {
        return 0;
    }

    $total = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile() && !$file->isLink()) {
            $total += (int) $file->getSize();
        }
    }
    return $total;
}

/** Per-sandbox quota in bytes from SANDBOX_QUOTA_MB (default 50 MB). */
function sandbox_quota_bytes(): int
{
    $mb = env_int('SANDBOX_QUOTA_MB', 50);
    if ($mb <= 0) {
        $mb = 50;
    }
    return $mb * 1024 * 1024;
}

/**
 * True when the sandbox already exceeds its quota, or would exceed it after
 * adding $additionalBytes more.
 */
function sandbox_over_quota(int $userId, int $projectId, int $additionalBytes = 0): bool
{
    return sandbox_size($userId, $projectId) + max(0, $additionalBytes)
        > sandbox_quota_bytes();
}

/**
 * Resolve a user-supplied relative path inside a project sandbox.
 *
 * Returns the absolute path (the file does not need to exist yet), or null
 * when the path tries to escape the sandbox: ".." traversal, absolute paths,
 * drive letters, NUL bytes, or a symlink pointing outside.
 *
 *   $path = safe_sandbox_path($uid, $pid, 'src/index.php');
 *   if ($path === null) { json_response(['error' => 'Invalid path'], 422); }
 */
function safe_sandbox_path(int $userId, int $projectId, string $relative): ?string
{
    if (str_contains($relative, "\0")) {
        return null;
    }

    $relative = trim(str_replace('\\', '/', $relative));
    if ($relative === '' || $relative === '.') {
        return sandbox_dir($userId, $projectId);
    }
    // Absolute paths and Windows drive paths are never allowed.
    if (str_starts_with($relative, '/') || preg_match('/^[A-Za-z]:/', $relative)) {
        return null;
    }

    $parts = [];
    foreach (explode('/', $relative) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            if ($parts === []) {
                return null; // would escape the sandbox
            }
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }

    $base = sandbox_dir($userId, $projectId);
    $path = $parts === [] ? $base : $base . '/' . implode('/', $parts);

    // If the target (or its nearest existing parent) is a symlink, make sure
    // the real location still lives inside the sandbox.
    $existing = $path;
    while (!file_exists($existing) && !is_link($existing) && str_contains($existing, '/')) {
        $existing = dirname($existing);
    }
    if (is_link($existing) || file_exists($existing)) {
        $realBase = realpath($base);
        $realExisting = realpath($existing);
        if ($realBase !== false && $realExisting !== false) {
            $realBase = rtrim(str_replace('\\', '/', $realBase), '/');
            $realExisting = str_replace('\\', '/', $realExisting);
            if ($realExisting !== $realBase
                && !str_starts_with($realExisting, $realBase . '/')) {
                return null;
            }
        } elseif (is_link($existing)) {
            return null; // dangling symlink — refuse to follow it
        }
    }

    return $path;
}

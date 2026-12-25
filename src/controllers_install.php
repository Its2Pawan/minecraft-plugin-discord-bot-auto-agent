<?php
/**
 * Its2Pawan AI Builder — web installer (/install).
 *
 * Loaded automatically by src/bootstrap.php (glob src/controllers_*.php).
 * Route wiring (add to app_routes() in src/app.php):
 *
 *   [['GET', 'POST'], '#^/install$#', 'install_handle'],
 *
 * Flow: requirements check (PHP version, extensions, writable storage)
 * -> site settings + first admin form -> migrate/seed -> create admin ->
 * save settings -> write storage/installed.lock -> redirect to /login.
 *
 * Safety: once storage/installed.lock exists — or any admin account
 * already exists — the installer answers 403 forever. install.sh writes
 * the same lock, so CLI installs close the web installer too. To re-run
 * the installer on purpose, delete storage/installed.lock AND remove all
 * admin accounts first (or just use `php cli admin:create` instead).
 *
 * CSRF: the router already csrf_check()s every POST; install_submit()
 * checks again so the handler stays safe even if wired differently.
 */

declare(strict_types=1);

/** Currencies offered by the installer (stored in settings + .env). */
function install_currencies(): array
{
    return ['INR', 'USD', 'EUR', 'GBP', 'AED'];
}

function install_lock_path(): string
{
    return STORAGE_PATH . '/installed.lock';
}

/** True when the installer must stay closed. */
function install_is_locked(): bool
{
    if (is_file(install_lock_path())) {
        return true;
    }
    // Defence in depth: a live site whose lock file was lost (e.g. storage
    // restored without it) must not reopen the installer to strangers.
    try {
        $admins = (int) db()->query(
            "SELECT COUNT(*) FROM users WHERE role = 'admin'"
        )->fetchColumn();
        return $admins > 0;
    } catch (Throwable) {
        return false; // DB not migrated yet: fresh install, stay open.
    }
}

/**
 * Requirement rows: [label, ok, detail, required].
 * Required failures block installation; optional ones only warn.
 */
function install_requirements(): array
{
    $rows = [];

    $rows[] = [
        'PHP version >= 8.1',
        version_compare(PHP_VERSION, '8.1.0', '>='),
        'Running PHP ' . PHP_VERSION,
        true,
    ];

    $extensions = [
        'pdo'        => 'PDO (database layer)',
        'pdo_sqlite' => 'PDO SQLite (database driver)',
        'mbstring'   => 'mbstring (text handling)',
        'curl'       => 'cURL (AI + payment APIs)',
        'zip'        => 'Zip (project downloads)',
        'gd'         => 'GD (image handling)',
        'xml'        => 'XML (parsing)',
        'openssl'    => 'OpenSSL (tokens + signatures)',
        'json'       => 'JSON',
    ];
    foreach ($extensions as $ext => $label) {
        $rows[] = [
            $label,
            extension_loaded($ext),
            extension_loaded($ext) ? 'Loaded' : "Missing — install php-{$ext}",
            // gd/xml improve features but the app boots without them.
            !in_array($ext, ['gd', 'xml'], true),
        ];
    }

    $storageWritable = is_dir(STORAGE_PATH) && is_writable(STORAGE_PATH);
    $rows[] = [
        'storage/ directory writable',
        $storageWritable,
        $storageWritable
            ? STORAGE_PATH
            : 'Not writable — chmod 775 storage and give it to the web user (www-data)',
        true,
    ];

    foreach (['logs', 'projects', 'sandboxes', 'cache'] as $sub) {
        $dir = STORAGE_PATH . '/' . $sub;
        $ok = is_dir($dir) ? is_writable($dir) : $storageWritable;
        $rows[] = [
            "storage/{$sub}/ writable",
            $ok,
            is_dir($dir) ? $dir : 'Will be created during install',
            true,
        ];
    }

    $dbPath = trim((string) env('DB_PATH', ''));
    $dbFile = $dbPath !== '' ? $dbPath : STORAGE_PATH . '/app.sqlite';
    $dbOk = is_file($dbFile) ? is_writable($dbFile) : $storageWritable;
    $rows[] = [
        'SQLite database writable',
        $dbOk,
        is_file($dbFile) ? $dbFile . ' (existing data is kept)' : 'Will be created at ' . $dbFile,
        true,
    ];

    $envFile = BASE_PATH . '/.env';
    $rows[] = [
        '.env file writable (site settings)',
        is_file($envFile) ? is_writable($envFile) : is_writable(BASE_PATH),
        is_file($envFile)
            ? (is_writable($envFile) ? $envFile : $envFile . ' exists but is read-only — settings will be saved to the database only')
            : 'No .env yet — one will be created if the project root is writable',
        false,
    ];

    return $rows;
}

function install_requirements_ok(array $rows): bool
{
    foreach ($rows as [, $ok, , $required]) {
        if ($required && !$ok) {
            return false;
        }
    }
    return true;
}

/** 403 page used once installation is complete. */
function install_locked_response(): void
{
    http_response_code(403);
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>403 — Already installed</title></head>'
        . '<body style="background:#050505;color:#f5f5f5;font-family:system-ui,sans-serif;'
        . 'display:grid;place-items:center;min-height:100vh;margin:0;padding:24px;text-align:center">'
        . '<main><h1 style="font-size:64px;margin:0">403</h1>'
        . '<p>This site is already installed, so the installer is locked.</p>'
        . '<p><a href="/" style="color:#fff">Back to home</a> · '
        . '<a href="/login" style="color:#fff">Login</a></p></main></body></html>';
}

/** Single entry point for GET + POST /install. */
function install_handle(): void
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        install_submit();
        return;
    }
    install_page();
}

/** Alias matching the page_* naming style used by other controllers. */
function page_install(): void
{
    install_handle();
}

function install_page(array $errors = [], array $old = []): void
{
    if (install_is_locked()) {
        install_locked_response();
        return;
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');

    $old += [
        'site_name'      => (string) env('APP_NAME', 'Its2Pawan AI Builder'),
        'site_url'       => rtrim((string) env('APP_URL', ''), '/') !== ''
            ? rtrim((string) env('APP_URL'), '/')
            : $scheme . '://' . $host,
        'currency'       => strtoupper((string) env('CURRENCY', 'INR')),
        'admin_email'    => (string) env('ADMIN_EMAIL', ''),
        'admin_username' => '',
    ];

    $requirements = install_requirements();

    view('pages/install', [
        'title'        => 'Install — Its2Pawan AI Builder',
        'meta_description' => 'Set up your Its2Pawan AI Builder site: requirements check, site settings and first admin account.',
        'requirements' => $requirements,
        'requirements_ok' => install_requirements_ok($requirements),
        'errors'       => $errors,
        'old'          => $old,
        'currencies'   => install_currencies(),
    ]);
}

function install_submit(): void
{
    if (install_is_locked()) {
        install_locked_response();
        return;
    }

    csrf_check(); // router checks too; harmless to verify twice

    $input = static fn (string $key): string =>
        trim((string) ($_POST[$key] ?? ''));

    $old = [
        'site_name'      => $input('site_name'),
        'site_url'       => rtrim($input('site_url'), '/'),
        'currency'       => strtoupper($input('currency')),
        'admin_email'    => strtolower($input('admin_email')),
        'admin_username' => $input('admin_username'),
    ];
    $password = (string) ($_POST['admin_password'] ?? '');
    $confirm  = (string) ($_POST['admin_password_confirm'] ?? '');

    $errors = [];
    if (!install_requirements_ok(install_requirements())) {
        $errors[] = 'Some required server checks failed. Fix them (see the list above) and try again.';
    }
    if ($old['site_name'] === '' || mb_strlen($old['site_name']) > 80) {
        $errors[] = 'Site name is required (max 80 characters).';
    }
    if (filter_var($old['site_url'], FILTER_VALIDATE_URL) === false
        || !preg_match('#^https?://#i', $old['site_url'])) {
        $errors[] = 'Site URL must be a valid http:// or https:// URL.';
    }
    if (!in_array($old['currency'], install_currencies(), true)) {
        $errors[] = 'Please pick a supported currency.';
    }
    if (filter_var($old['admin_email'], FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'Admin email is not a valid email address.';
    }
    if ($old['admin_username'] !== ''
        && !preg_match('/^[A-Za-z0-9_.\-]{3,30}$/', $old['admin_username'])) {
        $errors[] = 'Admin username must be 3-30 characters: letters, digits, _ . -';
    }
    if (strlen($password) < 8) {
        $errors[] = 'Admin password must be at least 8 characters.';
    } elseif (!hash_equals($password, $confirm)) {
        $errors[] = 'Admin passwords do not match.';
    }

    if ($errors !== []) {
        http_response_code(422);
        install_page($errors, $old);
        return;
    }

    try {
        // 1. Storage sub-directories + database schema + plan seed.
        foreach (['logs', 'projects', 'sandboxes', 'cache', 'backups'] as $sub) {
            $dir = STORAGE_PATH . '/' . $sub;
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
        migrate_db();
        db_seed_plans(db());

        // 2. First admin account (create, or promote if the email exists).
        $pdo = db();
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$old['admin_email']]);
        $existingId = $stmt->fetchColumn();

        if ($existingId !== false) {
            $upd = $pdo->prepare(
                "UPDATE users SET role = 'admin', password_hash = ? WHERE id = ?"
            );
            $upd->execute([password_hash($password, PASSWORD_DEFAULT), (int) $existingId]);
        } else {
            $username = $old['admin_username'] !== ''
                ? $old['admin_username']
                : install_username_for($old['admin_email']);
            $check = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
            $check->execute([$username]);
            if ((int) $check->fetchColumn() > 0) {
                http_response_code(422);
                install_page(
                    ["Username '{$username}' is already taken. Pick another."],
                    $old
                );
                return;
            }
            $insert = $pdo->prepare(
                "INSERT INTO users (email, username, password_hash, role, credits, created_at)
                 VALUES (?, ?, ?, 'admin', ?, ?)"
            );
            $insert->execute([
                $old['admin_email'],
                $username,
                password_hash($password, PASSWORD_DEFAULT),
                max(0, (int) env('SIGNUP_CREDITS', 100)),
                now(),
            ]);
        }

        // 3. Site settings: database first (always works), .env best-effort.
        setting_set('site_name', $old['site_name']);
        setting_set('site_url', $old['site_url']);
        setting_set('currency', $old['currency']);
        setting_set('installed_at', now());
        install_update_env([
            'APP_NAME'    => $old['site_name'],
            'APP_URL'     => $old['site_url'],
            'ADMIN_EMAIL' => $old['admin_email'],
            'CURRENCY'    => $old['currency'],
        ]);

        // 4. Lock the installer permanently.
        $lockWritten = @file_put_contents(
            install_lock_path(),
            "Installed at " . now() . " UTC via web installer.\n"
            . "Delete this file only to deliberately re-open /install\n"
            . "(an existing admin account keeps it locked regardless).\n"
        );
        if ($lockWritten === false) {
            // The admin-exists check still keeps /install closed, but tell
            // the operator the lock file itself could not be written.
            error_log('[install] could not write ' . install_lock_path());
        }
    } catch (Throwable $ex) {
        error_log('[install] ' . $ex->getMessage());
        http_response_code(500);
        install_page(
            ['Installation failed: ' . $ex->getMessage()
                . ' — check storage/ permissions and storage/logs/php-error.log.'],
            $old
        );
        return;
    }

    flash('Installation complete. Login with your admin account to open /admin.', 'success');
    redirect('/login');
}

/** Derive a free username from an email local part. */
function install_username_for(string $email): string
{
    $local = strtolower((string) strstr($email, '@', true));
    $base = preg_replace('/[^a-z0-9_.\-]/', '_', $local) ?? 'admin';
    $base = trim($base, '._-');
    if (strlen($base) < 3) {
        $base = str_pad($base === '' ? 'admin' : $base, 3, '_');
    }
    $base = substr($base, 0, 24);

    $candidate = $base;
    $suffix = 1;
    $stmt = db()->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
    while (true) {
        $stmt->execute([$candidate]);
        if ((int) $stmt->fetchColumn() === 0) {
            return $candidate;
        }
        $suffix++;
        $candidate = $base . $suffix;
    }
}

/**
 * Best-effort .env update: replaces existing KEY= lines, appends missing
 * keys, creates the file when the project root is writable. Values with
 * spaces or special characters are double-quoted. Returns success.
 * Never touches keys it was not asked about (secrets stay intact).
 */
function install_update_env(array $values): bool
{
    $envFile = BASE_PATH . '/.env';
    $lines = [];
    if (is_file($envFile)) {
        if (!is_writable($envFile)) {
            return false;
        }
        $lines = file($envFile, FILE_IGNORE_NEW_LINES) ?: [];
    } elseif (!is_writable(BASE_PATH)) {
        return false;
    }

    $format = static function (string $value): string {
        if ($value === '' || preg_match('/^[A-Za-z0-9_.\/:@-]+$/', $value)) {
            return $value;
        }
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    };

    $remaining = $values;
    foreach ($lines as $i => $line) {
        if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=/', $line, $m)
            && array_key_exists($m[1], $remaining)) {
            $lines[$i] = $m[1] . '=' . $format((string) $remaining[$m[1]]);
            unset($remaining[$m[1]]);
        }
    }
    foreach ($remaining as $key => $value) {
        $lines[] = $key . '=' . $format((string) $value);
    }

    return @file_put_contents($envFile, implode("\n", $lines) . "\n") !== false;
}

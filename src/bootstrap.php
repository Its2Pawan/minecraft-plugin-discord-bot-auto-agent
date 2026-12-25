<?php
/**
 * Its2Pawan AI Builder — application bootstrap.
 *
 * Loaded once by public/index.php before the router (src/app.php):
 *   1. defines BASE_PATH / STORAGE_PATH
 *   2. loads the root .env file (KEY=VALUE lines)
 *   3. installs error + exception handling (custom 500 view or black page)
 *   4. starts the session (httponly, SameSite=Lax cookie)
 *   5. requires helpers, db, markdown and every src/controllers_*.php
 *   6. migrates the database from database/schema.sql and seeds plans
 *
 * PHP 8.1+, PDO SQLite, no Composer.
 */

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('STORAGE_PATH', BASE_PATH . '/storage');

/* -------------------------------------------------------------- .env loader */

/**
 * Load KEY=VALUE pairs from the project-root .env into $_ENV / $_SERVER /
 * putenv(). Existing real environment values win over the file.
 * Supports comments (#), blank lines, `export KEY=...`, and single/double
 * quoted values. A missing .env is fine — defaults in code take over.
 */
function load_env_file(string $path): void
{
    if (!is_file($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (str_starts_with($line, 'export ')) {
            $line = trim(substr($line, 7));
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }

        $key = trim(substr($line, 0, $pos));
        $value = trim(substr($line, $pos + 1));
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
            continue;
        }

        $length = strlen($value);
        if ($length >= 2
            && (($value[0] === '"' && $value[$length - 1] === '"')
                || ($value[0] === "'" && $value[$length - 1] === "'"))) {
            $quote = $value[0];
            $value = substr($value, 1, -1);
            if ($quote === '"') {
                $value = str_replace(['\\n', '\\r', '\\t', '\\"'], ["\n", "\r", "\t", '"'], $value);
            }
        } else {
            // Unquoted value: strip an inline comment ("value # note").
            $commentPos = strpos($value, ' #');
            if ($commentPos !== false) {
                $value = trim(substr($value, 0, $commentPos));
            }
        }

        if (getenv($key) === false && !array_key_exists($key, $_ENV)) {
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key . '=' . $value);
        }
    }
}

load_env_file(BASE_PATH . '/.env');

/* ----------------------------------------------------------- error handling */

$appDebug = in_array(
    strtolower(trim((string) ($_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG') ?: 'false'))),
    ['1', 'true', 'yes', 'on'],
    true
);
define('APP_DEBUG', $appDebug);

if (!is_dir(STORAGE_PATH . '/logs')) {
    @mkdir(STORAGE_PATH . '/logs', 0775, true);
}
ini_set('display_errors', $appDebug ? '1' : '0');
ini_set('display_startup_errors', $appDebug ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', STORAGE_PATH . '/logs/php-error.log');
error_reporting(E_ALL);

/**
 * Render the 500 page: views/pages/errors/500.php when it exists (inside the
 * normal layout), otherwise a self-contained black inline page.
 * Details are only shown when APP_DEBUG=true.
 */
function render_500_page(?Throwable $error = null): void
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "500 Internal Server Error\n");
        if (APP_DEBUG && $error !== null) {
            fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n"
                . $error->getFile() . ':' . $error->getLine() . "\n");
        }
        return;
    }

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
    }

    $message = (APP_DEBUG && $error !== null)
        ? get_class($error) . ': ' . $error->getMessage()
            . ' in ' . $error->getFile() . ':' . $error->getLine()
        : '';

    $viewFile = BASE_PATH . '/views/pages/errors/500.php';
    if ($viewFile !== '' && is_file($viewFile) && function_exists('view')) {
        try {
            view('pages/errors/500', [
                'title'   => '500 — Something went wrong',
                'message' => $message,
                'error'   => $error,
            ]);
            return;
        } catch (Throwable) {
            // The error view itself failed; fall through to the inline page.
        }
    }

    $detail = $message !== ''
        ? '<pre style="text-align:left;white-space:pre-wrap;opacity:.75">'
            . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>'
        : '';

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>500 — Something went wrong</title></head>'
        . '<body style="background:#050505;color:#f5f5f5;font-family:system-ui,sans-serif;'
        . 'display:grid;place-items:center;min-height:100vh;margin:0;padding:24px;text-align:center">'
        . '<main><h1 style="font-size:64px;margin:0">500</h1>'
        . '<p>Something went wrong on our side. Please try again in a moment.</p>'
        . $detail
        . '<p><a href="/" style="color:#fff">Back to home</a></p></main></body></html>';
}

set_exception_handler(static function (Throwable $error): void {
    error_log('[500] ' . get_class($error) . ': ' . $error->getMessage()
        . ' in ' . $error->getFile() . ':' . $error->getLine());
    // Discard any half-rendered output so the 500 page is clean.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    render_500_page($error);
    exit(1);
});

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false; // @-suppressed
    }
    error_log("[php] {$message} in {$file}:{$line}");
    // Deprecations/notices/warnings are logged, not fatal; real failures
    // surface as exceptions or fatals and get the 500 page.
    return true;
});

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error === null) {
        return;
    }
    $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (in_array($error['type'], $fatal, true)) {
        error_log('[fatal] ' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line']);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        render_500_page(new ErrorException(
            (string) $error['message'], 0, (int) $error['type'],
            (string) $error['file'], (int) $error['line']
        ));
    }
});

/* ------------------------------------------------------------------ session */

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $sessionName = trim((string) ($_ENV['SESSION_NAME'] ?? 'its2pawan_session'));
    if ($sessionName !== '' && preg_match('/^[A-Za-z0-9_-]+$/', $sessionName)) {
        session_name($sessionName);
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || str_starts_with(strtolower((string) ($_ENV['APP_URL'] ?? '')), 'https://');
    $forceSecure = in_array(
        strtolower(trim((string) ($_ENV['SESSION_SECURE'] ?? 'false'))),
        ['1', 'true', 'yes', 'on'],
        true
    );

    session_set_cookie_params([
        'lifetime' => max(0, (int) ($_ENV['SESSION_LIFETIME'] ?? 0)),
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps || $forceSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

/* ------------------------------------------------------------ load the code */

require_once BASE_PATH . '/src/helpers.php';
require_once BASE_PATH . '/src/db.php';
if (is_file(BASE_PATH . '/src/markdown.php')) {
    require_once BASE_PATH . '/src/markdown.php';
}
// site_settings.php first: site_setting()/site_name()/test_mode_enabled()/
// maintenance_enabled()/registration_enabled() must exist before seo/byok
// and every controller runs (all callers still guard with function_exists).
foreach (['site_settings.php','payments.php','providers_catalog.php','byok.php','seo.php','security.php','traffic.php','ai_docs.php'] as $extraFile) {
    if (is_file(BASE_PATH . '/src/' . $extraFile)) {
        require_once BASE_PATH . '/src/' . $extraFile;
    }
}

// Feature controllers: src/controllers_public.php, controllers_auth.php,
// controllers_builder.php, controllers_admin.php, controllers_payments.php,
// ... (function libraries, loaded in filename order).
$controllerFiles = glob(BASE_PATH . '/src/controllers_*.php') ?: [];
sort($controllerFiles, SORT_STRING);
foreach ($controllerFiles as $controllerFile) {
    require_once $controllerFile;
}

/* ------------------------------------------------------------------ migrate */

// Storage must exist before the first DB write (db() also creates its dir).
if (!is_dir(STORAGE_PATH)) {
    @mkdir(STORAGE_PATH, 0775, true);
}
migrate_db();

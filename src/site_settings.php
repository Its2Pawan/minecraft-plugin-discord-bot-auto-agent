<?php
/**
 * Its2Pawan AI Builder — site settings, .env manager and health tests.
 *
 * Site settings live in the DB `settings` table (key/value, the same table
 * src/payments.php uses for currency + gateway toggles) merged over
 * site_settings_defaults(). Secrets never live there: they stay in .env
 * and are only ever exposed masked through env_manager_parse().
 *
 * API:
 *   site_settings_defaults()        default key => value map (all strings)
 *   site_settings_all()             defaults merged with DB values (cached)
 *   site_setting(key, default)      one value; unknown keys fall back to a
 *                                   raw settings-table lookup, then $default
 *   site_settings_save(array)       validate + persist known keys only
 *                                   => [ok, error, settings]
 *   site_settings_clear_cache()     drop the per-request cache
 *   site_name() / test_mode_enabled() / maintenance_enabled()
 *   registration_enabled()
 *
 *   env_manager_path()              BASE_PATH/.env
 *   env_manager_parse()             rows [key, value, is_secret, masked,
 *                                   configured, editable, in_file];
 *                                   secret values are NEVER in a row
 *   env_manager_save(array)         => [ok, error, backup, changed]
 *
 *   site_test_db() / site_test_storage() / site_test_smtp() /
 *   site_test_ai()                  => [name, ok, detail]
 *   site_test_gateways()            list of [name, ok, detail, gateway,
 *                                   configured, missing]
 *   site_test_all()                 all of the above as one flat list
 *
 * Note: bootstrap.php does not auto-load this file yet — controllers (or
 * bootstrap) must require_once it before calling these helpers.
 */

declare(strict_types=1);

/* ------------------------------------------------------------ small helpers */

/** env() when helpers.php is loaded, getenv() otherwise. */
function site_env(string $key, ?string $default = null): ?string
{
    if (function_exists('env')) {
        $value = env($key, $default);
        return $value === null ? null : (string) $value;
    }
    $value = getenv($key);
    return $value === false ? $default : $value;
}

function site_base_path(): string
{
    return defined('BASE_PATH') ? (string) BASE_PATH : dirname(__DIR__);
}

function site_storage_path(): string
{
    return defined('STORAGE_PATH') ? (string) STORAGE_PATH : site_base_path() . '/storage';
}

/** Mask a secret for display: "••••a1b2", or "not set" when empty. */
function site_mask_secret(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return 'not set';
    }
    return '••••' . substr($value, -4);
}

function site_cap_length(string $value, int $max): string
{
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        return mb_strlen($value, 'UTF-8') > $max ? mb_substr($value, 0, $max, 'UTF-8') : $value;
    }
    return strlen($value) > $max ? substr($value, 0, $max) : $value;
}

/* ------------------------------------------------------------ site settings */

/** @return array<string,string> */
function site_settings_defaults(): array
{
    return [
        'site_name'             => 'Minecraft Plugin + Discord Bot Dev Auto Agent',
        'tagline'               => 'Describe it. Build it. Ship it.',
        'logo_text'             => 'Its2Pawan Auto Agent',
        'support_email'         => 'support@rozhost.in',
        'default_currency'      => 'INR',
        'free_builds_per_day'   => '1',
        'maintenance_mode'      => '0',
        'registration_enabled'  => '1',
        'announcement_bar'      => '',
        'test_mode'             => '0',
    ];
}

/** @return string[] currencies the admin may pick as default_currency */
function site_settings_currencies(): array
{
    return ['INR', 'USD', 'EUR', 'GBP', 'JPY'];
}

/** Create the settings table when payments.php has not already. */
function site_settings_ensure_table(): bool
{
    if (function_exists('payments_ensure_schema')) {
        return payments_ensure_schema();
    }
    if (!function_exists('db')) {
        return false;
    }
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS settings (
                key   TEXT PRIMARY KEY,
                value TEXT NOT NULL DEFAULT ''
            )"
        );
        return true;
    } catch (Throwable $ex) {
        error_log('[site_settings] settings table guard failed: ' . $ex->getMessage());
        return false;
    }
}

/**
 * All known site settings: DB values merged over the defaults.
 * Cached per request; pass true (or site_settings_clear_cache()) to re-read.
 * A missing/unreachable DB yields the defaults, never an exception.
 *
 * @return array<string,string>
 */
function site_settings_all(bool $refresh = false): array
{
    if (!$refresh && isset($GLOBALS['__site_settings_cache'])
        && is_array($GLOBALS['__site_settings_cache'])) {
        return $GLOBALS['__site_settings_cache'];
    }

    $settings = site_settings_defaults();

    if (function_exists('db')) {
        try {
            $stmt = db()->query('SELECT key, value FROM settings');
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = (string) ($row['key'] ?? '');
                if (array_key_exists($key, $settings)) {
                    $settings[$key] = (string) ($row['value'] ?? '');
                }
            }
        } catch (Throwable) {
            // Table not created yet / DB down: defaults are the answer.
        }
    }

    $GLOBALS['__site_settings_cache'] = $settings;
    return $settings;
}

function site_settings_clear_cache(): void
{
    unset($GLOBALS['__site_settings_cache']);
}

/**
 * One setting. Known keys come from site_settings_all(); unknown keys are
 * looked up raw in the settings table (e.g. 'currency', gateway toggles)
 * before falling back to $default.
 */
function site_setting(string $key, ?string $default = null): ?string
{
    $all = site_settings_all();
    if (array_key_exists($key, $all)) {
        return $all[$key];
    }
    if (function_exists('setting_get')) {
        return setting_get($key, $default);
    }
    if (function_exists('db')) {
        try {
            $stmt = db()->prepare('SELECT value FROM settings WHERE key = ? LIMIT 1');
            $stmt->execute([$key]);
            $value = $stmt->fetchColumn();
            return $value === false ? $default : (string) $value;
        } catch (Throwable) {
            return $default;
        }
    }
    return $default;
}

function site_name(): string
{
    $name = trim((string) site_setting('site_name', ''));
    return $name !== '' ? $name : site_settings_defaults()['site_name'];
}

function test_mode_enabled(): bool
{
    return site_setting('test_mode', '0') === '1';
}

function maintenance_enabled(): bool
{
    return site_setting('maintenance_mode', '0') === '1';
}

function registration_enabled(): bool
{
    return site_setting('registration_enabled', '1') === '1';
}

/** Normalize a boolean-ish input to '1'/'0', or null when unrecognizable. */
function site_settings_normalize_bool(mixed $value): ?string
{
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_int($value)) {
        return $value === 1 ? '1' : ($value === 0 ? '0' : null);
    }
    if (is_string($value)) {
        $value = strtolower(trim($value));
        if (in_array($value, ['1', 'true', 'yes', 'on'], true)) {
            return '1';
        }
        if (in_array($value, ['0', 'false', 'no', 'off', ''], true)) {
            return '0';
        }
    }
    return null;
}

/**
 * Validate and persist site settings. Only known keys are written;
 * unknown keys are ignored, absent keys are left untouched (checkbox
 * handling is the controller's job). Text fields are trimmed, stripped of
 * tags/control characters and capped in length.
 *
 * Saving default_currency also syncs the payments 'currency' setting so
 * currency_config() picks the admin's choice up (JPY is accepted here but
 * payments.php has no JPY rate yet, so it falls back there until added).
 *
 * @return array{ok:bool,error:?string,settings:array<string,string>}
 */
function site_settings_save(array $input): array
{
    $defaults = site_settings_defaults();
    $clean = [];
    $fail = static fn (string $error): array => [
        'ok' => false, 'error' => $error, 'settings' => site_settings_all(),
    ];

    $textCaps = [
        'site_name'        => 120,
        'tagline'          => 200,
        'logo_text'        => 80,
        'announcement_bar' => 500,
    ];
    foreach ($textCaps as $key => $cap) {
        if (!array_key_exists($key, $input)) {
            continue;
        }
        if (!is_scalar($input[$key])) {
            return $fail(ucfirst(str_replace('_', ' ', $key)) . ' must be text.');
        }
        $value = trim(strip_tags((string) $input[$key]));
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
        $clean[$key] = site_cap_length($value, $cap);
    }
    if (array_key_exists('site_name', $clean) && $clean['site_name'] === '') {
        return $fail('Site name cannot be empty.');
    }
    if (array_key_exists('logo_text', $clean) && $clean['logo_text'] === '') {
        return $fail('Logo text cannot be empty.');
    }

    if (array_key_exists('support_email', $input)) {
        $email = is_scalar($input['support_email']) ? trim((string) $input['support_email']) : '';
        if ($email === '' || strlen($email) > 254
            || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $fail('Support email must be a valid email address.');
        }
        $clean['support_email'] = $email;
    }

    if (array_key_exists('default_currency', $input)) {
        $currency = is_scalar($input['default_currency'])
            ? strtoupper(trim((string) $input['default_currency'])) : '';
        if (!in_array($currency, site_settings_currencies(), true)) {
            return $fail('Default currency must be one of '
                . implode(', ', site_settings_currencies()) . '.');
        }
        $clean['default_currency'] = $currency;
    }

    if (array_key_exists('free_builds_per_day', $input)) {
        $raw = $input['free_builds_per_day'];
        if (is_string($raw)) {
            $raw = trim($raw);
        }
        if (!is_int($raw) && !(is_string($raw) && preg_match('/^-?\d+$/', $raw))) {
            return $fail('Free builds per day must be a whole number between 0 and 100.');
        }
        $freeBuilds = (int) $raw;
        if ($freeBuilds < 0 || $freeBuilds > 100) {
            return $fail('Free builds per day must be between 0 and 100.');
        }
        $clean['free_builds_per_day'] = (string) $freeBuilds;
    }

    foreach (['maintenance_mode', 'registration_enabled', 'test_mode'] as $key) {
        if (!array_key_exists($key, $input)) {
            continue;
        }
        $bool = site_settings_normalize_bool($input[$key]);
        if ($bool === null) {
            return $fail(ucfirst(str_replace('_', ' ', $key)) . ' must be on or off.');
        }
        $clean[$key] = $bool;
    }

    if ($clean === []) {
        return ['ok' => true, 'error' => null, 'settings' => site_settings_all()];
    }

    if (!site_settings_ensure_table() || !function_exists('db')) {
        return $fail('Settings storage is unavailable right now. Please try again.');
    }

    try {
        $pdo = db();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO settings (key, value) VALUES (?, ?)
                 ON CONFLICT(key) DO UPDATE SET value = excluded.value'
            );
            foreach ($clean as $key => $value) {
                $stmt->execute([$key, $value]);
            }
            if (isset($clean['default_currency'])) {
                // Keep payments.php currency_config() in sync.
                $stmt->execute(['currency', $clean['default_currency']]);
            }
            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
    } catch (Throwable $ex) {
        error_log('[site_settings] save failed: ' . $ex->getMessage());
        return $fail('Could not save settings. Please try again.');
    }

    site_settings_clear_cache();
    return ['ok' => true, 'error' => null, 'settings' => site_settings_all()];
}

/* -------------------------------------------------------------- env manager */

function env_manager_path(): string
{
    return site_base_path() . '/.env';
}

/** True when a key name looks secret (APP_KEY included via "KEY"). */
function env_manager_is_secret(string $key): bool
{
    return (bool) preg_match('/(KEY|SECRET|PASSWORD|TOKEN|PASS|PRIVATE)/i', $key);
}

/**
 * Keys the admin may set even when they are not in .env yet: everything in
 * .env.example, plus a hardcoded copy of that list (and a few keys the code
 * reads that the example does not list) so this works without the file.
 *
 * @return string[]
 */
function env_manager_known_keys(): array
{
    $known = [
        'APP_NAME', 'APP_ENV', 'APP_DEBUG', 'APP_URL', 'APP_KEY',
        'GENERATION_COST', 'FREE_DAILY_BUILDS',
        'AI_API_KEY', 'AI_BASE_URL', 'AI_MODEL',
        'ATTACK_BLOCK_THRESHOLD', 'ATTACK_BLOCK_HOURS', 'TRUST_PROXY',
        'ADMIN_EMAIL', 'SIGNUP_CREDITS',
        'DB_DRIVER', 'DB_PATH', 'SANDBOX_QUOTA_MB',
        'SESSION_NAME', 'SESSION_LIFETIME', 'SESSION_SECURE',
        'CURRENCY',
        'RAZORPAY_KEY_ID', 'RAZORPAY_KEY_SECRET', 'RAZORPAY_WEBHOOK_SECRET',
        'STRIPE_PUBLISHABLE_KEY', 'STRIPE_SECRET_KEY', 'STRIPE_WEBHOOK_SECRET',
        'ADYEN_API_KEY', 'ADYEN_MERCHANT_ACCOUNT', 'ADYEN_CLIENT_KEY',
        'ADYEN_HMAC_KEY', 'ADYEN_ENVIRONMENT',
        'FAMGATEWAY_API_KEY', 'FAMGATEWAY_WEBHOOK_SECRET',
        'MAIL_FROM', 'SMTP_HOST', 'SMTP_PORT', 'SMTP_USERNAME',
        'SMTP_PASSWORD', 'SMTP_ENCRYPTION',
        // Read by the code but not listed in .env.example:
        'APP_CURRENCY', 'ADYEN_MERCHANT', 'ADYEN_LIVE_URL_PREFIX',
        'RAZORPAY_ENABLED', 'STRIPE_ENABLED', 'ADYEN_ENABLED',
        'FAMGATEWAY_ENABLED',
        'CURRENCY_RATE_USD', 'CURRENCY_RATE_EUR', 'CURRENCY_RATE_GBP',
        'CURRENCY_SYMBOL_USD', 'CURRENCY_SYMBOL_EUR', 'CURRENCY_SYMBOL_GBP',
    ];

    $example = site_base_path() . '/.env.example';
    if (is_file($example)) {
        foreach (env_manager_read_file($example)['values'] as $key => $_) {
            if (!in_array($key, $known, true)) {
                $known[] = $key;
            }
        }
    }
    return $known;
}

/**
 * Parse one .env-style file the same way bootstrap.php does (comments,
 * `export ` prefix, single/double quotes, inline comments). First
 * occurrence of a key wins, matching the runtime loader.
 *
 * @return array{values:array<string,string>,order:string[],lines:string[]}
 */
function env_manager_read_file(string $path): array
{
    $values = [];
    $order = [];
    $lines = [];
    if (!is_file($path)) {
        return ['values' => $values, 'order' => $order, 'lines' => $lines];
    }
    $raw = file_get_contents($path);
    if ($raw === false) {
        return ['values' => $values, 'order' => $order, 'lines' => $lines];
    }
    $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];

    foreach ($lines as $line) {
        $parsed = env_manager_parse_line($line);
        if ($parsed === null) {
            continue;
        }
        [$key, $value] = $parsed;
        if (!array_key_exists($key, $values)) {
            $values[$key] = $value;
            $order[] = $key;
        }
    }
    return ['values' => $values, 'order' => $order, 'lines' => $lines];
}

/** @return array{0:string,1:string}|null [key, value] or null for non-assignments */
function env_manager_parse_line(string $line): ?array
{
    $trimmed = trim($line);
    if ($trimmed === '' || str_starts_with($trimmed, '#')) {
        return null;
    }
    if (str_starts_with($trimmed, 'export ')) {
        $trimmed = trim(substr($trimmed, 7));
    }
    $pos = strpos($trimmed, '=');
    if ($pos === false) {
        return null;
    }
    $key = trim(substr($trimmed, 0, $pos));
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
        return null;
    }
    $value = trim(substr($trimmed, $pos + 1));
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
        $commentPos = strpos($value, ' #');
        if ($commentPos !== false) {
            $value = trim(substr($value, 0, $commentPos));
        }
    }
    return [$key, $value];
}

/**
 * Rows for the admin env page: keys present in .env first (file order),
 * then known keys not set yet so they can be added. Secret rows carry an
 * empty `value` and a masked preview — the plain secret never leaves here.
 *
 * @return array<int,array{key:string,value:string,is_secret:bool,
 *     masked:string,configured:bool,editable:bool,in_file:bool}>
 */
function env_manager_parse(): array
{
    $file = env_manager_read_file(env_manager_path());
    $rows = [];
    $seen = [];

    $makeRow = static function (string $key, string $value, bool $inFile): array {
        $isSecret = env_manager_is_secret($key);
        $configured = trim($value) !== '';
        return [
            'key'        => $key,
            'value'      => $isSecret ? '' : $value,
            'is_secret'  => $isSecret,
            'masked'     => $isSecret
                ? site_mask_secret($value)
                : ($configured ? $value : 'not set'),
            'configured' => $configured,
            'editable'   => $key !== 'APP_KEY',
            'in_file'    => $inFile,
        ];
    };

    foreach ($file['order'] as $key) {
        $rows[] = $makeRow($key, (string) $file['values'][$key], true);
        $seen[$key] = true;
    }
    foreach (env_manager_known_keys() as $key) {
        if (!isset($seen[$key])) {
            $rows[] = $makeRow($key, '', false);
        }
    }
    return $rows;
}

/** Encode a value for one .env line (bare when safe, double-quoted else). */
function env_manager_encode_value(string $value): string
{
    if ($value === '') {
        return '';
    }
    if (preg_match('/^[A-Za-z0-9_.\/:@%+=,-]+$/', $value)) {
        return $value;
    }
    return '"' . str_replace(
        ['\\', '"', '$', "\n", "\r", "\t"],
        ['\\\\', '\\"', '\\$', '\\n', '\\r', '\\t'],
        $value
    ) . '"';
}

/**
 * Apply env updates to BASE_PATH/.env.
 *
 * Rules:
 *  - keys must already exist in .env or be in env_manager_known_keys();
 *  - APP_KEY can never be changed here (it encrypts BYOK keys) — a
 *    non-empty value different from the current one rejects the save;
 *  - secret fields submitted empty keep the existing value (replace-only);
 *  - non-secret fields are set exactly as given, empty clears them;
 *  - comments and key order are preserved, new keys are appended;
 *  - a timestamped backup (.env.bak.YmdHis, mode 0600) is taken before
 *    writing, and the write itself is atomic (temp file + rename, 0600);
 *  - a missing .env is created from the updates (backup = null).
 *
 * @param array<string,mixed> $updates
 * @return array{ok:bool,error:?string,backup:?string,changed:string[]}
 */
function env_manager_save(array $updates): array
{
    $fail = static fn (string $error): array => [
        'ok' => false, 'error' => $error, 'backup' => null, 'changed' => [],
    ];

    $path = env_manager_path();
    $exists = is_file($path);
    $file = env_manager_read_file($path);
    $existing = $file['values'];
    $allowlist = array_fill_keys(
        array_merge(array_keys($existing), env_manager_known_keys()),
        true
    );

    // Validate everything before touching the file.
    $effective = [];
    foreach ($updates as $key => $value) {
        if (!is_string($key) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
            return $fail('Invalid environment key name: ' . (is_string($key) ? $key : gettype($key)));
        }
        if (!isset($allowlist[$key])) {
            return $fail("Unknown environment key: {$key}. Only keys already in .env "
                . 'or listed in .env.example can be changed here.');
        }
        if (!is_scalar($value) && $value !== null) {
            return $fail("Value for {$key} must be text.");
        }
        $value = trim((string) ($value ?? ''));
        if (str_contains($value, "\0") || str_contains($value, "\n") || str_contains($value, "\r")) {
            return $fail("Value for {$key} cannot contain line breaks.");
        }
        if (strlen($value) > 4096) {
            return $fail("Value for {$key} is too long.");
        }

        if ($key === 'APP_KEY') {
            if ($value !== '' && $value !== (string) ($existing['APP_KEY'] ?? '')) {
                return $fail('APP_KEY cannot be changed from the admin panel: it encrypts '
                    . 'stored BYOK API keys, and changing it would make them unreadable. '
                    . 'Rotate it manually on the server only if you accept losing those keys.');
            }
            continue; // empty (keep) or unchanged: nothing to do
        }

        if (env_manager_is_secret($key) && $value === '') {
            continue; // replace-only: empty secret keeps the existing value
        }
        if (array_key_exists($key, $existing) && $existing[$key] === $value) {
            continue; // no-op
        }
        $effective[$key] = $value;
    }

    if ($effective === []) {
        return ['ok' => true, 'error' => null, 'backup' => null, 'changed' => []];
    }

    // Rebuild the file, preserving comments and order. Every occurrence of
    // an updated key is rewritten (duplicates would otherwise shadow it);
    // inline comments on rewritten lines are dropped because a quoted
    // value followed by " # comment" would not parse back correctly.
    $lines = $file['lines'];
    // Drop the empty tail element preg_split leaves for a trailing newline.
    while ($lines !== [] && end($lines) === '') {
        array_pop($lines);
    }
    $written = [];
    foreach ($lines as $i => $line) {
        $parsed = env_manager_parse_line($line);
        if ($parsed === null || !array_key_exists($parsed[0], $effective)) {
            continue;
        }
        $export = preg_match('/^\s*export\s+/', $line) ? 'export ' : '';
        $lines[$i] = $export . $parsed[0] . '=' . env_manager_encode_value($effective[$parsed[0]]);
        $written[$parsed[0]] = true;
    }
    $appended = [];
    foreach ($effective as $key => $value) {
        if (!isset($written[$key])) {
            $appended[] = $key . '=' . env_manager_encode_value($value);
        }
    }
    if ($appended !== []) {
        if ($lines !== []) {
            $lines[] = '';
        }
        $lines = array_merge($lines, $appended);
    }
    $content = implode("\n", $lines) . "\n";

    // Backup first, then atomic write.
    $backup = null;
    if ($exists) {
        $backupPath = $path . '.bak.' . date('YmdHis');
        $suffix = 1;
        while (file_exists($backupPath)) {
            $backupPath = $path . '.bak.' . date('YmdHis') . '.' . $suffix++;
        }
        if (!@copy($path, $backupPath)) {
            return $fail('Could not create a backup of .env, so nothing was changed.');
        }
        @chmod($backupPath, 0600);
        $backup = basename($backupPath);
    }

    $dir = dirname($path);
    $temp = @tempnam($dir, '.env.tmp.');
    if ($temp === false) {
        return $fail('Could not create a temporary file next to .env. Check directory permissions.');
    }
    $writtenBytes = @file_put_contents($temp, $content, LOCK_EX);
    if ($writtenBytes === false || $writtenBytes !== strlen($content)) {
        @unlink($temp);
        return $fail('Could not write the new .env contents. Nothing was changed.');
    }
    @chmod($temp, 0600);
    if (!@rename($temp, $path)) {
        @unlink($temp);
        return $fail('Could not replace .env with the new contents. Nothing was changed.');
    }
    @chmod($path, 0600);

    // Reflect the change in this request too; the next request re-reads
    // .env at bootstrap (a real server environment variable, when set,
    // still wins over the file there).
    foreach ($effective as $key => $value) {
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key . '=' . $value);
    }

    return [
        'ok'      => true,
        'error'   => null,
        'backup'  => $backup,
        'changed' => array_keys($effective),
    ];
}

/* ------------------------------------------------------------------- tests */

/** @return array{name:string,ok:bool,detail:string} */
function site_test_result(string $name, bool $ok, string $detail): array
{
    return ['name' => $name, 'ok' => $ok, 'detail' => $detail];
}

/** @return array{name:string,ok:bool,detail:string} */
function site_test_db(): array
{
    if (!function_exists('db')) {
        return site_test_result('Database', false, 'db() helper is not loaded.');
    }
    try {
        $pdo = db();
        $pdo->query('SELECT 1')->fetchColumn();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $hasSettings = false;
        try {
            $stmt = $pdo->query(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'settings'"
            );
            $hasSettings = (int) $stmt->fetchColumn() > 0;
        } catch (Throwable) {
            // Non-SQLite driver: connection alone is the check.
            $hasSettings = true;
        }
        return site_test_result('Database', true,
            'Connected (' . $driver . '). Settings table '
            . ($hasSettings ? 'is present.' : 'will be created on first save.'));
    } catch (Throwable $ex) {
        return site_test_result('Database', false, 'Connection failed: ' . $ex->getMessage());
    }
}

/** Write/read/delete a temp file inside storage/. @return array{name:string,ok:bool,detail:string} */
function site_test_storage(): array
{
    $dir = site_storage_path();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return site_test_result('Storage', false, 'Storage directory does not exist and cannot be created: ' . $dir);
    }
    if (!is_writable($dir)) {
        return site_test_result('Storage', false, 'Storage directory is not writable: ' . $dir);
    }
    $probe = $dir . '/.site-test-' . bin2hex(random_bytes(6)) . '.tmp';
    $payload = 'site-test-' . bin2hex(random_bytes(8));
    try {
        if (@file_put_contents($probe, $payload) === false) {
            return site_test_result('Storage', false, 'Could not write a test file in ' . $dir);
        }
        $read = @file_get_contents($probe);
        if ($read !== $payload) {
            return site_test_result('Storage', false, 'Test file read-back did not match what was written.');
        }
        return site_test_result('Storage', true, 'Writable: write/read/delete probe passed in ' . $dir);
    } finally {
        if (is_file($probe)) {
            @unlink($probe);
        }
    }
}

/** Read one (possibly multiline) SMTP reply. @return array{0:int,1:string} */
function site_smtp_read_reply($socket): array
{
    $code = 0;
    $last = '';
    while (($line = fgets($socket, 1024)) !== false) {
        $last = trim($line);
        if (preg_match('/^(\d{3})([ -])/', $line, $m)) {
            $code = (int) $m[1];
            if ($m[2] === ' ') {
                break;
            }
        } else {
            break;
        }
    }
    return [$code, $last];
}

/**
 * SMTP config + reachability check. Connects, reads the greeting and sends
 * EHLO only — no AUTH, no mail is sent, credentials are never transmitted.
 *
 * @return array{name:string,ok:bool,detail:string}
 */
function site_test_smtp(): array
{
    $host = trim((string) site_env('SMTP_HOST', ''));
    $port = (int) (site_env('SMTP_PORT', '587') ?: '587');
    $encryption = strtolower(trim((string) site_env('SMTP_ENCRYPTION', 'tls')));
    $username = trim((string) site_env('SMTP_USERNAME', ''));
    $hasPassword = trim((string) site_env('SMTP_PASSWORD', '')) !== '';
    $mailFrom = trim((string) site_env('MAIL_FROM', ''));

    if ($host === '') {
        return site_test_result('SMTP', false,
            'SMTP_HOST is not set, so outgoing mail (password resets) is disabled. '
            . 'Set SMTP_HOST, SMTP_PORT, SMTP_USERNAME, SMTP_PASSWORD and MAIL_FROM to enable it.');
    }
    $host = (string) preg_replace('#^[a-z]+://#i', '', $host);
    $host = trim(explode('/', $host)[0]);
    if ($host === '' || preg_match('/\s/', $host)) {
        return site_test_result('SMTP', false, 'SMTP_HOST does not look like a valid hostname.');
    }
    if ($port < 1 || $port > 65535) {
        return site_test_result('SMTP', false, 'SMTP_PORT must be between 1 and 65535 (got ' . $port . ').');
    }

    $configNote = 'MAIL_FROM ' . ($mailFrom !== '' ? $mailFrom : 'not set')
        . ', username ' . ($username !== '' ? 'set' : 'not set')
        . ', password ' . ($hasPassword ? 'set' : 'not set')
        . ', encryption ' . ($encryption !== '' ? $encryption : 'none') . '.';

    $implicitSsl = in_array($encryption, ['ssl', 'smtps'], true) || $port === 465;
    $remote = ($implicitSsl ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $errno = 0;
    $errstr = '';
    $socket = @stream_socket_client($remote, $errno, $errstr, 8, STREAM_CLIENT_CONNECT);
    if ($socket === false) {
        return site_test_result('SMTP', false,
            "Could not connect to {$host}:{$port} ({$errstr}). " . $configNote);
    }
    stream_set_timeout($socket, 8);

    try {
        [$greetCode, $greetLine] = site_smtp_read_reply($socket);
        if ($greetCode !== 220) {
            return site_test_result('SMTP', false,
                "Connected to {$host}:{$port} but the greeting was not 220"
                . ($greetLine !== '' ? " ({$greetLine})" : '') . '. ' . $configNote);
        }
        $ehloHost = parse_url((string) site_env('APP_URL', ''), PHP_URL_HOST);
        fwrite($socket, 'EHLO ' . (is_string($ehloHost) && $ehloHost !== '' ? $ehloHost : 'localhost') . "\r\n");
        [$ehloCode, $ehloLine] = site_smtp_read_reply($socket);
        fwrite($socket, "QUIT\r\n");
        if ($ehloCode !== 250) {
            return site_test_result('SMTP', false,
                "Server at {$host}:{$port} greeted OK but EHLO was not accepted"
                . ($ehloLine !== '' ? " ({$ehloLine})" : '') . '. ' . $configNote);
        }
        return site_test_result('SMTP', true,
            "Reachable: {$host}:{$port} greeted 220 and accepted EHLO (no mail sent). " . $configNote);
    } finally {
        fclose($socket);
    }
}

/**
 * Platform AI config check (AI_API_KEY / AI_BASE_URL / AI_MODEL). Per-user
 * BYOK keys are separate and are not tested here. With a platform key set,
 * GET {base}/models is tried with an 8s timeout; the key is only masked.
 *
 * @return array{name:string,ok:bool,detail:string}
 */
function site_test_ai(): array
{
    $apiKey = trim((string) site_env('AI_API_KEY', ''));
    $baseUrl = rtrim(trim((string) site_env('AI_BASE_URL', 'https://api.openai.com/v1')), '/');
    if ($baseUrl === '') {
        $baseUrl = 'https://api.openai.com/v1';
    }
    $model = trim((string) site_env('AI_MODEL', 'gpt-4o-mini'));
    if ($model === '') {
        $model = 'gpt-4o-mini';
    }

    if ($apiKey === '') {
        return site_test_result('AI', false,
            'AI_API_KEY (platform key) is not set. Builds fall back to each user\'s '
            . 'BYOK key or the local template generator. Base URL: ' . $baseUrl
            . ', model: ' . $model . '.');
    }
    $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true) || parse_url($baseUrl, PHP_URL_HOST) === null) {
        return site_test_result('AI', false, 'AI_BASE_URL is not a valid http(s) URL: ' . $baseUrl);
    }

    $url = $baseUrl . '/models';
    $status = 0;
    $body = '';
    $error = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $apiKey,
                'Accept: application/json',
            ],
        ]);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $error = curl_error($ch);
        } else {
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $body = (string) $raw;
        }
        curl_close($ch);
    } else {
        $context = stream_context_create(['http' => [
            'method'        => 'GET',
            'header'        => "Authorization: Bearer {$apiKey}\r\nAccept: application/json\r\n",
            'timeout'       => 8,
            'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            $error = 'request failed';
        } else {
            $body = (string) $raw;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
                    $status = (int) $m[1];
                }
            }
        }
    }

    $masked = site_mask_secret($apiKey);
    if ($status === 0) {
        return site_test_result('AI', false,
            "Could not reach {$baseUrl}/models within 8s"
            . ($error !== '' ? " ({$error})" : '')
            . ". Key {$masked}, model {$model}.");
    }
    if ($status === 401 || $status === 403) {
        return site_test_result('AI', false,
            "Provider rejected the platform key {$masked} (HTTP {$status}) at {$baseUrl}. "
            . 'Check AI_API_KEY / AI_BASE_URL.');
    }
    if ($status < 200 || $status >= 300) {
        return site_test_result('AI', false,
            "GET {$baseUrl}/models returned HTTP {$status}. Key {$masked}, model {$model}.");
    }
    $decoded = json_decode($body, true);
    $modelCount = is_array($decoded['data'] ?? null) ? count($decoded['data']) : null;
    return site_test_result('AI', true,
        "Platform key {$masked} accepted by {$baseUrl} (HTTP {$status}"
        . ($modelCount !== null ? ", {$modelCount} models listed" : '')
        . "). Configured model: {$model}.");
}

/**
 * Per-gateway configuration check. No secret values, only which required
 * env keys are missing.
 *
 * @return array<int,array{name:string,ok:bool,detail:string,gateway:string,
 *     configured:bool,missing:string[]}>
 */
function site_test_gateways(): array
{
    $required = [
        'razorpay'   => ['RAZORPAY_KEY_ID', 'RAZORPAY_KEY_SECRET'],
        'stripe'     => ['STRIPE_SECRET_KEY'],
        'adyen'      => ['ADYEN_API_KEY', 'ADYEN_MERCHANT_ACCOUNT'],
        'famgateway' => ['FAMGATEWAY_API_KEY'],
    ];
    $labels = [
        'razorpay' => 'Razorpay', 'stripe' => 'Stripe',
        'adyen' => 'Adyen', 'famgateway' => 'FamGateway',
    ];

    $results = [];
    foreach ($required as $gateway => $keys) {
        if (function_exists('gateway_config')) {
            $config = gateway_config($gateway);
            $missing = array_values((array) ($config['missing'] ?? []));
            $configured = (bool) ($config['configured'] ?? false);
            $enabled = (bool) ($config['enabled'] ?? false);
        } else {
            $missing = [];
            foreach ($keys as $key) {
                // Adyen merchant may live under the legacy ADYEN_MERCHANT name.
                $value = trim((string) site_env($key, ''));
                if ($value === '' && $key === 'ADYEN_MERCHANT_ACCOUNT') {
                    $value = trim((string) site_env('ADYEN_MERCHANT', ''));
                }
                if ($value === '') {
                    $missing[] = $key;
                }
            }
            $configured = $missing === [];
            $enabled = $configured;
        }

        $detail = $configured
            ? 'Configured' . ($enabled ? ' and enabled.' : ' but currently disabled.')
            : 'Not configured — missing ' . implode(', ', $missing) . '.';
        $results[] = [
            'name'       => $labels[$gateway],
            'ok'         => $configured,
            'detail'     => $detail,
            'gateway'    => $gateway,
            'configured' => $configured,
            'missing'    => $missing,
        ];
    }
    return $results;
}

/** Every health test as one flat list (gateways expanded). */
function site_test_all(): array
{
    return array_merge(
        [site_test_db(), site_test_storage(), site_test_smtp(), site_test_ai()],
        site_test_gateways()
    );
}

<?php
/**
 * Its2Pawan AI Builder — security layer (WAF + IP blocking + login log).
 *
 * Tables (created lazily by ensure_security_tables(), NOT in schema.sql):
 *   attack_logs        one row per blocked/inspected attack attempt
 *   blocked_ips        auto/manual IP blocks (ip_hash UNIQUE)
 *   login_attempts_log success/failure history for /settings/security
 *
 * Privacy: raw IPs are never stored. Only ip_hash = sha256(APP_KEY|ip) and a
 * masked display form (203.0.113.***) are kept. Set a long random APP_KEY in
 * .env — without it the hash is still one-way but rainbow-tableable for IPv4.
 *
 * Parent wiring (app.php / bootstrap.php):
 *   require_once BASE_PATH . '/src/security.php';
 *   require_once BASE_PATH . '/src/traffic.php';
 *   // at the top of app_dispatch(), before routing (after static files):
 *   security_middleware();   // blocked IP -> 403, WAF hit -> log + 403
 *   log_page_view();        // public GET pages only, skips the rest itself
 *
 * Env:
 *   APP_KEY                 salt for ip_hash / visitor hashes (required)
 *   ATTACK_BLOCK_THRESHOLD  attacks per IP per hour before auto-block (5;
 *                           0 or negative disables auto-blocking)
 *   ATTACK_BLOCK_HOURS      auto-block duration in hours (24)
 *   TRUST_PROXY             1/true only behind a trusted reverse proxy, then
 *                           X-Forwarded-For is honoured for client_ip()
 *   WAF_SKIP_POST_PATHS     comma-separated path prefixes whose POST bodies
 *                           are not scanned (default "/builder,/projects/,/webhooks/")
 *
 * Why POST bodies are skipped on builder/project routes: users legitimately
 * paste code/prompts containing "<script", "union select" or "../" there, and
 * those routes require login + CSRF. The URI and query string are still
 * scanned on every route, and every other POST body is scanned in full.
 * Password / token / secret fields are never scanned or logged.
 *
 * Failure mode: if the database is unavailable, logging/block checks fail
 * open (error_log only) so the site stays up — but a WAF pattern match still
 * returns 403 even when the log write fails.
 */

declare(strict_types=1);

/* ------------------------------------------------------------------- tables */

function ensure_security_tables(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo = db();
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS attack_logs (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            ip_hash    TEXT    NOT NULL DEFAULT '',
            ip_masked  TEXT    NOT NULL DEFAULT '',
            user_id    INTEGER NULL REFERENCES users (id) ON DELETE SET NULL,
            type       TEXT    NOT NULL DEFAULT 'unknown',
            path       TEXT    NOT NULL DEFAULT '',
            detail     TEXT    NOT NULL DEFAULT '',
            created_at TEXT    NOT NULL DEFAULT (datetime('now'))
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_attack_logs_type       ON attack_logs (type)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_attack_logs_created_at ON attack_logs (created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_attack_logs_ip_hash    ON attack_logs (ip_hash)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_attack_logs_user       ON attack_logs (user_id)');

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS blocked_ips (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            ip_hash       TEXT    NOT NULL UNIQUE,
            ip_masked     TEXT    NOT NULL DEFAULT '',
            reason        TEXT    NOT NULL DEFAULT '',
            blocked_until TEXT    NULL,
            created_at    TEXT    NOT NULL DEFAULT (datetime('now'))
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_blocked_ips_until ON blocked_ips (blocked_until)');

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS login_attempts_log (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            ip_hash     TEXT    NOT NULL DEFAULT '',
            ip_masked   TEXT    NOT NULL DEFAULT '',
            user_id     INTEGER NULL REFERENCES users (id) ON DELETE SET NULL,
            email_hash  TEXT    NOT NULL DEFAULT '',
            success     INTEGER NOT NULL DEFAULT 0,
            created_at  TEXT    NOT NULL DEFAULT (datetime('now'))
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_login_attempts_created ON login_attempts_log (created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_login_attempts_ip_hash ON login_attempts_log (ip_hash)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_login_attempts_user    ON login_attempts_log (user_id)');
}

/* ----------------------------------------------------------------- client IP */

/**
 * Best-effort client IP. REMOTE_ADDR by default; X-Forwarded-For is only
 * trusted when TRUST_PROXY is enabled (otherwise anyone could spoof it to
 * dodge a block or frame another IP).
 */
function client_ip(): string
{
    $trustProxy = in_array(
        strtolower(trim((string) env('TRUST_PROXY', 'false'))),
        ['1', 'true', 'yes', 'on'],
        true
    );

    if ($trustProxy && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $first = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
            return $first;
        }
    }

    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';
}

/** Salted one-way hash of an IP (defaults to the current client). */
function ip_hash(?string $ip = null): string
{
    $salt = (string) env('APP_KEY', '');
    return hash('sha256', $salt . '|' . ($ip ?? client_ip()));
}

/** Display-safe IP: 203.0.113.*** / 2001:db8::*** (never the full address). */
function ip_masked(?string $ip = null): string
{
    $ip = trim((string) ($ip ?? client_ip()));
    if (str_contains($ip, ':')) {
        $parts = array_values(array_filter(explode(':', $ip), static fn ($p) => $p !== ''));
        return ($parts[0] ?? '::') . ':' . ($parts[1] ?? '') . '::***';
    }
    $parts = explode('.', $ip);
    if (count($parts) === 4) {
        return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.***';
    }
    return '***';
}

/* ------------------------------------------------------------------ blocking */

/** Active block row for an IP (defaults to current client), or null. */
function blocked_ip_record(?string $ip = null): ?array
{
    try {
        ensure_security_tables();
        $stmt = db()->prepare('SELECT * FROM blocked_ips WHERE ip_hash = ? LIMIT 1');
        $stmt->execute([ip_hash($ip)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $until = $row['blocked_until'] ?? null;
        if ($until !== null && $until !== '' && strtotime((string) $until . ' UTC') <= time()) {
            // Expired: clean up lazily and let the request through.
            db()->prepare('DELETE FROM blocked_ips WHERE id = ?')->execute([(int) $row['id']]);
            return null;
        }
        return $row;
    } catch (Throwable $ex) {
        error_log('[security] blocked_ip_record failed: ' . $ex->getMessage());
        return null; // fail open: a DB outage must not lock everyone out
    }
}

function is_ip_blocked(?string $ip = null): bool
{
    return blocked_ip_record($ip) !== null;
}

/** Block an IP hash for $hours (null/<=0 = permanent). Returns success. */
function block_ip_hash(string $hash, string $masked, string $reason, ?int $hours = 24): bool
{
    try {
        ensure_security_tables();
        $until = ($hours !== null && $hours > 0)
            ? gmdate('Y-m-d H:i:s', time() + $hours * 3600)
            : null;
        $stmt = db()->prepare(
            'INSERT INTO blocked_ips (ip_hash, ip_masked, reason, blocked_until)
             VALUES (?, ?, ?, ?)
             ON CONFLICT(ip_hash) DO UPDATE SET
                 ip_masked = excluded.ip_masked,
                 reason = excluded.reason,
                 blocked_until = excluded.blocked_until'
        );
        $stmt->execute([$hash, $masked, mb_substr($reason, 0, 300), $until]);
        return true;
    } catch (Throwable $ex) {
        error_log('[security] block_ip_hash failed: ' . $ex->getMessage());
        return false;
    }
}

/** Admin unblock by blocked_ips.id. */
function unblock_ip(int $id): bool
{
    try {
        ensure_security_tables();
        $stmt = db()->prepare('DELETE FROM blocked_ips WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    } catch (Throwable $ex) {
        error_log('[security] unblock_ip failed: ' . $ex->getMessage());
        return false;
    }
}

/* -------------------------------------------------------------------- logging */

/**
 * Record an attack attempt and auto-block the IP when it crosses
 * ATTACK_BLOCK_THRESHOLD attacks within the last hour (default 5 -> 24h).
 * Returns the number of attacks from this IP in the last hour (0 on failure).
 */
function log_attack(string $type, string $detail = '', ?string $path = null): int
{
    $ip = client_ip();
    $hash = ip_hash($ip);
    $path ??= (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');

    try {
        ensure_security_tables();
        $user = function_exists('current_user') ? current_user() : null;

        db()->prepare(
            'INSERT INTO attack_logs (ip_hash, ip_masked, user_id, type, path, detail)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $hash,
            ip_masked($ip),
            $user !== null ? (int) $user['id'] : null,
            mb_substr($type !== '' ? $type : 'unknown', 0, 60),
            mb_substr($path, 0, 500),
            mb_substr($detail, 0, 500),
        ]);

        $stmt = db()->prepare(
            "SELECT COUNT(*) FROM attack_logs
             WHERE ip_hash = ? AND created_at >= datetime('now', '-1 hour')"
        );
        $stmt->execute([$hash]);
        $countLastHour = (int) $stmt->fetchColumn();

        $threshold = (int) env('ATTACK_BLOCK_THRESHOLD', 5);
        if ($threshold > 0 && $countLastHour >= $threshold && !is_ip_blocked($ip)) {
            $hours = max(1, (int) env('ATTACK_BLOCK_HOURS', 24));
            block_ip_hash(
                $hash,
                ip_masked($ip),
                "Auto-block: {$countLastHour} attacks in 1 hour (threshold {$threshold})",
                $hours
            );
        }

        return $countLastHour;
    } catch (Throwable $ex) {
        error_log('[security] log_attack failed: ' . $ex->getMessage());
        return 0;
    }
}

/**
 * Record a login attempt for the admin + user security pages.
 * The identifier (email/username) is stored only as a salted hash so failed
 * attempts against an account can be matched to its owner without keeping
 * a plaintext list of probed emails. Call from the auth controller on both
 * success and failure; never throws.
 */
function log_login_attempt(bool $success, ?int $userId = null, string $identifier = ''): void
{
    try {
        ensure_security_tables();
        $ip = client_ip();
        $emailHash = $identifier !== ''
            ? hash('sha256', (string) env('APP_KEY', '') . '|login|' . strtolower(trim($identifier)))
            : '';
        db()->prepare(
            'INSERT INTO login_attempts_log (ip_hash, ip_masked, user_id, email_hash, success)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([ip_hash($ip), ip_masked($ip), $userId, $emailHash, $success ? 1 : 0]);
    } catch (Throwable $ex) {
        error_log('[security] log_login_attempt failed: ' . $ex->getMessage());
    }
}

/** Hash used to match login attempts to an account email (see above). */
function login_identifier_hash(string $identifier): string
{
    return hash('sha256', (string) env('APP_KEY', '') . '|login|' . strtolower(trim($identifier)));
}

/* ------------------------------------------------------------------------ WAF */

/**
 * Attack patterns: type => [label => regex]. Kept deliberately specific to
 * limit false positives on normal text (a lone quote or "select" is fine).
 */
function waf_patterns(): array
{
    return [
        'path_traversal' => [
            'dot-dot-slash' => '#\.\.[\\\\/]#',
            'etc-passwd'    => '#/etc/(passwd|shadow|hosts)\b#i',
            'proc-self'     => '#/proc/self/#i',
            'null-byte'     => "/\x00/",
        ],
        'sql_injection' => [
            'union-select'       => '#\bunion\s+(all\s+)?select\b#i',
            'or-1-equals-1'      => "#['\"]?\s*\bor\s+1\s*=\s*1\b#i",
            'and-1-equals-1'     => "#['\"]\s*and\s+1\s*=\s*1\b#i",
            'drop-table'         => '#\bdrop\s+table\b#i',
            'information-schema' => '#\binformation_schema\b#i',
            'sql-sleep'          => '#\b(sleep|benchmark|pg_sleep)\s*\(#i',
            'xp-cmdshell'        => '#\bxp_cmdshell\b#i',
            'comment-terminator' => "#['\"]\s*(--|#|/\\*)#",
        ],
        'xss' => [
            'script-tag'   => '#<\s*script\b#i',
            'event-handler' => '#\bon(error|load|click|mouseover|focus|toggle)\s*=#i',
            'javascript-uri' => '#javascript\s*:#i',
            'svg-onload'   => '#<\s*svg\b[^>]*\bon\w+\s*=#i',
            'iframe-tag'   => '#<\s*iframe\b#i',
            'document-cookie' => '#document\s*\.\s*cookie#i',
        ],
    ];
}

/** Field names whose values are never scanned or logged (secrets). */
function waf_is_sensitive_field(string $key): bool
{
    return (bool) preg_match(
        '/(pass(word)?|_csrf|token|secret|api[_-]?key|otp|pin|cvv|card)/i',
        $key
    );
}

/** Repeatedly URL-decode (max 3 rounds) so %252e%252e%252f cannot hide. */
function waf_normalize(string $value): string
{
    $value = mb_substr($value, 0, 20000);
    for ($i = 0; $i < 3; $i++) {
        $decoded = urldecode($value);
        if ($decoded === $value) {
            break;
        }
        $value = $decoded;
    }
    return str_replace('\\', '/', $value);
}

/**
 * Pure scanner (no DB, no exit) — returns the first hit as
 * ['type'=>..., 'pattern'=>..., 'source'=>..., 'snippet'=>...] or null.
 * $sources is a flat map of label => string value.
 */
function waf_scan(array $sources): ?array
{
    $patterns = waf_patterns();
    foreach ($sources as $source => $value) {
        if (!is_string($value) || $value === '') {
            continue;
        }
        $normalized = waf_normalize($value);
        foreach ($patterns as $type => $rules) {
            foreach ($rules as $label => $regex) {
                if (preg_match($regex, $normalized, $m, PREG_OFFSET_CAPTURE) === 1) {
                    $at = max(0, (int) $m[0][1] - 40);
                    return [
                        'type'    => $type,
                        'pattern' => $label,
                        'source'  => (string) $source,
                        'snippet' => mb_substr($normalized, $at, 160),
                    ];
                }
            }
        }
    }
    return null;
}

/** Flatten nested GET/POST arrays into label => value, skipping secrets. */
function waf_flatten(array $data, string $prefix, int $depth = 0): array
{
    $out = [];
    if ($depth > 4) {
        return $out;
    }
    foreach ($data as $key => $value) {
        $key = (string) $key;
        if (waf_is_sensitive_field($key)) {
            continue;
        }
        $label = $prefix . '[' . $key . ']';
        if (is_array($value)) {
            $out += waf_flatten($value, $label, $depth + 1);
        } elseif (is_scalar($value)) {
            $out[$label] = (string) $value;
        }
        if (count($out) >= 200) {
            break; // bound the work on huge payloads
        }
    }
    return $out;
}

/** True when this path's POST body is exempt from WAF scanning. */
function waf_skip_post_body(string $path): bool
{
    $skip = (string) env('WAF_SKIP_POST_PATHS', '/builder,/projects/,/webhooks/');
    foreach (explode(',', $skip) as $prefix) {
        $prefix = trim($prefix);
        if ($prefix !== '' && str_starts_with($path, $prefix)) {
            return true;
        }
    }
    return false;
}

/**
 * Inspect REQUEST_URI + GET values (+ POST values unless exempt).
 * On a hit: log_attack() (which may auto-block) and stop with a 403 page.
 * Returns normally when the request looks clean.
 */
function waf_check(): void
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    $sources = ['REQUEST_URI' => $uri];
    $sources += waf_flatten($_GET ?? [], 'GET');
    if ($method === 'POST' && !waf_skip_post_body($path)) {
        $sources += waf_flatten($_POST ?? [], 'POST');
    }

    $hit = waf_scan($sources);
    if ($hit === null) {
        return;
    }

    log_attack(
        $hit['type'],
        'pattern=' . $hit['pattern'] . ' source=' . $hit['source']
            . ' snippet=' . preg_replace('/\s+/', ' ', $hit['snippet']),
        $path
    );
    security_block_page('This request was blocked by the security filter.');
}

/* ------------------------------------------------------------------ middleware */

/** Standalone black 403 page (no layout, noindex). Exits. */
function security_block_page(string $message = 'Access denied.', int $status = 403): void
{
    http_response_code($status);
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Robots-Tag: noindex, nofollow');
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>403 — Blocked · Its2Pawan AI Builder</title></head>'
        . '<body style="background:#000;color:#f5f5f5;font-family:system-ui,sans-serif;'
        . 'display:grid;place-items:center;min-height:100vh;margin:0;text-align:center;padding:24px">'
        . '<main><p style="font-family:monospace;letter-spacing:.2em;color:#888">403</p>'
        . '<h1 style="margin:.2em 0">Request blocked</h1>'
        . '<p style="color:#aaa;max-width:440px">' . e($message) . '</p>'
        . '<p style="color:#666;font-size:.9rem">If you believe this is a mistake, '
        . 'contact <a href="mailto:support@rozhost.in" style="color:#fff">support@rozhost.in</a>.</p>'
        . '<p><a href="/" style="color:#fff">Back to home</a></p></main></body></html>';
    exit;
}

/**
 * Run on every non-static request before routing:
 *   1. blocked IP  -> 403 (with unblock time when known)
 *   2. WAF pattern -> log + 403 (and auto-block past the threshold)
 */
function security_middleware(): void
{
    $blocked = blocked_ip_record();
    if ($blocked !== null) {
        $until = trim((string) ($blocked['blocked_until'] ?? ''));
        security_block_page(
            'Your IP address is temporarily blocked due to repeated suspicious requests.'
            . ($until !== '' ? ' The block lifts at ' . $until . ' UTC.' : '')
        );
    }
    waf_check();
}

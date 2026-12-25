<?php
/**
 * Its2Pawan AI Builder — privacy-friendly traffic analytics.
 *
 * Table (created lazily by ensure_traffic_tables(), NOT in schema.sql):
 *   traffic_logs  one row per public page view
 *
 * Privacy: no raw IP or user-agent is stored. visitor_hash is
 * sha256(APP_KEY | date | ip | user-agent) — the date component rotates it
 * daily, so visitors can be counted per day but not tracked across days.
 * Referrers are stored without their query string. Country comes only from
 * a CDN header (CF-IPCountry) when present; otherwise 'unknown'. No
 * external lookup, no cookies, no third-party analytics.
 *
 * Parent wiring: after security_middleware() in app_dispatch():
 *   log_page_view();   // decides itself whether the request counts
 *
 * Only GET requests to public pages count. Skipped: /admin, /api, /assets,
 * account/builder/project pages, auth pages, webhooks, sitemap/robots and
 * any path ending in a static-file extension.
 */

declare(strict_types=1);

/* ------------------------------------------------------------------- tables */

function ensure_traffic_tables(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo = db();
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS traffic_logs (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            path         TEXT    NOT NULL DEFAULT '/',
            referrer     TEXT    NOT NULL DEFAULT '',
            visitor_hash TEXT    NOT NULL DEFAULT '',
            device       TEXT    NOT NULL DEFAULT 'desktop',
            browser      TEXT    NOT NULL DEFAULT 'Other',
            country      TEXT    NOT NULL DEFAULT 'unknown',
            created_at   TEXT    NOT NULL DEFAULT (datetime('now'))
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_traffic_created_at   ON traffic_logs (created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_traffic_path         ON traffic_logs (path)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_traffic_visitor_hash ON traffic_logs (visitor_hash)');
}

/* --------------------------------------------------------------- UA parsing */

/** desktop | mobile | tablet | bot */
function traffic_device(string $userAgent): string
{
    $ua = strtolower($userAgent);
    if (preg_match('/bot|crawler|spider|slurp|headless|curl|wget|python-requests/', $ua)) {
        return 'bot';
    }
    if (preg_match('/ipad|tablet|kindle|silk/', $ua)
        || (str_contains($ua, 'android') && !str_contains($ua, 'mobile'))) {
        return 'tablet';
    }
    if (preg_match('/mobile|iphone|ipod|android|windows phone/', $ua)) {
        return 'mobile';
    }
    return 'desktop';
}

/** Edge / Opera / Chrome / Firefox / Safari / Bot / Other (order matters). */
function traffic_browser(string $userAgent): string
{
    if (traffic_device($userAgent) === 'bot') {
        return 'Bot';
    }
    return match (true) {
        str_contains($userAgent, 'Edg/') || str_contains($userAgent, 'Edge/') => 'Edge',
        str_contains($userAgent, 'OPR/') || str_contains($userAgent, 'Opera') => 'Opera',
        str_contains($userAgent, 'Firefox/') => 'Firefox',
        str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'Chromium/') => 'Chrome',
        str_contains($userAgent, 'Safari/') => 'Safari',
        default => 'Other',
    };
}

/** Two-letter country from a CDN header, else 'unknown'. No IP lookup. */
function traffic_country(): string
{
    $code = strtoupper(trim((string) ($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')));
    return preg_match('/^[A-Z]{2}$/', $code) === 1 && $code !== 'XX' ? $code : 'unknown';
}

/* ------------------------------------------------------------------- logging */

/** True when $path is a public page worth counting. */
function traffic_is_public_path(string $path): bool
{
    $skipPrefixes = [
        '/admin', '/api', '/assets', '/dashboard', '/profile', '/builder',
        '/projects', '/credits', '/buy-credits', '/settings', '/logout',
        '/login', '/register', '/forgot', '/reset', '/webhooks', '/payments',
    ];
    foreach ($skipPrefixes as $prefix) {
        if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
            return false;
        }
    }
    if (in_array($path, ['/sitemap.xml', '/robots.txt', '/favicon.ico'], true)) {
        return false;
    }
    // Static files: /assets/style.css, /logo.png, /file.zip, ...
    if (preg_match('/\.(css|js|mjs|map|png|jpe?g|gif|svg|webp|ico|woff2?|ttf|zip|pdf|txt|xml)$/i', $path)) {
        return false;
    }
    return true;
}

/**
 * Record one page view. Returns true when a row was written, false when the
 * request was skipped (non-GET, non-public path) or the DB write failed.
 * Never throws — analytics must not break a page.
 */
function log_page_view(?string $path = null): bool
{
    try {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            return false;
        }
        $path ??= (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
        $path = '/' . trim($path, '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        if (!traffic_is_public_path($path)) {
            return false;
        }

        ensure_traffic_tables();

        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $ip = function_exists('client_ip')
            ? client_ip()
            : trim((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
        // Daily-rotating visitor hash: countable today, unlinkable tomorrow.
        $visitorHash = hash(
            'sha256',
            (string) env('APP_KEY', '') . '|' . gmdate('Y-m-d') . '|' . $ip . '|' . $ua
        );

        // Referrer without query string (queries can carry private tokens).
        $referrer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
        if ($referrer !== '') {
            $parts = parse_url($referrer);
            $referrer = is_array($parts) && isset($parts['host'])
                ? ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . ($parts['path'] ?? '/')
                : '';
        }

        db()->prepare(
            'INSERT INTO traffic_logs (path, referrer, visitor_hash, device, browser, country)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            mb_substr($path, 0, 500),
            mb_substr($referrer, 0, 500),
            $visitorHash,
            traffic_device($ua),
            traffic_browser($ua),
            traffic_country(),
        ]);
        return true;
    } catch (Throwable $ex) {
        error_log('[traffic] log_page_view failed: ' . $ex->getMessage());
        return false;
    }
}

/* --------------------------------------------------------------------- stats */

function traffic_scalar(string $sql, array $params = []): int
{
    try {
        ensure_traffic_tables();
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    } catch (Throwable $ex) {
        error_log('[traffic] stats query failed: ' . $ex->getMessage());
        return 0;
    }
}

function traffic_views_today(): int
{
    return traffic_scalar("SELECT COUNT(*) FROM traffic_logs WHERE date(created_at) = date('now')");
}

function traffic_uniques_today(): int
{
    return traffic_scalar(
        "SELECT COUNT(DISTINCT visitor_hash) FROM traffic_logs WHERE date(created_at) = date('now')"
    );
}

/** Most-viewed public pages over the last $days days. */
function traffic_popular_pages(int $limit = 10, int $days = 14): array
{
    try {
        ensure_traffic_tables();
        $stmt = db()->prepare(
            "SELECT path, COUNT(*) AS views, COUNT(DISTINCT visitor_hash) AS uniques
             FROM traffic_logs
             WHERE created_at >= datetime('now', ?)
             GROUP BY path ORDER BY views DESC, path ASC LIMIT ?"
        );
        $stmt->bindValue(1, '-' . max(1, $days) . ' days');
        $stmt->bindValue(2, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return array_map(static fn (array $r): array => [
            'path'    => (string) $r['path'],
            'views'   => (int) $r['views'],
            'uniques' => (int) $r['uniques'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $ex) {
        error_log('[traffic] popular pages failed: ' . $ex->getMessage());
        return [];
    }
}

/**
 * Zero-filled per-day series for the last $days days (oldest first):
 * [['date'=>'2026-12-25','views'=>n,'uniques'=>n], ...]
 */
function traffic_views_by_day(int $days = 14): array
{
    $days = max(1, $days);
    $byDate = [];
    try {
        ensure_traffic_tables();
        $stmt = db()->prepare(
            "SELECT date(created_at) AS day, COUNT(*) AS views,
                    COUNT(DISTINCT visitor_hash) AS uniques
             FROM traffic_logs
             WHERE created_at >= datetime('now', ?)
             GROUP BY day"
        );
        $stmt->execute(['-' . ($days - 1) . ' days']);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byDate[(string) $row['day']] = [
                'views'   => (int) $row['views'],
                'uniques' => (int) $row['uniques'],
            ];
        }
    } catch (Throwable $ex) {
        error_log('[traffic] views_by_day failed: ' . $ex->getMessage());
    }

    $series = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $date = gmdate('Y-m-d', time() - $i * 86400);
        $series[] = [
            'date'    => $date,
            'views'   => $byDate[$date]['views'] ?? 0,
            'uniques' => $byDate[$date]['uniques'] ?? 0,
        ];
    }
    return $series;
}

/** Zero-filled builds per day (from the builds table) for the admin chart. */
function traffic_builds_by_day(int $days = 14): array
{
    $days = max(1, $days);
    $byDate = [];
    try {
        $stmt = db()->prepare(
            "SELECT date(created_at) AS day, COUNT(*) AS builds
             FROM builds
             WHERE created_at >= datetime('now', ?)
             GROUP BY day"
        );
        $stmt->execute(['-' . ($days - 1) . ' days']);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byDate[(string) $row['day']] = (int) $row['builds'];
        }
    } catch (Throwable $ex) {
        // Builds table may not exist yet on a fresh install — chart shows 0s.
        error_log('[traffic] builds_by_day failed: ' . $ex->getMessage());
    }

    $series = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $date = gmdate('Y-m-d', time() - $i * 86400);
        $series[] = ['date' => $date, 'builds' => $byDate[$date] ?? 0];
    }
    return $series;
}

/** Breakdown rows for one dimension column (device/browser/country). */
function traffic_breakdown(string $column, int $days = 14, int $limit = 8): array
{
    if (!in_array($column, ['device', 'browser', 'country'], true)) {
        return [];
    }
    try {
        ensure_traffic_tables();
        $stmt = db()->prepare(
            "SELECT {$column} AS label, COUNT(*) AS views
             FROM traffic_logs
             WHERE created_at >= datetime('now', ?)
             GROUP BY {$column} ORDER BY views DESC LIMIT ?"
        );
        $stmt->bindValue(1, '-' . max(1, $days) . ' days');
        $stmt->bindValue(2, max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return array_map(static fn (array $r): array => [
            'label' => (string) $r['label'],
            'views' => (int) $r['views'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $ex) {
        error_log('[traffic] breakdown failed: ' . $ex->getMessage());
        return [];
    }
}

/** Everything the admin traffic page needs, in one array. */
function traffic_stats(int $days = 14): array
{
    $days = max(1, $days);
    return [
        'views_today'    => traffic_views_today(),
        'uniques_today'  => traffic_uniques_today(),
        'views_period'   => traffic_scalar(
            "SELECT COUNT(*) FROM traffic_logs WHERE created_at >= datetime('now', ?)",
            ['-' . $days . ' days']
        ),
        'uniques_period' => traffic_scalar(
            "SELECT COUNT(DISTINCT visitor_hash) FROM traffic_logs WHERE created_at >= datetime('now', ?)",
            ['-' . $days . ' days']
        ),
        'popular_pages'  => traffic_popular_pages(10, $days),
        'views_by_day'   => traffic_views_by_day($days),
        'builds_by_day'  => traffic_builds_by_day($days),
        'devices'        => traffic_breakdown('device', $days),
        'browsers'       => traffic_breakdown('browser', $days),
        'countries'      => traffic_breakdown('country', $days),
    ];
}

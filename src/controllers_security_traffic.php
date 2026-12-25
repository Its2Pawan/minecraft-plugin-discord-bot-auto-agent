<?php
/**
 * Security + traffic controllers.
 *
 *   admin_security()          GET  /admin/security   attacks, blocks, logins
 *                             POST /admin/security   action=unblock&blocked_id=N
 *   admin_traffic()           GET  /admin/traffic    views/builds charts
 *   page_security_activity()  GET  /settings/security own login/attack history
 *
 * Parent wiring (app.php routes):
 *   [['GET', 'POST'], '#^/admin/security$#', 'admin_security'],
 *   [['GET'],         '#^/admin/traffic$#', 'admin_traffic'],
 *   [['GET'],         '#^/settings/security$#', 'page_security_activity'],
 * plus security_middleware() + log_page_view() before routing (see
 * src/security.php header). All three pages pass noindex robots meta.
 */

declare(strict_types=1);

// Bootstrap loads controllers_*.php but not these two libraries yet, so pull
// them in here; the parent may also require them earlier — require_once is
// safe either way.
require_once BASE_PATH . '/src/security.php';
require_once BASE_PATH . '/src/traffic.php';

/* ------------------------------------------------------------------ helpers */

/** Add height_pct (0-100, min 2 for visibility) to a per-day series. */
function security_traffic_chart(array $series, string $valueKey): array
{
    $max = 0;
    foreach ($series as $row) {
        $max = max($max, (int) ($row[$valueKey] ?? 0));
    }
    foreach ($series as $i => $row) {
        $value = (int) ($row[$valueKey] ?? 0);
        $series[$i]['height_pct'] = $max > 0
            ? max($value > 0 ? 4 : 0, (int) round($value / $max * 100))
            : 0;
    }
    return $series;
}

function security_traffic_noindex(string $title, string $description): array
{
    // seo() merges extra keys into meta; layout should print meta['robots'].
    return seo($title, $description, ['robots' => 'noindex, nofollow'])
        + ['robots' => 'noindex, nofollow'];
}

/* ------------------------------------------------------------ admin: security */

function admin_security()
{
    require_admin();
    ensure_security_tables();

    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        csrf_check(); // exits 419 on failure; app.php also checks POSTs
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if ($action === 'unblock') {
            $id = (int) ($_POST['blocked_id'] ?? 0);
            if ($id > 0 && unblock_ip($id)) {
                flash('IP unblocked. It can access the site again.', 'success');
            } else {
                flash('That block no longer exists (it may have expired).', 'error');
            }
        } else {
            flash('Unknown action.', 'error');
        }
        redirect('/admin/security');
    }

    $pdo = db();
    $count = static function (string $sql, array $params = []) use ($pdo): int {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    };

    $stats = [
        'attacks_today'      => $count("SELECT COUNT(*) FROM attack_logs WHERE date(created_at) = date('now')"),
        'attacks_7d'         => $count("SELECT COUNT(*) FROM attack_logs WHERE created_at >= datetime('now', '-7 days')"),
        'blocked_active'     => $count(
            "SELECT COUNT(*) FROM blocked_ips
             WHERE blocked_until IS NULL OR blocked_until > datetime('now')"
        ),
        'failed_logins_24h'  => $count(
            "SELECT COUNT(*) FROM login_attempts_log
             WHERE success = 0 AND created_at >= datetime('now', '-1 day')"
        ),
    ];

    $attacks = $pdo->query(
        'SELECT a.id, a.ip_masked, a.type, a.path, a.detail, a.created_at,
                u.username, u.email
         FROM attack_logs a
         LEFT JOIN users u ON u.id = a.user_id
         ORDER BY a.id DESC LIMIT 100'
    )->fetchAll(PDO::FETCH_ASSOC);

    $blocked = $pdo->query(
        "SELECT id, ip_masked, reason, blocked_until, created_at
         FROM blocked_ips
         WHERE blocked_until IS NULL OR blocked_until > datetime('now')
         ORDER BY id DESC LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC);

    $loginAttempts = $pdo->query(
        'SELECT l.id, l.ip_masked, l.success, l.created_at, u.username, u.email
         FROM login_attempts_log l
         LEFT JOIN users u ON u.id = l.user_id
         ORDER BY l.id DESC LIMIT 50'
    )->fetchAll(PDO::FETCH_ASSOC);

    $attacksByType = $pdo->query(
        "SELECT type, COUNT(*) AS total FROM attack_logs
         WHERE created_at >= datetime('now', '-7 days')
         GROUP BY type ORDER BY total DESC"
    )->fetchAll(PDO::FETCH_ASSOC);

    return view('pages/admin/security', security_traffic_noindex(
        'Security — Admin · Its2Pawan AI Builder',
        'Attack log, blocked IPs and login attempts.'
    ) + [
        'stats'          => $stats,
        'attacks'        => $attacks,
        'blocked'        => $blocked,
        'loginAttempts'  => $loginAttempts,
        'attacksByType'  => $attacksByType,
        'threshold'      => (int) env('ATTACK_BLOCK_THRESHOLD', 5),
        'blockHours'     => max(1, (int) env('ATTACK_BLOCK_HOURS', 24)),
    ]);
}

/* ------------------------------------------------------------- admin: traffic */

function admin_traffic()
{
    require_admin();
    ensure_traffic_tables();

    $stats = traffic_stats(14);
    $stats['views_by_day'] = security_traffic_chart($stats['views_by_day'], 'views');
    $stats['builds_by_day'] = security_traffic_chart($stats['builds_by_day'], 'builds');
    $stats['builds_today'] = 0;
    foreach ($stats['builds_by_day'] as $row) {
        if ($row['date'] === gmdate('Y-m-d')) {
            $stats['builds_today'] = (int) $row['builds'];
        }
    }

    return view('pages/admin/traffic', security_traffic_noindex(
        'Traffic — Admin · Its2Pawan AI Builder',
        'Public page views, unique visitors and builds per day.'
    ) + [
        'stats' => $stats,
        'days'  => 14,
    ]);
}

/* ------------------------------------------------------- user: own activity */

function page_security_activity()
{
    $user = require_login();
    ensure_security_tables();

    $pdo = db();
    $userId = (int) $user['id'];
    $emailHash = login_identifier_hash((string) ($user['email'] ?? ''));

    // Own attempts: rows tied to the account, plus failed attempts that used
    // this account's email before a session existed (matched by hash only).
    $stmt = $pdo->prepare(
        'SELECT id, ip_masked, success, created_at
         FROM login_attempts_log
         WHERE user_id = ? OR (email_hash = ? AND email_hash <> \'\')
         ORDER BY id DESC LIMIT 50'
    );
    $stmt->execute([$userId, $emailHash]);
    $loginAttempts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Only attacks recorded while logged in as this user. Guest attacks from
    // a shared IP are deliberately not shown — they may belong to someone else.
    $stmt = $pdo->prepare(
        'SELECT id, ip_masked, type, path, created_at
         FROM attack_logs WHERE user_id = ?
         ORDER BY id DESC LIMIT 50'
    );
    $stmt->execute([$userId]);
    $attacks = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $blocked = blocked_ip_record();

    return view('pages/security-activity', security_traffic_noindex(
        'Security activity — Its2Pawan AI Builder',
        'Your recent login attempts and security events.'
    ) + [
        'user'           => $user,
        'loginAttempts'  => $loginAttempts,
        'attacks'        => $attacks,
        'currentIpMasked' => ip_masked(),
        'ipBlockedUntil' => $blocked !== null ? ($blocked['blocked_until'] ?? null) : null,
        'ipIsBlocked'    => $blocked !== null,
    ]);
}

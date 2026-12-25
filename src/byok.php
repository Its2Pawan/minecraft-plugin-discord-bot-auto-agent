<?php
/**
 * Its2Pawan AI Builder — BYOK (Bring Your Own Key) core.
 *
 * Users can plug in their own AI provider API key (free tiers included).
 * With their own key, builds bypass site credits AND the daily build limit —
 * no paid plan needed. Without it: Free = 1 successful build/day,
 * Pro = 20/day, Studio = unlimited.
 *
 * Tables (created by ensure_byok_tables(), seeded from providers_catalog()):
 *   providers(id, slug UNIQUE, name, tier, base_url, adapter, models_json,
 *             free_note, signup_url, enabled)
 *   user_api_keys(id, user_id FK, provider_slug, base_url, model,
 *                 key_encrypted, key_last4, is_default,
 *                 created_at, updated_at)  + index on user_id
 *   users.plan_slug is added defensively when missing (default 'free').
 *
 * Key storage: AES-256-GCM via openssl. The encryption key is
 * hash('sha256', APP_KEY, true) — set a long random APP_KEY in .env.
 * Stored value is base64(JSON{v, iv, tag, ct}); the raw key is never
 * stored, logged, or shown again (only key_last4, masked).
 *
 * Main API:
 *   ensure_byok_tables()                  create + seed (idempotent)
 *   providers_list($onlyEnabled = true)   provider rows (+ example_models)
 *   encrypt_key($plain) / decrypt_key($stored)
 *   mask_api_key($last4)                  "••••••••abcd"
 *   list_user_api_keys($uid)              masked rows, no secrets
 *   save_user_api_key(...) / delete_user_api_key($uid,$id)
 *   set_default_api_key($uid,$id)
 *   get_user_ai_config($uid)              default key, decrypted, for builds
 *   user_has_own_key($uid)
 *   daily_successful_builds($uid)         today's success/done builds
 *   free_daily_limit()                    1
 *   plan_daily_limit($plan)               free 1 | pro 20 | studio null
 *   user_plan_slug($uid)                  free | pro | studio
 *   can_build($uid, $usingOwnKey)         [allowed, reason, plan, ...]
 *   test_provider_key($provider,$base,$key,$model)  live ping, 10s timeout
 */

declare(strict_types=1);

require_once __DIR__ . '/providers_catalog.php';

/* ------------------------------------------------------------------ schema */

/**
 * Create the BYOK tables (idempotent), add users.plan_slug when missing,
 * and seed/refresh the providers table from the catalog. The admin's
 * enabled/disabled choice is preserved across re-seeds.
 */
function ensure_byok_tables(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo = db();
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS providers (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            slug        TEXT NOT NULL UNIQUE,
            name        TEXT NOT NULL,
            tier        TEXT NOT NULL DEFAULT 'both'
                        CHECK (tier IN ('free', 'paid', 'both')),
            base_url    TEXT NOT NULL DEFAULT '',
            adapter     TEXT NOT NULL DEFAULT 'openai-compatible',
            models_json TEXT NOT NULL DEFAULT '[]',
            free_note   TEXT NOT NULL DEFAULT '',
            signup_url  TEXT NOT NULL DEFAULT '',
            enabled     INTEGER NOT NULL DEFAULT 1
        )"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS user_api_keys (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id       INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            provider_slug TEXT NOT NULL,
            base_url      TEXT NOT NULL DEFAULT '',
            model         TEXT NOT NULL DEFAULT '',
            key_encrypted TEXT NOT NULL DEFAULT '',
            key_last4     TEXT NOT NULL DEFAULT '',
            is_default    INTEGER NOT NULL DEFAULT 0,
            created_at    TEXT NOT NULL DEFAULT (datetime('now')),
            updated_at    TEXT NOT NULL DEFAULT (datetime('now'))
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_user_api_keys_user
                ON user_api_keys (user_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_user_api_keys_user_default
                ON user_api_keys (user_id, is_default)');

    // Defensive: older installs have no plan column on users.
    if (function_exists('db_ensure_column')) {
        db_ensure_column($pdo, 'users', 'plan_slug',
            "ALTER TABLE users ADD COLUMN plan_slug TEXT NOT NULL DEFAULT 'free'");
    } else {
        $cols = $pdo->query('PRAGMA table_info(users)')->fetchAll();
        $names = array_column($cols, 'name');
        if (!in_array('plan_slug', $names, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN plan_slug TEXT NOT NULL DEFAULT 'free'");
        }
    }

    $upsert = $pdo->prepare(
        'INSERT INTO providers (slug, name, tier, base_url, adapter, models_json,
                                free_note, signup_url, enabled)
         VALUES (:slug, :name, :tier, :base_url, :adapter, :models_json,
                 :free_note, :signup_url, 1)
         ON CONFLICT(slug) DO UPDATE SET
             name = excluded.name, tier = excluded.tier,
             base_url = excluded.base_url, adapter = excluded.adapter,
             models_json = excluded.models_json,
             free_note = excluded.free_note, signup_url = excluded.signup_url'
    );
    foreach (providers_catalog() as $provider) {
        $upsert->execute([
            ':slug'        => $provider['slug'],
            ':name'        => $provider['name'],
            ':tier'        => $provider['tier'],
            ':base_url'    => $provider['base_url'],
            ':adapter'     => $provider['adapter'],
            ':models_json' => json_encode($provider['example_models'],
                                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ':free_note'   => $provider['free_tier_note'],
            ':signup_url'  => $provider['signup_url'],
        ]);
    }
}

/** Provider rows from the DB with example_models decoded. */
function providers_list(bool $onlyEnabled = true): array
{
    ensure_byok_tables();
    $sql = 'SELECT * FROM providers'
        . ($onlyEnabled ? ' WHERE enabled = 1' : '')
        . " ORDER BY CASE tier WHEN 'free' THEN 0 WHEN 'both' THEN 1 ELSE 2 END, name";
    $rows = db()->query($sql)->fetchAll();
    foreach ($rows as &$row) {
        $models = json_decode((string) ($row['models_json'] ?? '[]'), true);
        $row['example_models'] = is_array($models) ? array_values($models) : [];
        $row['free_tier_note'] = (string) ($row['free_note'] ?? '');
        $row['enabled'] = (int) ($row['enabled'] ?? 1);
    }
    unset($row);
    return $rows;
}

/** One provider row by slug (DB first, catalog fallback), or null. */
function provider_by_slug(string $slug): ?array
{
    ensure_byok_tables();
    $stmt = db()->prepare('SELECT * FROM providers WHERE slug = ? LIMIT 1');
    $stmt->execute([$slug]);
    $row = $stmt->fetch();
    if (is_array($row)) {
        $models = json_decode((string) ($row['models_json'] ?? '[]'), true);
        $row['example_models'] = is_array($models) ? array_values($models) : [];
        $row['free_tier_note'] = (string) ($row['free_note'] ?? '');
        $row['enabled'] = (int) ($row['enabled'] ?? 1);
        return $row;
    }
    $catalog = provider_catalog_by_slug($slug);
    if ($catalog !== null) {
        $catalog['enabled'] = 1;
    }
    return $catalog;
}

/* -------------------------------------------------------------- encryption */

/** 32-byte AES key derived from the APP_KEY env value. Throws when unset. */
function byok_encryption_key(): string
{
    $appKey = trim((string) env('APP_KEY', ''));
    if ($appKey === '') {
        throw new RuntimeException(
            'APP_KEY is not set in .env — it is required to encrypt user API keys. '
            . 'Generate one (e.g. php -r "echo bin2hex(random_bytes(32));") and add APP_KEY=... to .env. '
            . 'Never change it afterwards, or stored keys cannot be decrypted.'
        );
    }
    return hash('sha256', $appKey, true);
}

/**
 * Encrypt an API key with AES-256-GCM.
 * Returns base64(JSON{v:1, iv, tag, ct}) — iv/tag/ct base64 inside.
 */
function encrypt_key(string $plain): string
{
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('The openssl PHP extension is required for BYOK key encryption.');
    }
    $iv = random_bytes(12); // 96-bit IV, the GCM standard size
    $tag = '';
    $cipher = openssl_encrypt(
        $plain, 'aes-256-gcm', byok_encryption_key(),
        OPENSSL_RAW_DATA, $iv, $tag, '', 16
    );
    if ($cipher === false) {
        throw new RuntimeException('Could not encrypt the API key.');
    }
    return base64_encode((string) json_encode([
        'v'   => 1,
        'iv'  => base64_encode($iv),
        'tag' => base64_encode($tag),
        'ct'  => base64_encode($cipher),
    ]));
}

/** Decrypt a value produced by encrypt_key(). Null when it cannot be read. */
function decrypt_key(string $stored): ?string
{
    if ($stored === '' || !function_exists('openssl_decrypt')) {
        return null;
    }
    $json = base64_decode($stored, true);
    $data = $json === false ? null : json_decode($json, true);
    if (!is_array($data) || !isset($data['iv'], $data['tag'], $data['ct'])) {
        return null;
    }
    $iv = base64_decode((string) $data['iv'], true);
    $tag = base64_decode((string) $data['tag'], true);
    $ct = base64_decode((string) $data['ct'], true);
    if ($iv === false || $tag === false || $ct === false) {
        return null;
    }
    try {
        $plain = openssl_decrypt(
            $ct, 'aes-256-gcm', byok_encryption_key(),
            OPENSSL_RAW_DATA, $iv, $tag
        );
    } catch (Throwable) {
        return null; // e.g. APP_KEY missing/changed — treat as unreadable
    }
    return $plain === false ? null : $plain;
}

/** Last 4 characters of a key, for masked display. */
function key_last4(string $plain): string
{
    $plain = trim($plain);
    return $plain === '' ? '' : substr($plain, -4);
}

/** Masked key for display, e.g. "••••••••wxyz". Never reveals more. */
function mask_api_key(string $last4): string
{
    return $last4 === '' ? '••••••••' : '••••••••' . $last4;
}

/* ------------------------------------------------------------ user keys */

/**
 * A user's saved keys, masked — key_encrypted is never included.
 * Each row: id, provider_slug, provider_name, tier, adapter, base_url,
 * model, key_last4, masked_key, is_default, created_at, updated_at.
 */
function list_user_api_keys(int $userId): array
{
    ensure_byok_tables();
    $stmt = db()->prepare(
        'SELECT k.id, k.provider_slug, k.base_url, k.model, k.key_last4,
                k.is_default, k.created_at, k.updated_at,
                p.name AS provider_name, p.tier AS tier, p.adapter AS adapter,
                p.signup_url AS signup_url
         FROM user_api_keys k
         LEFT JOIN providers p ON p.slug = k.provider_slug
         WHERE k.user_id = ?
         ORDER BY k.is_default DESC, k.id DESC'
    );
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) {
        $row['provider_name'] = (string) ($row['provider_name'] ?? $row['provider_slug']);
        $row['masked_key'] = mask_api_key((string) ($row['key_last4'] ?? ''));
        $row['is_default'] = (int) ($row['is_default'] ?? 0);
    }
    unset($row);
    return $rows;
}

function user_has_own_key(int $userId): bool
{
    ensure_byok_tables();
    $stmt = db()->prepare('SELECT COUNT(*) FROM user_api_keys WHERE user_id = ?');
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn() > 0;
}

/**
 * Add a key, or edit one when $id is given (ownership enforced).
 * On edit, $plainKey === null/'' keeps the stored key.
 * The first key a user saves becomes the default automatically.
 * Returns the key row id.
 */
function save_user_api_key(
    int $userId,
    string $providerSlug,
    string $baseUrl,
    string $model,
    ?string $plainKey,
    bool $isDefault = false,
    ?int $id = null
): int {
    ensure_byok_tables();
    $pdo = db();
    $now = function_exists('now') ? now() : gmdate('Y-m-d H:i:s');

    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->exec('BEGIN IMMEDIATE');
    }
    try {
        if ($id !== null && $id > 0) {
            $stmt = $pdo->prepare(
                'SELECT id FROM user_api_keys WHERE id = ? AND user_id = ? LIMIT 1'
            );
            $stmt->execute([$id, $userId]);
            if ($stmt->fetchColumn() === false) {
                throw new RuntimeException('That API key was not found on your account.');
            }
            if ($plainKey !== null && trim($plainKey) !== '') {
                $update = $pdo->prepare(
                    'UPDATE user_api_keys
                     SET provider_slug = ?, base_url = ?, model = ?,
                         key_encrypted = ?, key_last4 = ?, updated_at = ?
                     WHERE id = ? AND user_id = ?'
                );
                $update->execute([
                    $providerSlug, $baseUrl, $model,
                    encrypt_key(trim($plainKey)), key_last4($plainKey),
                    $now, $id, $userId,
                ]);
            } else {
                $update = $pdo->prepare(
                    'UPDATE user_api_keys
                     SET provider_slug = ?, base_url = ?, model = ?, updated_at = ?
                     WHERE id = ? AND user_id = ?'
                );
                $update->execute([$providerSlug, $baseUrl, $model, $now, $id, $userId]);
            }
            $keyId = $id;
        } else {
            if ($plainKey === null || trim($plainKey) === '') {
                throw new RuntimeException('Paste your API key to save it.');
            }
            $count = $pdo->prepare('SELECT COUNT(*) FROM user_api_keys WHERE user_id = ?');
            $count->execute([$userId]);
            if ((int) $count->fetchColumn() === 0) {
                $isDefault = true; // first key becomes the default
            }
            $insert = $pdo->prepare(
                'INSERT INTO user_api_keys
                    (user_id, provider_slug, base_url, model, key_encrypted,
                     key_last4, is_default, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)'
            );
            $insert->execute([
                $userId, $providerSlug, $baseUrl, $model,
                encrypt_key(trim($plainKey)), key_last4($plainKey), $now, $now,
            ]);
            $keyId = (int) $pdo->lastInsertId();
        }

        if ($isDefault) {
            $pdo->prepare('UPDATE user_api_keys SET is_default = 0 WHERE user_id = ?')
                ->execute([$userId]);
            $pdo->prepare('UPDATE user_api_keys SET is_default = 1, updated_at = ?
                           WHERE id = ? AND user_id = ?')
                ->execute([$now, $keyId, $userId]);
        }

        if ($ownTransaction) {
            $pdo->exec('COMMIT');
        }
        return $keyId;
    } catch (Throwable $ex) {
        if ($ownTransaction) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // Surface the original error.
            }
        }
        throw $ex;
    }
}

/** Delete a key (ownership enforced). Promotes another key to default. */
function delete_user_api_key(int $userId, int $id): bool
{
    ensure_byok_tables();
    $pdo = db();
    $stmt = $pdo->prepare(
        'SELECT is_default FROM user_api_keys WHERE id = ? AND user_id = ? LIMIT 1'
    );
    $stmt->execute([$id, $userId]);
    $wasDefault = $stmt->fetchColumn();
    if ($wasDefault === false) {
        return false;
    }
    $pdo->prepare('DELETE FROM user_api_keys WHERE id = ? AND user_id = ?')
        ->execute([$id, $userId]);
    if ((int) $wasDefault === 1) {
        $next = $pdo->prepare(
            'SELECT id FROM user_api_keys WHERE user_id = ? ORDER BY id DESC LIMIT 1'
        );
        $next->execute([$userId]);
        $nextId = $next->fetchColumn();
        if ($nextId !== false) {
            $pdo->prepare('UPDATE user_api_keys SET is_default = 1 WHERE id = ?')
                ->execute([(int) $nextId]);
        }
    }
    return true;
}

/** Make one of the user's keys the default. False when not theirs. */
function set_default_api_key(int $userId, int $id): bool
{
    ensure_byok_tables();
    $pdo = db();
    $stmt = $pdo->prepare(
        'SELECT id FROM user_api_keys WHERE id = ? AND user_id = ? LIMIT 1'
    );
    $stmt->execute([$id, $userId]);
    if ($stmt->fetchColumn() === false) {
        return false;
    }
    $pdo->prepare('UPDATE user_api_keys SET is_default = 0 WHERE user_id = ?')
        ->execute([$userId]);
    $pdo->prepare('UPDATE user_api_keys SET is_default = 1, updated_at = ?
                   WHERE id = ? AND user_id = ?')
        ->execute([function_exists('now') ? now() : gmdate('Y-m-d H:i:s'), $id, $userId]);
    return true;
}

/**
 * The AI config a build should use for this user: their default key
 * (or most recent key), decrypted. Null when they have no usable key —
 * the builder then falls back to the site key / credits.
 *
 * @return array{provider_slug:string,provider_name:string,adapter:string,
 *               base_url:string,model:string,api_key:string,
 *               key_last4:string,key_id:int,is_default:int}|null
 */
function get_user_ai_config(int $userId): ?array
{
    ensure_byok_tables();
    $stmt = db()->prepare(
        'SELECT k.id, k.provider_slug, k.base_url, k.model, k.key_encrypted,
                k.key_last4, k.is_default,
                p.name AS provider_name, p.adapter AS adapter,
                p.base_url AS provider_base_url, p.enabled AS provider_enabled
         FROM user_api_keys k
         LEFT JOIN providers p ON p.slug = k.provider_slug
         WHERE k.user_id = ?
         ORDER BY k.is_default DESC, k.id DESC'
    );
    $stmt->execute([$userId]);
    foreach ($stmt->fetchAll() as $row) {
        if (isset($row['provider_enabled']) && (int) $row['provider_enabled'] === 0) {
            continue; // admin disabled this provider
        }
        $apiKey = decrypt_key((string) $row['key_encrypted']);
        if ($apiKey === null || $apiKey === '') {
            continue; // unreadable (APP_KEY changed?) — try the next key
        }
        $baseUrl = trim((string) $row['base_url']);
        if ($baseUrl === '') {
            $baseUrl = trim((string) ($row['provider_base_url'] ?? ''));
        }
        return [
            'provider_slug' => (string) $row['provider_slug'],
            'provider_name' => (string) ($row['provider_name'] ?? $row['provider_slug']),
            'adapter'       => (string) ($row['adapter'] ?? 'openai-compatible'),
            'base_url'      => $baseUrl,
            'model'         => (string) $row['model'],
            'api_key'       => $apiKey,
            'key_last4'     => (string) $row['key_last4'],
            'key_id'        => (int) $row['id'],
            'is_default'    => (int) $row['is_default'],
        ];
    }
    return null;
}

/* ----------------------------------------------------------- build limits */

/** Successful builds by this user today (UTC), via builds -> projects. */
function daily_successful_builds(int $userId): int
{
    try {
        $stmt = db()->prepare(
            "SELECT COUNT(*) FROM builds b
             JOIN projects p ON p.id = b.project_id
             WHERE p.user_id = ?
               AND LOWER(b.status) IN ('success', 'done', 'completed', 'ready')
               AND date(b.created_at) = date('now')"
        );
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    } catch (Throwable) {
        return 0; // builds/projects not there yet — never block on this
    }
}

/**
 * Free plan: successful builds per day on the site key.
 * Admin Site Settings (free_builds_per_day) win, then FREE_DAILY_BUILDS
 * env, default 1. An explicit 0 in settings means no free builds.
 */
function free_daily_limit(): int
{
    if (function_exists('site_setting')) {
        try {
            $value = site_setting('free_builds_per_day', null);
        } catch (Throwable) {
            $value = null;
        }
        if ($value !== null && $value !== '' && is_numeric($value) && (int) $value >= 0) {
            return (int) $value;
        }
    }
    $limit = function_exists('env_int') ? env_int('FREE_DAILY_BUILDS', 1) : 1;
    return $limit > 0 ? $limit : 1;
}

/** Testing mode on? Site Settings contract, else TEST_MODE env. */
function byok_test_mode(): bool
{
    if (function_exists('test_mode_enabled')) {
        try {
            return (bool) test_mode_enabled();
        } catch (Throwable) {
        }
    }
    if (function_exists('env_bool')) {
        return env_bool('TEST_MODE', false);
    }
    $value = $_ENV['TEST_MODE'] ?? getenv('TEST_MODE');
    return in_array(strtolower(trim((string) ($value ?: ''))), ['1', 'true', 'yes', 'on'], true);
}

/** Daily successful-build limit per plan. Null = unlimited. */
function plan_daily_limit(string $plan): ?int
{
    return match (strtolower(trim($plan))) {
        'studio' => null,
        'pro'    => 20,
        default  => free_daily_limit(), // free + anything unknown
    };
}

/**
 * The user's plan slug: users.plan_slug when set, else their latest paid
 * plan payment, else 'free'. Only free|pro|studio are returned.
 */
function user_plan_slug(int $userId): string
{
    ensure_byok_tables();
    try {
        $stmt = db()->prepare('SELECT plan_slug FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $plan = strtolower(trim((string) ($stmt->fetchColumn() ?: '')));
        if (in_array($plan, ['pro', 'studio'], true)) {
            return $plan;
        }
        if ($plan === 'free') {
            // Column exists but may just be the default — a paid payment
            // below can still upgrade the answer.
        }
    } catch (Throwable) {
        // plan_slug column missing on very old installs.
    }
    try {
        $stmt = db()->prepare(
            "SELECT plan_slug FROM payments
             WHERE user_id = ? AND status = 'paid'
               AND LOWER(plan_slug) IN ('pro', 'studio')
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$userId]);
        $plan = strtolower(trim((string) ($stmt->fetchColumn() ?: '')));
        if (in_array($plan, ['pro', 'studio'], true)) {
            return $plan;
        }
    } catch (Throwable) {
        // payments table missing — free it is.
    }
    return 'free';
}

/**
 * Can this user start a build right now?
 *
 * Own key ($usingOwnKey = true, i.e. get_user_ai_config() returned a key)
 * bypasses site credits AND the daily limit — no paid plan needed.
 * Testing mode + an admin account (users.role = 'admin') also bypasses
 * the daily limit, so admins can test builds freely; regular users in
 * testing mode keep their normal limit.
 * Otherwise the plan's daily successful-build limit applies
 * (free 1/day, pro 20/day, studio unlimited). Credits are reported for
 * display; charging them stays the builder's job.
 *
 * @return array{0:bool,1:string,2:string,allowed:bool,reason:string,
 *               plan:string,limit:?int,used:int,remaining:?int,
 *               credits:int,using_own_key:bool}
 */
function can_build(int $userId, bool $usingOwnKey = false): array
{
    $plan = user_plan_slug($userId);
    $used = daily_successful_builds($userId);
    $limit = plan_daily_limit($plan);
    $credits = 0;
    $isAdmin = false;
    try {
        $stmt = db()->prepare('SELECT credits, role FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (is_array($row)) {
            $credits = (int) ($row['credits'] ?? 0);
            $isAdmin = (($row['role'] ?? 'user') === 'admin');
        }
    } catch (Throwable) {
        $credits = 0;
    }
    $testMode = byok_test_mode();
    $testBypass = $testMode && $isAdmin;

    if ($testBypass) {
        $allowed = true;
        $reason = 'TEST MODE: admin account — daily build limit bypassed for testing '
            . "({$used} successful build(s) already used today).";
        $remaining = null;
    } elseif ($usingOwnKey) {
        $allowed = true;
        $reason = 'Using your own API key — no site credits and no daily build limit.';
        $remaining = null;
    } elseif ($limit === null) {
        $allowed = true;
        $reason = 'Studio plan — unlimited builds.';
        $remaining = null;
    } elseif ($used < $limit) {
        $allowed = true;
        $remaining = $limit - $used;
        $reason = $plan === 'free'
            ? "Free plan: {$used}/{$limit} successful build(s) used today. "
              . 'Add your own API key (free tiers work) for unlimited builds.'
            : ucfirst($plan) . " plan: {$used}/{$limit} successful builds used today.";
    } else {
        $allowed = false;
        $remaining = 0;
        $reason = $plan === 'free'
            ? "Free plan limit reached ({$limit} successful build/day). "
              . 'Add your own API key — many providers are free — to build without limits, '
              . 'or upgrade to Pro/Studio. Your limit resets tomorrow (UTC).'
            : ucfirst($plan) . " plan limit reached ({$limit} successful builds/day). "
              . 'Add your own API key to build without limits, or wait until tomorrow (UTC).';
    }

    return [
        0 => $allowed, 1 => $reason, 2 => $plan,
        'allowed'       => $allowed,
        'reason'        => $reason,
        'plan'          => $plan,
        'limit'         => ($usingOwnKey || $testBypass) ? null : $limit,
        'test_mode'     => $testMode,
        'is_admin'      => $isAdmin,
        'used'          => $used,
        'remaining'     => $remaining,
        'credits'       => $credits,
        'using_own_key' => $usingOwnKey,
    ];
}

/* -------------------------------------------------------------- key test */

/**
 * Validate a user-supplied base URL. Returns an error string, or null when
 * OK. http/https only, no embedded credentials, cloud-metadata endpoints
 * blocked. localhost/private hosts stay allowed on purpose: Ollama and
 * LM Studio are local providers.
 */
function byok_validate_base_url(string $baseUrl): ?string
{
    $baseUrl = trim($baseUrl);
    if ($baseUrl === '') {
        return null; // empty = use the catalog default (checked by caller)
    }
    $parts = parse_url($baseUrl);
    if ($parts === false || empty($parts['host'])
        || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
        return 'Base URL must be a full http:// or https:// URL.';
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        return 'Base URL must not contain a username or password.';
    }
    $host = strtolower(trim((string) $parts['host'], '[]'));
    if (in_array($host, ['169.254.169.254', 'metadata.google.internal', 'metadata'], true)) {
        return 'That base URL is not allowed.';
    }
    return null;
}

/**
 * One HTTP GET with a hard timeout. Returns [status, body, error].
 * The API key travels in headers only and is never logged.
 *
 * @return array{0:int,1:string,2:string}
 */
function byok_http_get(string $url, array $headers, int $timeoutSec = 10): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            return [0, '', 'Could not start the request.'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSec),
            CURLOPT_TIMEOUT        => $timeoutSec,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        return [$status, is_string($body) ? $body : '', $error];
    }
    $context = stream_context_create(['http' => [
        'method'        => 'GET',
        'header'        => implode("\r\n", $headers),
        'timeout'       => $timeoutSec,
        'ignore_errors' => true,
    ]]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, is_string($body) ? $body : '',
            $body === false ? 'Request failed.' : ''];
}

/**
 * Live-test a provider key with a real request (10s timeout):
 *   openai-compatible / custom  GET {base}/models        Bearer key
 *   gemini                      GET {base}/models        Bearer (OpenAI-compat
 *                               base) or x-goog-api-key (native base)
 *   anthropic                   GET {base}/v1/models     x-api-key header
 *   cohere                      GET {base}/models        Bearer key
 *   ollama                      GET {origin}/api/tags    no key needed
 *
 * $provider is a slug or a provider row (adapter is read from it).
 * The key is never logged or included in the result.
 *
 * @return array{ok:bool,message:string,models_count:?int,status:int,
 *               model_found:?bool}
 */
function test_provider_key(
    string|array $provider,
    string $baseUrl,
    string $apiKey,
    string $model = ''
): array {
    $row = is_array($provider) ? $provider : provider_by_slug($provider);
    $name = (string) ($row['name'] ?? (is_string($provider) ? $provider : 'Provider'));
    $adapter = strtolower((string) ($row['adapter'] ?? 'openai-compatible'));
    $base = rtrim(trim($baseUrl), '/');
    if ($base === '') {
        $base = rtrim(trim((string) ($row['base_url'] ?? '')), '/');
    }
    $fail = static fn(string $message, int $status = 0): array => [
        'ok' => false, 'message' => $message, 'models_count' => null,
        'status' => $status, 'model_found' => null,
    ];

    if ($base === '') {
        return $fail("{$name} needs a base URL — paste the one from your "
            . 'provider account/docs, then test again.');
    }
    $urlError = byok_validate_base_url($base);
    if ($urlError !== null) {
        return $fail($urlError);
    }
    $needsKey = !in_array($adapter, ['ollama'], true)
        && !str_contains($base, 'localhost') && !str_contains($base, '127.0.0.1');
    if ($needsKey && trim($apiKey) === '') {
        return $fail('Paste your API key first, then test.');
    }

    $headers = ['Accept: application/json'];
    if ($adapter === 'anthropic') {
        $url = $base . '/v1/models';
        $headers[] = 'x-api-key: ' . $apiKey;
        $headers[] = 'anthropic-version: 2023-06-01';
    } elseif ($adapter === 'gemini' && !str_contains($base, '/openai')) {
        // Native Gemini base, e.g. https://generativelanguage.googleapis.com
        $url = $base . '/v1beta/models';
        $headers[] = 'x-goog-api-key: ' . $apiKey;
    } elseif ($adapter === 'ollama') {
        $origin = preg_replace('#/v1$#', '', $base) ?? $base;
        $url = $origin . '/api/tags';
    } else {
        // openai-compatible, gemini (OpenAI-compat base), cohere, custom
        $url = $base . '/models';
        if (trim($apiKey) !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
    }

    [$status, $body, $error] = byok_http_get($url, $headers, 10);

    if ($status === 0) {
        $hint = $adapter === 'ollama' || str_contains($base, 'localhost')
            ? ' Is the local server running and reachable from this site?'
            : ' Check the base URL and your connection.';
        // $error is a transport message (host/timeout), never the key.
        return $fail("Could not reach {$name}." . $hint
            . ($error !== '' ? ' (' . $error . ')' : ''));
    }
    if ($status === 401 || $status === 403) {
        return $fail("{$name} rejected the key (HTTP {$status}). "
            . 'Check the key is copied fully and belongs to this provider.', $status);
    }
    if ($status === 404) {
        return $fail("{$name} answered HTTP 404 for the models list — "
            . 'the base URL is probably wrong for this provider.', $status);
    }
    if ($status < 200 || $status >= 300) {
        return $fail("{$name} answered HTTP {$status}. "
            . 'The key may be valid but the provider is limiting or down — try again shortly.', $status);
    }

    $data = json_decode($body, true);
    $models = null;
    if (is_array($data)) {
        foreach (['data', 'models'] as $field) {
            if (isset($data[$field]) && is_array($data[$field])) {
                $models = $data[$field];
                break;
            }
        }
    }
    $count = $models === null ? null : count($models);

    $modelFound = null;
    if ($model !== '' && $models !== null) {
        $modelFound = false;
        foreach ($models as $entry) {
            $id = is_array($entry)
                ? (string) ($entry['id'] ?? $entry['name'] ?? '')
                : (string) $entry;
            // Gemini native ids look like "models/gemini-2.5-flash".
            if ($id === $model || $id === 'models/' . $model
                || str_starts_with($id, $model . ':')) {
                $modelFound = true;
                break;
            }
        }
    }

    $message = "Key works — {$name} accepted it"
        . ($count !== null ? " and listed {$count} model(s)." : '.');
    if ($model !== '' && $modelFound === false) {
        $message .= " Note: model \"{$model}\" was not in the list — "
            . 'check the exact model id on the provider site.';
    } elseif ($model !== '' && $modelFound === true) {
        $message .= " Model \"{$model}\" is available.";
    }

    return [
        'ok'           => true,
        'message'      => $message,
        'models_count' => $count,
        'status'       => $status,
        'model_found'  => $modelFound,
    ];
}

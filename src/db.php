<?php
/**
 * Its2Pawan AI Builder — database layer (PDO SQLite).
 *
 * db()          shared PDO connection to storage/app.sqlite
 * migrate_db()  runs database/schema.sql (idempotent) + seeds plans
 *
 * Note: the account whose email matches the ADMIN_EMAIL env value is promoted
 * to role=admin by the auth controller at registration time; this file only
 * creates the schema and seed data.
 *
 * DB_DRIVER: only "sqlite" is supported today. The schema in
 * database/schema.sql is deliberately kept MySQL-compatible in shape
 * (same table/column names) so a future DB_DRIVER=mysql for shared hosting
 * only has to translate PRAGMA / AUTOINCREMENT / datetime('now') defaults.
 * Setting DB_DRIVER to anything else throws instead of silently misbehaving.
 */

declare(strict_types=1);

/**
 * Shared PDO connection (created once per request).
 */
function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $driver = strtolower(trim((string) env('DB_DRIVER', 'sqlite')));
    if ($driver !== 'sqlite') {
        throw new RuntimeException(
            "DB_DRIVER '{$driver}' is not supported yet. " .
            'Only sqlite is available; MySQL support is planned (see README.md).'
        );
    }

    $path = trim((string) env('DB_PATH', ''));
    if ($path === '') {
        $path = STORAGE_PATH . '/app.sqlite';
    } elseif ($path[0] !== '/' && !preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
        // Relative DB_PATH is resolved against the project root.
        $path = BASE_PATH . '/' . $path;
    }

    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create database directory: {$dir}");
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    // Foreign keys are off by default in SQLite — turn them on, always.
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');

    return $pdo;
}

/**
 * Create/upgrade the schema from database/schema.sql and seed default plans.
 * Safe to call on every request; runs at most once per request.
 */
function migrate_db(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo = db();
    $pdo->exec('PRAGMA foreign_keys = ON');

    $schemaFile = BASE_PATH . '/database/schema.sql';
    if (!is_file($schemaFile)) {
        throw new RuntimeException("Schema file not found: {$schemaFile}");
    }

    $sql = (string) file_get_contents($schemaFile);
    if (trim($sql) !== '') {
        // PDO SQLite exec() runs multiple statements in one call.
        $pdo->exec($sql);
    }

    // Upgrade path for databases created before a column existed:
    // CREATE TABLE IF NOT EXISTS cannot add columns to an existing table.
    db_ensure_column($pdo, 'users', 'role',
        "ALTER TABLE users ADD COLUMN role TEXT NOT NULL DEFAULT 'user'");
    db_ensure_column($pdo, 'users', 'credits',
        'ALTER TABLE users ADD COLUMN credits INTEGER NOT NULL DEFAULT 100');
    db_ensure_column($pdo, 'projects', 'log',
        "ALTER TABLE projects ADD COLUMN log TEXT NOT NULL DEFAULT ''");
    db_ensure_column($pdo, 'projects', 'updated_at',
        "ALTER TABLE projects ADD COLUMN updated_at TEXT NOT NULL DEFAULT ''");
    db_ensure_column($pdo, 'contact_messages', 'status',
        "ALTER TABLE contact_messages ADD COLUMN status TEXT NOT NULL DEFAULT 'new'");

    db_seed_plans($pdo);
}

/**
 * Add $column to $table via $alterSql when it does not exist yet.
 */
function db_ensure_column(PDO $pdo, string $table, string $column, string $alterSql): void
{
    $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
    if ($stmt === false) {
        return;
    }
    foreach ($stmt->fetchAll() as $col) {
        if (($col['name'] ?? null) === $column) {
            return;
        }
    }
    $pdo->exec($alterSql);
}

/**
 * Seed the free / pro / studio plans when the plans table is empty.
 * Prices are plain numbers in the display currency (INR); features is a
 * JSON array of strings. Admins can edit all of this at /admin/plans.
 */
function db_seed_plans(PDO $pdo): void
{
    $count = (int) $pdo->query('SELECT COUNT(*) FROM plans')->fetchColumn();
    if ($count > 0) {
        return;
    }

    $plans = [
        [
            'slug'     => 'free',
            'name'     => 'Free',
            'price'    => 0,
            'credits'  => 100,
            'sort'     => 1,
            'features' => [
                '100 starter credits',
                'AI project builder',
                'Checkpoints and rollback',
                'ZIP download',
                'Community support',
            ],
        ],
        [
            'slug'     => 'pro',
            'name'     => 'Pro',
            'price'    => 499,
            'credits'  => 1000,
            'sort'     => 2,
            'features' => [
                '1,000 credits every cycle',
                'Everything in Free',
                'Larger project sandboxes',
                'Priority build queue',
                'Email support',
            ],
        ],
        [
            'slug'     => 'studio',
            'name'     => 'Studio',
            'price'    => 1499,
            'credits'  => 5000,
            'sort'     => 3,
            'features' => [
                '5,000 credits every cycle',
                'Everything in Pro',
                'Maximum sandbox quota',
                'Fastest build queue',
                'Priority support',
            ],
        ],
    ];

    $insert = $pdo->prepare(
        'INSERT INTO plans (slug, name, price, credits, features, sort)
         VALUES (:slug, :name, :price, :credits, :features, :sort)'
    );

    foreach ($plans as $plan) {
        $insert->execute([
            ':slug'     => $plan['slug'],
            ':name'     => $plan['name'],
            ':price'    => $plan['price'],
            ':credits'  => $plan['credits'],
            ':features' => json_encode($plan['features'], JSON_UNESCAPED_SLASHES),
            ':sort'     => $plan['sort'],
        ]);
    }
}

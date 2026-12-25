<?php
/**
 * Its2Pawan AI Builder — Custom AI Docs test (CLI).
 *
 * Standalone: boots the app against a throwaway SQLite DB in a temp dir,
 * creates a test user directly in the DB, then exercises the core API:
 *   create (paste) -> retrieve (keyword chunk) -> free-plan quota (5 ok,
 *   6th blocked) -> extension/traversal validation -> SSRF URL rejection
 *   -> delete cleanup.
 *
 * Optional HTTP end-to-end (only when TEST_BASE_URL is set): register,
 * upload a doc as multipart, run a build, assert the response/log contains
 * "Custom doc source". Skipped gracefully when unset or ext-curl missing.
 *
 * Usage:
 *   php scripts/test_ai_docs.php
 *   TEST_BASE_URL=http://localhost:8000 php scripts/test_ai_docs.php
 *
 * Exit code 0 = all checks passed, 1 = at least one FAIL.
 *
 * Expected core API (src/ai_docs.php). Calls are built by reflection from
 * parameter names, so argument order may vary; recognised shapes:
 *   ai_docs_create(int $userId, array $data) | ai_docs_create(array $data)
 *   ai_docs_create(int $userId, string $title, string $content, ...)
 *     $data keys: user_id, title, content/body, scope, source, filename
 *     returns: int doc id | ['ok'=>bool,'id'=>int,'error'=>string] | bool
 *              (throwing on refusal also counts as blocked)
 *   ai_docs_retrieve(int $userId, string $query, ...) -> string|array chunks
 *   ai_docs_fetch_url(string $url) -> string|array, refusal = false/null/
 *              ['ok'=>false] / exception
 *   ai_docs_delete(int $userId, int $docId) (or ai_docs_destroy /
 *              ai_docs_delete_doc, either argument order)
 *   ai_docs_validate_extension(string $filename) (or ..._filename /
 *              ai_docs_allowed_extension) -> bool|array, refusal as above;
 *              a sanitised basename back also passes the traversal check.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

/* ------------------------------------------------------------ harness */

$passes = 0;
$fails  = 0;

function check(string $name, bool $ok, string $detail = ''): bool
{
    global $passes, $fails;
    if ($ok) {
        $passes++;
        echo "PASS  {$name}\n";
    } else {
        $fails++;
        echo "FAIL  {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
    return $ok;
}

function summary_and_exit(): never
{
    global $passes, $fails;
    echo str_repeat('-', 60) . "\n";
    echo "{$passes} passed, {$fails} failed\n";
    exit($fails === 0 ? 0 : 1);
}

/* ------------------------------------------------- isolated bootstrap */

$basePath = dirname(__DIR__);
$tmpDir   = sys_get_temp_dir() . '/ai_docs_test_' . bin2hex(random_bytes(6));
if (!mkdir($tmpDir, 0775, true) && !is_dir($tmpDir)) {
    fwrite(STDERR, "Cannot create temp dir {$tmpDir}\n");
    exit(1);
}
$dbPath = $tmpDir . '/test.sqlite';

// Real env wins over .env in the loader, so set all three channels first.
foreach (['DB_PATH' => $dbPath, 'APP_DEBUG' => 'true', 'DB_DRIVER' => 'sqlite'] as $k => $v) {
    putenv("{$k}={$v}");
    $_ENV[$k]    = $v;
    $_SERVER[$k] = $v;
}

register_shutdown_function(static function () use ($tmpDir): void {
    foreach (glob($tmpDir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($tmpDir);
});

require $basePath . '/src/bootstrap.php';

// Core may not be wired into bootstrap yet during integration.
if (!function_exists('ai_docs_create') && is_file($basePath . '/src/ai_docs.php')) {
    require_once $basePath . '/src/ai_docs.php';
}

/* ------------------------------------------------------- API adapters */

/** Normalise any core return shape to ['ok'=>bool,'id'=>?int,'error'=>string]. */
function normalise_result(mixed $result): array
{
    if (is_int($result)) {
        return ['ok' => $result > 0, 'id' => $result > 0 ? $result : null, 'error' => ''];
    }
    if (is_bool($result)) {
        return ['ok' => $result, 'id' => null, 'error' => ''];
    }
    if (is_array($result)) {
        $id = isset($result['id']) ? (int) $result['id']
            : (isset($result['doc_id']) ? (int) $result['doc_id'] : null);
        $error = (string) ($result['error'] ?? $result['message'] ?? '');
        if (array_key_exists('ok', $result)) {
            return ['ok' => (bool) $result['ok'], 'id' => $id, 'error' => $error];
        }
        if ($error !== '') {
            return ['ok' => false, 'id' => $id, 'error' => $error];
        }
        return ['ok' => $id !== null && $id > 0, 'id' => $id, 'error' => ''];
    }
    if (is_string($result) && $result !== '') {
        return ['ok' => true, 'id' => null, 'error' => ''];
    }
    return ['ok' => false, 'id' => null, 'error' => 'empty/false result'];
}

/**
 * Call $fn filling arguments by parameter name from $values.
 * Optional parameters not in $values are left to their defaults.
 */
function call_by_name(string $fn, array $values): mixed
{
    $ref  = new ReflectionFunction($fn);
    $args = [];
    foreach ($ref->getParameters() as $param) {
        $name = $param->getName();
        if (array_key_exists($name, $values)) {
            $args[] = $values[$name];
        } elseif ($param->isDefaultValueAvailable()) {
            $args[] = $param->getDefaultValue();
        } elseif ($param->allowsNull()) {
            $args[] = null;
        } else {
            $type   = $param->getType();
            $args[] = ($type instanceof ReflectionNamedType && $type->getName() === 'int') ? 0
                : (($type instanceof ReflectionNamedType && $type->getName() === 'array') ? [] : '');
        }
    }
    return $fn(...$args);
}

/** Create a doc via whichever ai_docs_create shape the core exposes. */
function api_create(int $userId, string $title, string $content, ?string $filename = null): array
{
    $data = [
        'user_id'  => $userId,
        'title'    => $title,
        'content'  => $content,
        'body'     => $content,
        'scope'    => 'user',
        'source'   => 'paste',
        'type'     => 'paste',
        'filename' => $filename ?? 'doc.md',
        'original_name' => $filename ?? 'doc.md',
        'source_type' => 'paste',
        'name'     => $title,
    ];
    try {
        $result = call_by_name('ai_docs_create', [
            'userId' => $userId, 'user_id' => $userId, 'uid' => $userId, 'owner_id' => $userId,
            'data' => $data, 'input' => $data, 'doc' => $data,
            'title' => $title, 'name' => $title,
            'content' => $content, 'body' => $content, 'text' => $content,
            'filename' => $data['filename'],
        ]);
        return normalise_result($result);
    } catch (Throwable $e) {
        return ['ok' => false, 'id' => null, 'error' => $e->getMessage()];
    }
}

/** Flatten retrieve() output (string|list of chunk arrays) to plain text. */
function flatten_text(mixed $value): string
{
    if (is_string($value)) {
        return $value;
    }
    if (is_array($value)) {
        $parts = [];
        foreach ($value as $item) {
            $parts[] = flatten_text($item);
        }
        return implode("\n", $parts);
    }
    return is_scalar($value) ? (string) $value : '';
}

function api_retrieve(int $userId, string $query): string
{
    $result = call_by_name('ai_docs_retrieve', [
        'userId' => $userId, 'user_id' => $userId, 'uid' => $userId, 'owner_id' => $userId,
        'query' => $query, 'prompt' => $query, 'keyword' => $query, 'search' => $query,
        'projectId' => null, 'project_id' => null,
    ]);
    return flatten_text($result);
}

/* ------------------------------------------------------------ guards */

$deleteFn = null;
foreach (['ai_docs_delete', 'ai_docs_destroy', 'ai_docs_delete_doc'] as $candidate) {
    if (function_exists($candidate)) {
        $deleteFn = $candidate;
        break;
    }
}
$validateFn = null;
foreach (['ai_docs_validate_extension', 'ai_docs_validate_filename', 'ai_docs_allowed_extension', 'ai_docs_check_extension'] as $candidate) {
    if (function_exists($candidate)) {
        $validateFn = $candidate;
        break;
    }
}

$missing = [];
foreach (['ai_docs_create', 'ai_docs_retrieve', 'ai_docs_fetch_url'] as $fn) {
    if (!function_exists($fn)) {
        $missing[] = $fn;
    }
}
if ($deleteFn === null) {
    $missing[] = 'ai_docs_delete (or ai_docs_destroy / ai_docs_delete_doc)';
}
if (!check('core ai_docs functions exist', $missing === [],
    $missing === [] ? '' : 'missing: ' . implode(', ', $missing) . ' — is src/ai_docs.php built and loaded?')) {
    summary_and_exit();
}

/* --------------------------------------------------------- test user */

$pdo   = db();
$email = 'ai-docs-test-' . bin2hex(random_bytes(4)) . '@example.com';
$stmt  = $pdo->prepare('INSERT INTO users (email, username, password_hash) VALUES (?, ?, ?)');
$stmt->execute([$email, 'ai_docs_test_' . bin2hex(random_bytes(3)), password_hash('test-password-123', PASSWORD_DEFAULT)]);
$userId = (int) $pdo->lastInsertId();

// Free plan drives the quota check (users.plan_slug added by byok/ai_docs).
$columns = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
if (in_array('plan_slug', $columns, true)) {
    $pdo->prepare("UPDATE users SET plan_slug = 'free' WHERE id = ?")->execute([$userId]);
}
check('test user created on free plan', $userId > 0, "user_id={$userId}");

/* ---------------------------------------------- create + retrieve */

$keyword = 'zorblax';
$content = "# Zorblax API notes\n\n"
    . "The zorblax command /healx heals the player to full health. "
    . "Permission node: zorblax.healx. Cooldown: 30 seconds per player, "
    . "stored in SQLite. Success message: \"You feel restored.\" "
    . "Config key: healx.cooldown-seconds.";

$createdIds = [];
$first = api_create($userId, 'Zorblax API notes', $content);
if (check('ai_docs_create (paste) succeeds', $first['ok'], $first['error']) && $first['id'] !== null) {
    $createdIds[] = $first['id'];
}

try {
    $chunks = api_retrieve($userId, 'How does the zorblax /healx command work?');
    check('ai_docs_retrieve returns chunk containing keyword',
        str_contains(strtolower($chunks), $keyword),
        $chunks === '' ? 'retrieve returned nothing' : 'keyword not in: ' . substr($chunks, 0, 200));
} catch (Throwable $e) {
    check('ai_docs_retrieve returns chunk containing keyword', false, $e->getMessage());
}

/* ------------------------------------- extension / traversal guard */

$rejected = static function (mixed $result): bool {
    if (is_array($result) && array_key_exists('ok', $result)) {
        return !(bool) $result['ok'];
    }
    return $result === false || $result === null || $result === '';
};

if ($validateFn !== null) {
    try {
        check("{$validateFn} rejects .exe", $rejected($validateFn('evil.exe')));
    } catch (Throwable) {
        check("{$validateFn} rejects .exe", true);
    }
    try {
        $trav = $validateFn('../../secret.md');
        // Rejection passes; so does returning a sanitised basename.
        $safe = $rejected($trav)
            || (is_string($trav) && !str_contains($trav, '/') && !str_contains($trav, '..'));
        check("{$validateFn} rejects/sanitises traversal name", $safe,
            is_string($trav) ? "returned: {$trav}" : '');
    } catch (Throwable) {
        check("{$validateFn} rejects/sanitises traversal name", true);
    }
} else {
    // No validator exposed: a create carrying an .exe filename must refuse.
    $exe = api_create($userId, 'evil', 'MZ binary junk', 'evil.exe');
    if ($exe['ok'] && $exe['id'] !== null) {
        $createdIds[] = $exe['id'];
    }
    check('ai_docs_create rejects .exe filename (no validator fn)', !$exe['ok'],
        'no ai_docs_validate_* function and .exe create was accepted');
    echo "SKIP  traversal-name check (no ai_docs_validate_* function exposed)\n";
}

/* ------------------------------------------------------ free quota */

// Free plan = 5 docs. Top up to 5, then the 6th must be blocked.
$have = count($createdIds) > 0 ? 1 : 0; // the zorblax doc (exe attempt must not have counted)
for ($i = $have + 1; $i <= 5; $i++) {
    $r = api_create($userId, "Quota filler {$i}", "Filler doc {$i} about nothing in particular.");
    if ($r['ok'] && $r['id'] !== null) {
        $createdIds[] = $r['id'];
    }
    check("free quota: doc {$i} of 5 accepted", $r['ok'], $r['error']);
}
$sixth = api_create($userId, 'One too many', 'This sixth doc must be refused on the free plan.');
if ($sixth['ok'] && $sixth['id'] !== null) {
    $createdIds[] = $sixth['id'];
}
check('free quota: 6th doc blocked', !$sixth['ok'],
    $sixth['ok'] ? '6th create succeeded on free plan' : '');

/* ------------------------------------------------------- SSRF guard */

foreach (['http://127.0.0.1/', 'http://localhost/'] as $url) {
    try {
        $fetched = ai_docs_fetch_url($url);
        $blocked = $rejected($fetched)
            || (is_array($fetched) && ($fetched['content'] ?? $fetched['body'] ?? '') === '');
        check("ai_docs_fetch_url rejects {$url}", $blocked,
            $blocked ? '' : 'returned content for a loopback URL');
    } catch (Throwable) {
        check("ai_docs_fetch_url rejects {$url}", true);
    }
}

/* ---------------------------------------------------- delete cleanup */

$deletedAll = true;
foreach ($createdIds as $docId) {
    try {
        $result = call_by_name($deleteFn, [
            'userId' => $userId, 'user_id' => $userId, 'uid' => $userId, 'owner_id' => $userId,
            'docId' => $docId, 'doc_id' => $docId, 'id' => $docId,
        ]);
        $deletedAll = normalise_result($result)['ok'] && $deletedAll;
    } catch (Throwable $e) {
        $deletedAll = false;
        echo "      delete {$docId}: {$e->getMessage()}\n";
    }
}
check('ai_docs delete removes created docs', $deletedAll && $createdIds !== [],
    $createdIds === [] ? 'nothing was created to delete' : '');

try {
    $after = api_retrieve($userId, 'zorblax /healx');
    check('retrieve no longer returns deleted doc',
        !str_contains(strtolower($after), $keyword),
        'zorblax chunk still retrieved after delete');
} catch (Throwable $e) {
    check('retrieve no longer returns deleted doc', false, $e->getMessage());
}

/* ------------------------------------------- optional HTTP end-to-end */

$baseUrl = trim((string) (getenv('TEST_BASE_URL') ?: ''));
if ($baseUrl === '') {
    echo "SKIP  HTTP section (set TEST_BASE_URL to enable)\n";
} elseif (!extension_loaded('curl')) {
    echo "SKIP  HTTP section (ext-curl not loaded)\n";
} else {
    $baseUrl   = rtrim($baseUrl, '/');
    $cookieJar = $tmpDir . '/cookies.txt';

    $http = static function (string $method, string $path, ?array $fields = null) use ($baseUrl, $cookieJar): array {
        $ch = curl_init($baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_COOKIEJAR      => $cookieJar,
            CURLOPT_COOKIEFILE     => $cookieJar,
            CURLOPT_TIMEOUT        => 120,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $fields ?? []);
        }
        $body   = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($ch);
        curl_close($ch);
        return [$status, $body, $error];
    };
    $csrfOf = static fn (string $html): string =>
        preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $m) ? $m[1] : '';

    $suffix   = bin2hex(random_bytes(4));
    $httpMail = "ai-docs-http-{$suffix}@example.com";
    $password = 'test-password-123';

    [, $registerPage] = $http('GET', '/register');
    [$status, $body]  = $http('POST', '/register', [
        '_csrf'            => $csrfOf($registerPage),
        'email'            => $httpMail,
        'username'         => 'aidocs_' . $suffix,
        'password'         => $password,
        'password_confirm' => $password,
    ]);
    if (str_contains($body, 'Create account') || $status >= 400) {
        // Registration may be closed/already done — fall back to login.
        [, $loginPage]   = $http('GET', '/login');
        [$status, $body] = $http('POST', '/login', [
            '_csrf'    => $csrfOf($loginPage),
            'email'    => $httpMail,
            'password' => $password,
        ]);
    }
    check('HTTP register/login', $status < 400 && !str_contains($body, 'name="password"'),
        "status={$status}");

    $uploadFile = $tmpDir . '/zorblax.md';
    file_put_contents($uploadFile, $content);
    [, $docsPage]    = $http('GET', '/ai-docs');
    [$status, $body] = $http('POST', '/ai-docs/upload', [
        '_csrf'  => $csrfOf($docsPage),
        'title'  => 'Zorblax API notes',
        'scope'  => 'user',
        'source' => 'upload',
        'doc'   => new CURLFile($uploadFile, 'text/markdown', 'zorblax.md'),
    ]);
    check('HTTP multipart doc upload', $status < 400, "status={$status}");

    [, $builderPage] = $http('GET', '/builder');
    [$status, $body] = $http('POST', '/builder', [
        '_csrf'  => $csrfOf($builderPage),
        'name'   => 'Zorblax heal test',
        'type'   => 'web-app',
        'prompt' => 'Build a page documenting the zorblax /healx command from my docs.',
    ]);
    check('HTTP generate log contains "Custom doc source"',
        str_contains($body, 'Custom doc source'),
        "status={$status}; marker not in response (check project log page)");
}

summary_and_exit();

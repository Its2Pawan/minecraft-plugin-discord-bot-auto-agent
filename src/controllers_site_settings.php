<?php
/**
 * Admin controllers: site settings + .env manager + connection tests.
 *
 * Routes expected (wire in src/app.php / routes):
 *   GET  /admin/settings               admin_site_settings()
 *   POST /admin/settings               admin_site_settings_save()
 *   GET  /admin/env                    admin_env()
 *   POST /admin/env                    admin_env_save()        fields env[KEY]
 *   POST /admin/env/test/{which}       admin_env_test($which)
 *        which: smtp|ai|gateways|db|storage|all
 *        (?format=json or Accept: application/json => JSON response)
 *   POST /admin/settings/cache-clear   admin_settings_cache_clear()
 *
 * Views expected:
 *   views/pages/admin/settings.php  data: $settings, $defaults, $currencies
 *   views/pages/admin/env.php       data: $env_rows, $test_results,
 *                                   $env_path, $env_exists
 *
 * All handlers are admin-only; POST handlers require CSRF (csrf_field()
 * in every form), matching controllers_admin.php.
 */

declare(strict_types=1);

// bootstrap.php auto-loads controllers_*.php but not site_settings.php.
require_once __DIR__ . '/site_settings.php';

/* ---------------------------------------------------------------- helpers */

function ss_admin_is_post(): bool
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
}

/** csrf_check() may die/redirect itself, or return false — handle both. */
function ss_admin_csrf_or_back(string $back): bool
{
    if (csrf_check() === false) {
        flash('Your session expired. Please try again.', 'error');
        redirect($back);
        return false;
    }
    return true;
}

function ss_admin_wants_json(): bool
{
    $format = $_GET['format'] ?? $_POST['format'] ?? '';
    if (is_string($format) && strtolower($format) === 'json') {
        return true;
    }
    return str_contains(
        strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')),
        'application/json'
    );
}

/* ------------------------------------------------------------ site settings */

/** GET /admin/settings */
function admin_site_settings()
{
    require_admin();

    return view('pages/admin/settings', [
        'title'      => 'Admin settings — Its2Pawan AI Builder',
        'settings'   => site_settings_all(),
        'defaults'   => site_settings_defaults(),
        'currencies' => site_settings_currencies(),
    ]);
}

/**
 * POST /admin/settings — save site settings.
 * Accepts fields either nested (settings[site_name], ...) or flat
 * (site_name, ...). Boolean checkboxes absent from the submission mean
 * "off", so all three toggles are always sent to the saver.
 */
function admin_site_settings_save()
{
    require_admin();

    if (!ss_admin_is_post()) {
        redirect('/admin/settings');
        return null;
    }
    if (!ss_admin_csrf_or_back('/admin/settings')) {
        return null;
    }

    $source = isset($_POST['settings']) && is_array($_POST['settings'])
        ? $_POST['settings']
        : $_POST;

    $input = [];
    foreach (array_keys(site_settings_defaults()) as $key) {
        if (array_key_exists($key, $source)) {
            $input[$key] = $source[$key];
        }
    }
    foreach (['maintenance_mode', 'registration_enabled', 'test_mode'] as $key) {
        if (!array_key_exists($key, $input)) {
            $input[$key] = '0'; // unchecked checkbox
        }
    }

    $result = site_settings_save($input);
    if (!$result['ok']) {
        flash((string) $result['error'], 'error');
        redirect('/admin/settings');
        return null;
    }

    flash('Site settings saved.', 'success');
    redirect('/admin/settings');
    return null;
}

/* -------------------------------------------------------------- env manager */

/** GET /admin/env — test results arrive via the session flash array. */
function admin_env()
{
    require_admin();

    $testResults = [];
    if (session_status() === PHP_SESSION_ACTIVE
        && isset($_SESSION['env_test_results'])
        && is_array($_SESSION['env_test_results'])) {
        $testResults = $_SESSION['env_test_results'];
        unset($_SESSION['env_test_results']); // flash: shown once
    }

    return view('pages/admin/env', [
        'title'        => 'Admin environment — Its2Pawan AI Builder',
        'env_rows'     => env_manager_parse(),
        'test_results' => $testResults,
        'env_path'     => env_manager_path(),
        'env_exists'   => is_file(env_manager_path()),
    ]);
}

/**
 * POST /admin/env — save env[KEY]=value fields.
 * Secret fields left blank keep their existing value; APP_KEY is blocked
 * by env_manager_save() with an explanatory error.
 */
function admin_env_save()
{
    require_admin();

    if (!ss_admin_is_post()) {
        redirect('/admin/env');
        return null;
    }
    if (!ss_admin_csrf_or_back('/admin/env')) {
        return null;
    }

    $updates = isset($_POST['env']) && is_array($_POST['env']) ? $_POST['env'] : [];
    if ($updates === []) {
        flash('No environment values were submitted.', 'error');
        redirect('/admin/env');
        return null;
    }

    $result = env_manager_save($updates);
    if (!$result['ok']) {
        flash((string) $result['error'], 'error');
        redirect('/admin/env');
        return null;
    }

    if ($result['changed'] === []) {
        flash('No changes: the submitted values already match .env '
            . '(blank secret fields keep their existing value).', 'info');
    } else {
        flash(
            'Environment updated: ' . implode(', ', $result['changed']) . '.'
            . ($result['backup'] !== null
                ? ' Backup saved as ' . $result['backup'] . '.'
                : ' A new .env file was created.')
            . ' Changes apply from the next request.',
            'success'
        );
    }
    redirect('/admin/env');
    return null;
}

/**
 * POST /admin/env/test/{which} — run one health test (or all).
 * Results are stored in $_SESSION['env_test_results'] for the env page;
 * JSON callers (?format=json or Accept: application/json) get them inline.
 */
function admin_env_test(string $which)
{
    require_admin();

    if (!ss_admin_is_post()) {
        redirect('/admin/env');
        return null;
    }
    if (!ss_admin_csrf_or_back('/admin/env')) {
        return null;
    }

    $which = strtolower(trim($which));
    if ($which === '' && isset($_POST['which']) && is_string($_POST['which'])) {
        $which = strtolower(trim($_POST['which']));
    }

    $results = match ($which) {
        'smtp'     => [site_test_smtp()],
        'ai'       => [site_test_ai()],
        'gateways' => site_test_gateways(),
        'db'       => [site_test_db()],
        'storage'  => [site_test_storage()],
        'all'      => site_test_all(),
        default    => null,
    };

    if ($results === null) {
        if (ss_admin_wants_json()) {
            json_response([
                'ok'    => false,
                'error' => 'Unknown test. Use smtp, ai, gateways, db, storage or all.',
            ], 422);
            return null;
        }
        flash('Unknown test. Use smtp, ai, gateways, db, storage or all.', 'error');
        redirect('/admin/env');
        return null;
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['env_test_results'] = $results;
    }

    $allOk = array_reduce(
        $results,
        static fn (bool $carry, array $row): bool => $carry && !empty($row['ok']),
        true
    );

    if (ss_admin_wants_json()) {
        json_response([
            'ok'      => $allOk,
            'which'   => $which,
            'results' => $results,
        ]);
        return null;
    }

    $passed = count(array_filter($results, static fn (array $row): bool => !empty($row['ok'])));
    flash(
        'Test results: ' . $passed . '/' . count($results) . ' passed. See details below.',
        $allOk ? 'success' : 'info'
    );
    redirect('/admin/env');
    return null;
}

/* ------------------------------------------------------------------- cache */

/**
 * POST /admin/settings/cache-clear — drop the site-settings cache (and
 * OPcache when available). Redirects back to the admin page it came from.
 */
function admin_settings_cache_clear()
{
    require_admin();

    if (!ss_admin_is_post()) {
        redirect('/admin/settings');
        return null;
    }
    if (!ss_admin_csrf_or_back('/admin/settings')) {
        return null;
    }

    site_settings_clear_cache();
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }

    if (ss_admin_wants_json()) {
        json_response(['ok' => true, 'message' => 'Settings cache cleared.']);
        return null;
    }

    flash('Settings cache cleared.', 'success');

    $back = '/admin/settings';
    $refererPath = parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_PATH);
    if (is_string($refererPath) && str_starts_with($refererPath, '/admin/')) {
        $back = $refererPath;
    }
    redirect($back);
    return null;
}

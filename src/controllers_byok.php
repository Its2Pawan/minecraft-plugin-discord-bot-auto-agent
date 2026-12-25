<?php
/**
 * Its2Pawan AI Builder — BYOK controllers (API keys settings + admin).
 *
 * Routes (registered by the router in src/app.php):
 *   GET  /settings/api-keys          page_api_keys()
 *   POST /settings/api-keys          api_key_save()     add / edit
 *   POST /settings/api-keys/delete   api_key_delete()
 *   POST /settings/api-keys/default  api_key_default()
 *   POST /settings/api-keys/test     api_key_test()     live key test
 *   GET  /admin/providers            admin_providers()
 *   POST /admin/providers            admin_providers_toggle()
 *
 * The admin providers page reuses views/pages/api-keys.php in admin mode
 * ($admin_mode = true) so BYOK ships as one view.
 *
 * Security: every POST is CSRF-checked (router + here), keys are stored
 * AES-256-GCM encrypted (src/byok.php), shown masked (last 4 only), and
 * never logged or flashed back.
 */

declare(strict_types=1);

// bootstrap.php only auto-loads controllers_*.php, so pull in the BYOK
// library explicitly (require_once — safe if bootstrap learns to load it).
require_once __DIR__ . '/providers_catalog.php';
require_once __DIR__ . '/byok.php';

/* ---------------------------------------------------------------- helpers */

function byok_input(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

function byok_back(string $message, string $type = 'info'): void
{
    flash($message, $type);
    redirect('/settings/api-keys');
}

/* ------------------------------------------------------------- user pages */

/** GET /settings/api-keys — saved keys (masked) + add form + catalog. */
function page_api_keys(): void
{
    $user = require_login();
    ensure_byok_tables();
    $uid = (int) $user['id'];

    $keys = list_user_api_keys($uid);
    $providers = providers_list(true);
    $config = get_user_ai_config($uid);
    $build = can_build($uid, $config !== null);

    $counts = providers_catalog_counts();

    view('pages/api-keys', seo(
        'API Keys (BYOK) — Its2Pawan AI Builder',
        'Bring your own AI provider API key — free tiers included — and build '
        . 'without site credits or daily limits. No paid plan needed.'
    ) + [
        'user'          => $user,
        'admin_mode'    => false,
        'keys'          => $keys,
        'providers'     => $providers,
        'counts'        => $counts,
        'plan'          => $build['plan'],
        'build'         => $build,
        'has_own_key'   => $config !== null,
        'default_key_id' => $config['key_id'] ?? null,
        'breadcrumbs'   => [
            ['label' => 'Dashboard', 'url' => '/dashboard'],
            ['label' => 'API Keys', 'url' => '/settings/api-keys'],
        ],
    ]);
}

/**
 * POST /settings/api-keys — add a key, or edit one when id is posted.
 * Fields: id?, provider_slug, api_key (required on add, blank = keep on
 * edit), base_url (blank = provider default), model, is_default?
 */
function api_key_save(): void
{
    $user = require_login();
    csrf_check();
    ensure_byok_tables();
    $uid = (int) $user['id'];

    if (!rate_limit('byok-save:' . $uid, 30, 3600)) {
        byok_back('Too many key changes in a short time. Please wait a bit.', 'error');
    }

    $id = (int) byok_input('id', '0');
    $slug = byok_input('provider_slug');
    $apiKey = byok_input('api_key');
    $baseUrl = rtrim(byok_input('base_url'), '/');
    $model = byok_input('model');
    $isDefault = byok_input('is_default') !== '';

    $provider = $slug !== '' ? provider_by_slug($slug) : null;
    if ($provider === null) {
        byok_back('Please choose a provider from the list.', 'error');
    }
    if ((int) ($provider['enabled'] ?? 1) === 0 && $id <= 0) {
        byok_back('That provider is currently disabled by the admin.', 'error');
    }

    if ($baseUrl === '') {
        $baseUrl = rtrim((string) ($provider['base_url'] ?? ''), '/');
    }
    if ($baseUrl === '') {
        byok_back($provider['name'] . ' needs a base URL — paste the one from '
            . 'your provider account/docs (see the note in the catalog below).', 'error');
    }
    $urlError = byok_validate_base_url($baseUrl);
    if ($urlError !== null) {
        byok_back($urlError, 'error');
    }
    if ($model === '') {
        $model = (string) (($provider['example_models'][0] ?? '') ?: '');
    }
    if ($model === '') {
        byok_back('Please enter the model id to use with this key '
            . '(copy it exactly from the provider site).', 'error');
    }
    if (strlen($model) > 200 || strlen($baseUrl) > 500) {
        byok_back('Model or base URL is too long.', 'error');
    }
    $localNoKey = in_array($slug, ['ollama', 'lm-studio', 'pollinations'], true);
    if ($id <= 0 && $apiKey === '' && !$localNoKey) {
        byok_back('Paste your API key to save it. It is stored encrypted and '
            . 'only the last 4 characters are ever shown.', 'error');
    }
    if ($id <= 0 && $apiKey === '' && $localNoKey) {
        $apiKey = 'local'; // placeholder — local/free endpoints need no key
    }

    try {
        save_user_api_key(
            $uid, $slug, $baseUrl, $model,
            $apiKey === '' ? null : $apiKey,
            $isDefault,
            $id > 0 ? $id : null
        );
    } catch (Throwable $ex) {
        byok_back($ex->getMessage(), 'error');
    }

    byok_back(
        ($id > 0 ? 'API key updated. ' : 'API key saved (encrypted). ')
        . 'Builds with your own key use no site credits and have no daily limit.',
        'success'
    );
}

/** POST /settings/api-keys/delete — fields: id */
function api_key_delete(): void
{
    $user = require_login();
    csrf_check();
    ensure_byok_tables();

    $id = (int) byok_input('id', '0');
    if ($id <= 0 || !delete_user_api_key((int) $user['id'], $id)) {
        byok_back('That API key was not found on your account.', 'error');
    }
    byok_back('API key deleted. The encrypted key is gone from the database.', 'success');
}

/** POST /settings/api-keys/default — fields: id */
function api_key_default(): void
{
    $user = require_login();
    csrf_check();
    ensure_byok_tables();

    $id = (int) byok_input('id', '0');
    if ($id <= 0 || !set_default_api_key((int) $user['id'], $id)) {
        byok_back('That API key was not found on your account.', 'error');
    }
    byok_back('Default API key updated — new builds will use this key.', 'success');
}

/**
 * POST /settings/api-keys/test — live-test a saved key (id) or an unsaved
 * provider/base/key/model combo from the add form. Result is flashed.
 */
function api_key_test(): void
{
    $user = require_login();
    csrf_check();
    ensure_byok_tables();
    $uid = (int) $user['id'];

    if (!rate_limit('byok-test:' . $uid, 20, 600)) {
        byok_back('Too many key tests in a short time. Please wait a few minutes.', 'error');
    }

    $id = (int) byok_input('id', '0');
    if ($id > 0) {
        $stmt = db()->prepare(
            'SELECT provider_slug, base_url, model, key_encrypted
             FROM user_api_keys WHERE id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$id, $uid]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            byok_back('That API key was not found on your account.', 'error');
        }
        $apiKey = decrypt_key((string) $row['key_encrypted']);
        if ($apiKey === null) {
            byok_back('This stored key could not be decrypted (APP_KEY may have '
                . 'changed). Delete it and add the key again.', 'error');
        }
        $result = test_provider_key(
            (string) $row['provider_slug'],
            (string) $row['base_url'],
            $apiKey,
            (string) $row['model']
        );
    } else {
        $slug = byok_input('provider_slug');
        $provider = $slug !== '' ? provider_by_slug($slug) : null;
        if ($provider === null) {
            byok_back('Please choose a provider to test.', 'error');
        }
        $result = test_provider_key(
            $provider,
            rtrim(byok_input('base_url'), '/'),
            byok_input('api_key'),
            byok_input('model')
        );
    }

    byok_back($result['message'], $result['ok'] ? 'success' : 'error');
}

/* ------------------------------------------------------------ admin pages */

/** GET /admin/providers — every provider, enable/disable toggles. */
function admin_providers(): void
{
    $user = require_admin();
    ensure_byok_tables();

    $providers = providers_list(false);
    $usage = [];
    try {
        $rows = db()->query(
            'SELECT provider_slug, COUNT(*) AS c FROM user_api_keys GROUP BY provider_slug'
        )->fetchAll();
        foreach ($rows as $row) {
            $usage[(string) $row['provider_slug']] = (int) $row['c'];
        }
    } catch (Throwable) {
        $usage = [];
    }
    foreach ($providers as &$provider) {
        $provider['saved_keys'] = $usage[(string) $provider['slug']] ?? 0;
    }
    unset($provider);

    view('pages/api-keys', seo(
        'Admin — AI Providers — Its2Pawan AI Builder',
        'Enable or disable BYOK AI providers.'
    ) + [
        'user'        => $user,
        'admin_mode'  => true,
        'keys'        => [],
        'providers'   => $providers,
        'counts'      => providers_catalog_counts(),
        'plan'        => 'admin',
        'build'       => null,
        'has_own_key' => false,
        'breadcrumbs' => [
            ['label' => 'Admin', 'url' => '/admin'],
            ['label' => 'AI Providers', 'url' => '/admin/providers'],
        ],
    ]);
}

/** POST /admin/providers — fields: slug (toggles enabled). */
function admin_providers_toggle(): void
{
    require_admin();
    csrf_check();
    ensure_byok_tables();

    $slug = byok_input('slug');
    $provider = $slug !== '' ? provider_by_slug($slug) : null;
    if ($provider === null) {
        flash('Provider not found.', 'error');
        redirect('/admin/providers');
    }
    $enabled = (int) ($provider['enabled'] ?? 1) === 1 ? 0 : 1;
    db()->prepare('UPDATE providers SET enabled = ? WHERE slug = ?')
        ->execute([$enabled, $slug]);

    flash(
        $provider['name'] . ' is now ' . ($enabled === 1 ? 'enabled' : 'disabled')
        . ' for BYOK.' . ($enabled === 0
            ? ' Saved keys for it stay stored but builds will skip it.'
            : ''),
        'success'
    );
    redirect('/admin/providers');
}

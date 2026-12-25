<?php
/**
 * Its2Pawan AI Builder — router.
 *
 * public/index.php loads src/bootstrap.php, then this file, then calls
 * app_dispatch(). Routes map method + path to controller functions defined
 * in src/controllers_*.php:
 *
 *   GET  /                                  page_home()
 *   GET  /features                          page_features()
 *   GET  /pricing                           page_pricing()
 *   GET  /about                             page_about()
 *   GET  /contact                           page_contact()
 *   POST /contact                           contact_submit()
 *   GET  /docs                              page_docs()
 *   GET  /docs/{slug}                       page_doc(slug)
 *   GET  /terms|/privacy|/refund|/cookies|/acceptable-use
 *                                           page_legal(slug)
 *   GET|POST /register                      auth_register()
 *   GET|POST /login                         auth_login()
 *   POST /logout                            auth_logout()
 *   GET|POST /forgot                        auth_forgot()
 *   GET|POST /reset/{token}                 auth_reset(token)
 *   GET  /dashboard                         page_dashboard()
 *   GET  /profile                           page_profile()
 *   POST /profile                           profile_update()
 *   GET  /credits                           page_credits()
 *   GET  /ai-docs                           page_ai_docs() (+ upload/paste/import-url, /{id} preview/toggle/delete/reindex)
 *   GET  /admin/ai-docs                     admin_ai_docs() (+ upload/paste/import-url, /{id} toggle/delete/reindex)
 *   GET  /builder                           builder_new()
 *   POST /builder                           builder_create()
 *   GET  /projects/{id}                     project_show(id)
 *   POST /projects/{id}/save                project_file_save(id)
 *   POST /projects/{id}/checkpoint          project_checkpoint(id)
 *   POST /projects/{id}/rollback/{cid}      project_rollback(id, cid)
 *   GET  /projects/{id}/zip                 project_zip(id)
 *   POST /projects/{id}/rename              project_rename(id)
 *   POST /projects/{id}/duplicate           project_duplicate(id)
 *   POST /projects/{id}/delete              project_delete(id)
 *   GET  /admin                             admin_dashboard()
 *   GET  /admin/users                       admin_users()
 *   POST /admin/credits                     admin_credits()
 *   GET  /admin/projects                    admin_projects()
 *   GET  /admin/messages                    admin_messages()
 *   GET  /admin/plans                       admin_plans()
 *   POST /admin/plans                       admin_plans_save()
 *   GET  /buy-credits                       page_buy_credits()
 *   POST /buy-credits                       buy_credits_submit()
 *   GET  /payments/return                   payment_return()
 *   POST /webhooks/{gateway}                webhook_{gateway}(gateway)
 *   GET  /admin/payments                    admin_payments()
 *   POST /admin/payments                    admin_payments_save()
 *   GET  /admin/settings                    admin_site_settings()
 *   POST /admin/settings                    admin_site_settings_save()
 *   POST /admin/settings/cache-clear        admin_settings_cache_clear()
 *   GET  /admin/env                         admin_env()
 *   POST /admin/env                         admin_env_save()
 *   POST /admin/env/test/{which}            admin_env_test(which)
 *                                           which = smtp|ai|gateways|db|storage|all
 *
 * Maintenance mode (Site Settings / MAINTENANCE_MODE): non-admins get a
 * 503 page for everything except /login, /admin*, /install, /api/health.
 *   GET  /sitemap.xml                       sitemap_xml()  (built-in fallback)
 *   GET  /robots.txt                        robots_txt()   (built-in fallback)
 *
 * Every POST request is CSRF-checked here before the controller runs
 * (form field _csrf via csrf_field(), or X-CSRF-Token header for fetch()),
 * except /webhooks/{gateway}, which is signature-verified by its handler.
 * Unknown paths render views/pages/errors/404.php, or a black inline 404.
 */

declare(strict_types=1);

/**
 * Dispatch the current request.
 *
 * Returns false only for an existing static file under public/ when running
 * on PHP's built-in server, so public/index.php can `return false` and let
 * the server stream the file itself. Returns true in every other case.
 */
function app_dispatch(): bool
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
    $path = '/' . trim(urldecode($path), '/');
    if ($path !== '/') {
        $path = rtrim($path, '/');
    }

    // Static assets (public/assets/...) on the built-in server.
    if (($method === 'GET' || $method === 'HEAD') && $path !== '/') {
        $static = app_static_file($path);
        if ($static !== null) {
            if (PHP_SAPI === 'cli-server') {
                return false; // let php -S serve it
            }
            app_serve_static($static, $method === 'HEAD');
            return true;
        }
    }

    // HEAD is answered like GET; the server strips the body.
    if ($method === 'HEAD') {
        $method = 'GET';
    }

    // Maintenance gate: admins keep full access so they can turn it off;
    // login/admin/install/health stay reachable for everyone else.
    if (app_maintenance_gate($path)) {
        return true;
    }

    if (PHP_SAPI !== 'cli') {
        if (function_exists('security_middleware')) { security_middleware(); }
        if (function_exists('log_page_view')) { log_page_view(); }
    }
    $routes = app_routes();
    $pathMatched = false;

    foreach ($routes as $route) {
        [$methods, $pattern, $handlers] = $route;
        if (!preg_match($pattern, $path, $matches)) {
            continue;
        }
        $pathMatched = true;
        if (!in_array($method, $methods, true)) {
            continue;
        }

        // All state-changing requests must carry a valid CSRF token, except
        // payment-gateway webhooks: those arrive server-to-server without a
        // session and are authenticated by signature inside the handler.
        if ($method === 'POST' && !str_starts_with($path, '/webhooks/')) {
            csrf_check(); // exits with 419 on failure
        }

        $params = array_slice($matches, 1);
        // Numeric route params (ids) are passed as ints.
        $params = array_map(
            static fn (string $value): int|string => ctype_digit($value) ? (int) $value : $value,
            $params
        );

        foreach ((array) $handlers as $handler) {
            // Dynamic handler names: 'webhook_*' + gateway slug param
            // becomes webhook_razorpay / webhook_stripe / ...
            if (str_contains($handler, '*')) {
                $suffix = preg_replace('/[^a-z0-9_]/', '_',
                    strtolower((string) ($params[0] ?? '')));
                $handler = str_replace('*', (string) $suffix, $handler);
            }
            if (function_exists($handler)) {
                $handler(...$params);
                return true;
            }
        }

        // Route exists but its controller has not been written yet.
        $missing = implode(' / ', (array) $handlers);
        throw new RuntimeException("Route {$method} {$path} has no controller: {$missing}()");
    }

    if ($pathMatched) {
        app_method_not_allowed();
        return true;
    }

    app_not_found();
    return true;
}

/** Alias kept for readability at the call site. */
function dispatch(): bool
{
    return app_dispatch();
}

/**
 * Route table: [methods, regex, handler name(s) — first existing wins].
 * Handler aliases let feature controllers use either naming style.
 */
function app_routes(): array
{
    return [
        // Public pages
        [['GET'], '#^/$#', 'page_home'],
        [['GET'], '#^/features$#', 'page_features'],
        [['GET'], '#^/pricing$#', 'page_pricing'],
        [['GET'], '#^/about$#', 'page_about'],
        [['GET'], '#^/contact$#', 'page_contact'],
        [['POST'], '#^/contact$#', 'contact_submit'],
        [['GET'], '#^/docs$#', 'page_docs'],
        [['GET'], '#^/docs/([a-z0-9][a-z0-9-]*)$#', 'page_doc'],

        // Custom AI docs (user + global reference docs for the builder)
        [['GET'], '#^/ai-docs$#', 'page_ai_docs'],
        [['POST'], '#^/ai-docs/upload$#', ['ai_docs_upload', 'ai_docs_upload_handle']],
        [['POST'], '#^/ai-docs/paste$#', ['ai_docs_paste', 'ai_docs_paste_handle']],
        [['POST'], '#^/ai-docs/import-url$#', ['ai_docs_import_url', 'ai_docs_import_url_handle']],
        [['GET'], '#^/ai-docs/(\d+)$#', 'ai_docs_preview'],
        [['POST'], '#^/ai-docs/(\d+)/toggle$#', ['ai_docs_toggle', 'ai_docs_toggle_handle']],
        [['POST'], '#^/ai-docs/(\d+)/delete$#', ['ai_docs_delete_handler', 'ai_docs_delete_handle']],
        [['POST'], '#^/ai-docs/(\d+)/reindex$#', ['ai_docs_reindex', 'ai_docs_reindex_handle']],
        [['GET'], '#^/admin/ai-docs$#', 'admin_ai_docs'],
        [['POST'], '#^/admin/ai-docs/upload$#', ['admin_ai_docs_upload', 'ai_docs_admin_upload']],
        [['POST'], '#^/admin/ai-docs/paste$#', ['admin_ai_docs_paste', 'ai_docs_admin_paste']],
        [['POST'], '#^/admin/ai-docs/import-url$#', ['admin_ai_docs_import_url', 'ai_docs_admin_import_url']],
        [['POST'], '#^/admin/ai-docs/(\d+)/toggle$#', ['admin_ai_docs_toggle', 'ai_docs_admin_toggle']],
        [['POST'], '#^/admin/ai-docs/(\d+)/delete$#', ['admin_ai_docs_delete', 'ai_docs_admin_delete']],
        [['POST'], '#^/admin/ai-docs/(\d+)/reindex$#', ['admin_ai_docs_reindex', 'ai_docs_admin_reindex']],
        [['GET'], '#^/(terms|privacy|refund|cookies|acceptable-use)$#', 'page_legal'],
        // Alias used by layout footer links: /legal/terms etc.
        [['GET'], '#^/legal/(terms|privacy|refund|cookies|acceptable-use)$#', 'page_legal'],

        // Auth
        [['GET', 'POST'], '#^/register$#', 'auth_register'],
        [['GET', 'POST'], '#^/login$#', 'auth_login'],
        [['POST'], '#^/logout$#', 'auth_logout'],
        [['GET', 'POST'], '#^/forgot$#', 'auth_forgot'],
        [['GET', 'POST'], '#^/forgot-password$#', 'auth_forgot'],
        [['GET', 'POST'], '#^/reset/([A-Za-z0-9_-]+)$#', 'auth_reset'],
        [['GET', 'POST'], '#^/reset-password/([A-Za-z0-9_-]+)$#', 'auth_reset'],

        // Account
        [['GET'], '#^/dashboard$#', 'page_dashboard'],
        [['GET'], '#^/profile$#', 'page_profile'],
        [['POST'], '#^/profile$#', 'profile_update'],
        [['GET'], '#^/credits$#', 'page_credits'],

        // Payments (currency INR by default; see .env.example gateways)
        [['GET'], '#^/buy-credits$#', 'page_buy_credits'],
        [['POST'], '#^/buy-credits$#', 'buy_credits_submit'],
        [['GET'], '#^/payments/return$#', 'payment_return'],
        // Handler name is built from the gateway slug: webhook_razorpay(),
        // webhook_stripe(), webhook_adyen(), webhook_famgateway(), ...
        [['POST'], '#^/webhooks/([a-z0-9][a-z0-9_-]*)$#',
            ['webhook_*', 'webhook_handle', 'payments_webhook']],

        // Builder + projects
        [['GET'], '#^/builder$#', 'builder_new'],
        [['POST'], '#^/builder$#', 'builder_create'],
        [['GET'], '#^/projects$#', ['project_index', 'page_projects', 'app_projects_redirect']],
        [['GET'], '#^/projects/(\d+)$#', ['project_show', 'page_project']],
        [['POST'], '#^/projects/(\d+)/save$#', ['project_file_save', 'project_save']],
        [['POST'], '#^/projects/(\d+)/checkpoint$#',
            ['project_checkpoint', 'project_checkpoint_create', 'checkpoint_create']],
        [['POST'], '#^/projects/(\d+)/rollback/(\d+)$#',
            ['project_rollback', 'checkpoint_rollback']],
        [['GET'], '#^/projects/(\d+)/zip$#', ['project_zip', 'project_download_zip']],
        [['POST'], '#^/projects/(\d+)/rename$#', 'project_rename'],
        [['POST'], '#^/projects/(\d+)/duplicate$#', 'project_duplicate'],
        [['POST'], '#^/projects/(\d+)/delete$#', 'project_delete'],

        // Admin
        [['GET'], '#^/admin$#', 'admin_dashboard'],
        [['GET'], '#^/admin/users$#', 'admin_users'],
        [['POST'], '#^/admin/credits$#', 'admin_credits'],
        [['GET'], '#^/admin/projects$#', 'admin_projects'],
        [['GET'], '#^/admin/messages$#', 'admin_messages'],
        [['GET'], '#^/admin/plans$#', 'admin_plans'],
        [['POST'], '#^/admin/plans$#', 'admin_plans_save'],
        [['GET'], '#^/admin/payments$#', 'admin_payments'],
        [['POST'], '#^/admin/payments$#', 'admin_payments_save'],
        // Site Settings + Env Manager (controllers_admin_settings.php)
        [['GET'], '#^/admin/settings$#', 'admin_site_settings'],
        [['POST'], '#^/admin/settings$#', 'admin_site_settings_save'],
        [['POST'], '#^/admin/settings/cache-clear$#', 'admin_settings_cache_clear'],
        [['GET'], '#^/admin/env$#', 'admin_env'],
        [['POST'], '#^/admin/env$#', 'admin_env_save'],
        [['POST'], '#^/admin/env/test/(smtp|ai|gateways|db|storage|all)$#', 'admin_env_test'],

        // Blog, tags, BYOK, security, traffic, install, OG, API
        [['GET'], '#^/blog$#', 'page_blog'],
        [['GET'], '#^/blog/([a-z0-9][a-z0-9-]*)$#', 'page_blog_post'],
        [['GET'], '#^/tags$#', 'page_tags'],
        [['GET'], '#^/tags/([a-z0-9][a-z0-9-]*)$#', 'page_tag'],
        [['GET'], '#^/legal$#', 'app_legal_index'],
        [['GET'], '#^/settings/api-keys$#', 'page_api_keys'],
        [['POST'], '#^/settings/api-keys$#', 'api_key_save'],
        [['POST'], '#^/settings/api-keys/delete$#', 'api_key_delete'],
        [['POST'], '#^/settings/api-keys/default$#', 'api_key_default'],
        [['POST'], '#^/settings/api-keys/test$#', 'api_key_test'],
        [['GET'], '#^/settings/security$#', 'page_security_activity'],
        [['GET'], '#^/admin/providers$#', 'admin_providers'],
        [['POST'], '#^/admin/providers$#', 'admin_providers_toggle'],
        [['GET', 'POST'], '#^/admin/security$#', 'admin_security'],
        [['GET'], '#^/admin/traffic$#', 'admin_traffic'],
        [['GET', 'POST'], '#^/admin/tags$#', 'admin_tags'],
        [['GET', 'POST'], '#^/admin/content$#', 'admin_content'],
        [['GET', 'POST'], '#^/install$#', 'install_handle'],
        [['GET'], '#^/builder/(\d+)$#', 'project_show'],
        [['GET'], '#^/og/([a-z0-9][a-z0-9-]*)\.svg$#', 'app_og_image'],
        [['GET'], '#^/api/health$#', 'app_api_health'],
        [['GET'], '#^/api/providers$#', 'app_api_providers'],

        // SEO files (controller wins, built-in fallback otherwise)
        [['GET'], '#^/sitemap\.xml$#', ['sitemap_xml', 'app_sitemap_xml']],
        [['GET'], '#^/robots\.txt$#', ['robots_txt', 'app_robots_txt']],
    ];
}

/* ------------------------------------------------------------- static files */

/**
 * Absolute path when $path is an existing file under public/, else null.
 * index.php itself is never treated as a static file.
 */
function app_static_file(string $path): ?string
{
    if ($path === '/index.php' || str_contains($path, '..')) {
        return null;
    }
    $publicDir = BASE_PATH . '/public';
    $candidate = $publicDir . $path;
    if (!is_file($candidate)) {
        return null;
    }
    $realPublic = realpath($publicDir);
    $realFile = realpath($candidate);
    if ($realPublic === false || $realFile === false) {
        return null;
    }
    if (!str_starts_with(str_replace('\\', '/', $realFile),
        rtrim(str_replace('\\', '/', $realPublic), '/') . '/')) {
        return null;
    }
    return $realFile;
}

/** Stream a static file (non built-in-server SAPIs, e.g. php-fpm fallback). */
function app_serve_static(string $file, bool $headOnly = false): void
{
    $types = [
        'css' => 'text/css', 'js' => 'text/javascript', 'mjs' => 'text/javascript',
        'json' => 'application/json', 'svg' => 'image/svg+xml',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
        'txt' => 'text/plain', 'xml' => 'application/xml',
    ];
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

    if (!headers_sent()) {
        header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
        header('Content-Length: ' . (string) filesize($file));
        header('Cache-Control: public, max-age=86400');
    }
    if (!$headOnly) {
        readfile($file);
    }
}

/* ------------------------------------------------------------------- errors */

function app_not_found(): void
{
    http_response_code(404);
    $viewFile = BASE_PATH . '/views/pages/errors/404.php';
    if (is_file($viewFile)) {
        view('pages/errors/404', ['title' => '404 — Page not found']);
        return;
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>404 — Page not found</title></head>'
        . '<body style="background:#050505;color:#f5f5f5;font-family:system-ui,sans-serif;'
        . 'display:grid;place-items:center;min-height:100vh;margin:0;text-align:center">'
        . '<main><h1 style="font-size:64px;margin:0">404</h1>'
        . '<p>This page does not exist.</p>'
        . '<p><a href="/" style="color:#fff">Back to home</a></p></main></body></html>';
}

function app_method_not_allowed(): void
{
    http_response_code(405);
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<title>405 — Method not allowed</title></head>'
        . '<body style="background:#050505;color:#f5f5f5;font-family:system-ui,sans-serif;'
        . 'display:grid;place-items:center;min-height:100vh;margin:0;text-align:center">'
        . '<main><h1>405</h1><p>That action is not allowed here.</p>'
        . '<p><a href="/" style="color:#fff">Back to home</a></p></main></body></html>';
}

/** Fallback for GET /projects when no project list controller exists. */
function app_projects_redirect(): void
{
    redirect('/dashboard');
}

/* ------------------------------------------------------- sitemap / robots */

/** Fallback sitemap when no controller defines sitemap_xml(). */
function app_sitemap_xml(): void
{
    $base = rtrim((string) env('APP_URL', ''), '/');
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }

    $paths = [
        '/', '/features', '/pricing', '/about', '/contact', '/docs',
        '/terms', '/privacy', '/refund', '/cookies', '/acceptable-use',
        '/register', '/login',
    ];

    // Include DB-backed docs pages when available.
    try {
        $slugs = db()->query('SELECT slug FROM docs ORDER BY slug')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($slugs as $slug) {
            $paths[] = '/docs/' . $slug;
        }
    } catch (Throwable) {
        // Docs table not ready yet; static paths above still ship.
    }

    if (!headers_sent()) {
        header('Content-Type: application/xml; charset=UTF-8');
    }
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($paths as $path) {
        echo '  <url><loc>' . e($base . $path) . '</loc></url>' . "\n";
    }
    echo '</urlset>' . "\n";
}

/** Fallback robots.txt when no controller defines robots_txt(). */
function app_robots_txt(): void
{
    $base = rtrim((string) env('APP_URL', ''), '/');
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=UTF-8');
    }
    echo "User-agent: *\n";
    echo "Allow: /\n";
    echo "Disallow: /admin\n";
    echo "Disallow: /dashboard\n";
    echo "Disallow: /profile\n";
    echo "Disallow: /credits\n";
    echo "Disallow: /builder\n";
    echo "Disallow: /ai-docs\n";
    echo "Disallow: /projects/\n";
    if ($base !== '') {
        echo 'Sitemap: ' . $base . "/sitemap.xml\n";
    }
}


/* ---------------------------------------------------------- maintenance */

/**
 * Maintenance mode gate. Returns true when the 503 page was rendered.
 * Enabled via maintenance_enabled() (Site Settings) or MAINTENANCE_MODE
 * env. Admins bypass entirely; /login, /admin*, /install and /api/health
 * stay reachable so the site can be recovered. Static assets are served
 * before this runs, so the login page keeps its CSS/JS.
 */
function app_maintenance_gate(string $path): bool
{
    $enabled = function_exists('resolved_maintenance_mode')
        ? resolved_maintenance_mode()
        : (function_exists('maintenance_enabled') && maintenance_enabled());
    if (!$enabled) {
        return false;
    }
    if ($path === '/login' || $path === '/install' || $path === '/api/health'
        || $path === '/admin' || str_starts_with($path, '/admin/')) {
        return false;
    }
    if (function_exists('is_admin') && is_admin()) {
        return false;
    }

    $siteName = function_exists('resolved_site_name')
        ? resolved_site_name()
        : 'Minecraft Plugin + Discord Bot Dev Auto Agent';
    $announcement = '';
    $support = '';
    if (function_exists('site_setting')) {
        foreach (['announcement_bar', 'announcement', 'maintenance_message', 'announcement_text'] as $key) {
            try {
                $value = trim((string) (site_setting($key, '') ?? ''));
            } catch (Throwable) {
                $value = '';
            }
            if ($value !== '') {
                $announcement = $value;
                break;
            }
        }
        foreach (['support_email', 'support'] as $key) {
            try {
                $value = trim((string) (site_setting($key, '') ?? ''));
            } catch (Throwable) {
                $value = '';
            }
            if ($value !== '') {
                $support = $value;
                break;
            }
        }
    }
    if ($announcement === '') {
        $announcement = 'We are doing a bit of maintenance and will be back shortly. Thanks for your patience.';
    }
    if ($support === '') {
        $support = (string) env('SUPPORT_EMAIL', 'support@rozhost.in');
    }

    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/html; charset=UTF-8');
        header('Retry-After: 3600');
        header('Cache-Control: no-store');
    }
    $esc = static fn (string $v): string => function_exists('e')
        ? e($v)
        : htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $supportHtml = $support !== ''
        ? '<p>Need help? Contact <a href="mailto:' . $esc($support) . '" style="color:#fff">'
            . $esc($support) . '</a>.</p>'
        : '';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>' . $esc($siteName) . ' — Maintenance</title></head>'
        . '<body style="background:#050505;color:#f5f5f5;font-family:system-ui,sans-serif;'
        . 'display:grid;place-items:center;min-height:100vh;margin:0;padding:24px;text-align:center">'
        . '<main><p style="letter-spacing:.2em;text-transform:uppercase;opacity:.6">'
        . $esc($siteName) . '</p>'
        . '<h1 style="font-size:48px;margin:.2em 0">503 — Maintenance</h1>'
        . '<p>' . $esc($announcement) . '</p>'
        . $supportHtml
        . '<p><a href="/login" style="color:#fff">Admin login</a></p>'
        . '</main></body></html>';
    return true;
}

function app_legal_index(): void { page_legal('terms'); }
function app_og_image(string $page): void { if (function_exists('og_image_response')) { og_image_response($page); } }
function app_api_health(): void {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'app' => function_exists('resolved_site_name') ? resolved_site_name() : 'Minecraft Plugin + Discord Bot Dev Auto Agent', 'mode' => function_exists('ai_mode') ? ai_mode() : 'local-template', 'currency' => env('CURRENCY', 'INR'), 'maintenance' => function_exists('resolved_maintenance_mode') ? resolved_maintenance_mode() : false, 'test_mode' => function_exists('resolved_test_mode') ? resolved_test_mode() : false]);
}
function app_api_providers(): void {
    header('Content-Type: application/json');
    $counts = function_exists('providers_catalog_counts') ? providers_catalog_counts() : [];
    echo json_encode(['ok' => true, 'counts' => $counts]);
}

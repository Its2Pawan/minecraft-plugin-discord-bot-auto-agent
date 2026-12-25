<?php
declare(strict_types=1);

/**
 * Public pages controller — Its2Pawan AI Builder.
 * Helpers from core: e(), csrf_field(), flash(), current_user(), view(), db(), env(), redirect(), markdown_to_html()
 */

function public_base_url(): string
{
    $url = '';
    if (function_exists('env')) {
        $url = (string) (env('APP_URL', '') ?? '');
    }
    if ($url === '' && !empty($_SERVER['HTTP_HOST'])) {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $url = $scheme . '://' . $_SERVER['HTTP_HOST'];
    }
    return rtrim($url, '/');
}

function public_plans(): array
{
    try {
        $pdo = db();
        $rows = null;
        foreach ([
            "SELECT * FROM plans ORDER BY sort ASC, id ASC",
            "SELECT * FROM plans WHERE is_active = 1 ORDER BY sort_order ASC, id ASC",
            "SELECT * FROM plans ORDER BY id ASC",
        ] as $sql) {
            try {
                $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
                break;
            } catch (Throwable $ex) {
                $rows = null;
            }
        }
        if (!is_array($rows)) {
            return [];
        }
        $plans = [];
        foreach ($rows as $r) {
            $features = $r['features'] ?? ($r['features_json'] ?? []);
            if (is_string($features)) {
                $decoded = json_decode($features, true);
                $features = is_array($decoded) ? $decoded : array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $features))));
            }
            $price = $r['price_inr'] ?? ($r['price'] ?? ($r['amount'] ?? null));
            $plans[] = [
                'id' => $r['id'] ?? null,
                'name' => (string) ($r['name'] ?? 'Plan'),
                'slug' => (string) ($r['slug'] ?? ''),
                'description' => (string) ($r['description'] ?? ''),
                'price_inr' => $price !== null ? (float) $price : null,
                'credits' => isset($r['credits']) ? (int) $r['credits'] : (isset($r['credit_amount']) ? (int) $r['credit_amount'] : null),
                'billing_period' => (string) ($r['billing_period'] ?? ($r['period'] ?? '')),
                'features' => is_array($features) ? array_map('strval', $features) : [],
                'is_popular' => !empty($r['is_popular']) || !empty($r['popular']),
            ];
        }
        return $plans;
    } catch (Throwable $ex) {
        return [];
    }
}

function public_docs_dir(): string
{
    return dirname(__DIR__) . '/content/docs';
}

/** @return array<int,array{slug:string,title:string,description:string,file:string}> */
function public_docs_list(): array
{
    $meta = [
        'getting-started' => ['Getting Started', 'Create your account, describe your first project, review the plan checkpoint and download a working build.'],
        'paper-plugin-guide' => ['Paper Plugin Guide', 'How to prompt, generate, configure and test a Minecraft Paper plugin end to end.'],
        'discord-bot-guide' => ['Discord Bot Guide', 'Build a Discord bot with slash commands, safe token handling and a clean project layout.'],
        'credits-and-plans' => ['Credits and Plans', 'How credits are spent, how manual top-ups work, and how to pick the right plan.'],
    ];
    $docs = [];
    foreach ($meta as $slug => [$title, $desc]) {
        $file = public_docs_dir() . '/' . $slug . '.md';
        if (is_file($file)) {
            // Prefer the first H1 in the file as the title when present.
            $head = (string) @file_get_contents($file, false, null, 0, 2048);
            if (preg_match('/^#\s+(.+)$/m', $head, $m)) {
                $title = trim($m[1]);
            }
            $docs[] = ['slug' => $slug, 'title' => $title, 'description' => $desc, 'file' => $file];
        }
    }
    // Include any extra markdown files dropped into content/docs.
    foreach (glob(public_docs_dir() . '/*.md') ?: [] as $file) {
        $slug = basename($file, '.md');
        if (!isset($meta[$slug]) && preg_match('/^[a-z0-9-]+$/', $slug)) {
            $head = (string) @file_get_contents($file, false, null, 0, 2048);
            $title = preg_match('/^#\s+(.+)$/m', $head, $m) ? trim($m[1]) : ucwords(str_replace('-', ' ', $slug));
            $docs[] = ['slug' => $slug, 'title' => $title, 'description' => '', 'file' => $file];
        }
    }
    return $docs;
}

function public_render(string $view, array $data, string $title, string $meta, array $breadcrumbs): void
{
    $data['title'] = $title;
    $data['meta_description'] = $meta;
    $data['breadcrumbs'] = $breadcrumbs;
    view($view, $data);
}

function page_home(): void
{
    public_render('pages/home', ['plans' => public_plans()],
        'Its2Pawan AI Builder — Describe it. Build it. Ship it.',
        'Its2Pawan AI Builder turns a plain-language prompt into a real project — Paper plugins, Discord bots, websites, APIs and tools — with plan checkpoints and an auto-fix loop.',
        [['label' => 'Home', 'url' => null]]);
}

function page_features(): void
{
    public_render('pages/features', [],
        'Features — Its2Pawan AI Builder',
        'Plan checkpoints, multi-file generation, auto-fix loop, project downloads and credit-based usage for Paper plugins, Discord bots, websites, APIs and tools.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'Features', 'url' => null]]);
}

function page_pricing(): void
{
    public_render('pages/pricing', ['plans' => public_plans()],
        'Pricing — Its2Pawan AI Builder',
        'Simple credit-based plans for Its2Pawan AI Builder. Credits are added manually after payment confirmation — no hidden charges, no auto-renewal.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'Pricing', 'url' => null]]);
}

function page_about(): void
{
    public_render('pages/about', [],
        'About — Its2Pawan AI Builder',
        'Its2Pawan AI Builder is built by Pawan Kumar, a developer from Delhi behind RozHost, the Noor Discord music bot and open-source Minecraft plugins.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'About', 'url' => null]]);
}

function page_contact(): void
{
    public_render('pages/contact', [],
        'Contact — Its2Pawan AI Builder',
        'Questions about plans, credits or a project build? Contact Its2Pawan AI Builder support at support@rozhost.in or use the contact form.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'Contact', 'url' => null]]);
}

function contact_submit(): void
{
    // CSRF: accept the common field/session names core may use.
    $csrfOk = true;
    if (function_exists('csrf_check')) {
        $csrfOk = csrf_check() !== false;
    } else {
        $sent = (string) ($_POST['_csrf'] ?? ($_POST['csrf_token'] ?? ($_POST['_token'] ?? '')));
        $known = (string) ($_SESSION['csrf_token'] ?? ($_SESSION['_csrf'] ?? ($_SESSION['_token'] ?? '')));
        $csrfOk = $known === '' || ($sent !== '' && hash_equals($known, $sent));
    }
    if (!$csrfOk) {
        flash('Your session expired. Please reload the page and try again.', 'error');
        redirect('/contact');
        return;
    }

    $name = trim((string) ($_POST['name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $subject = trim((string) ($_POST['subject'] ?? ''));
    $message = trim((string) ($_POST['message'] ?? ''));

    $errors = [];
    if ($name === '' || mb_strlen($name) > 120) {
        $errors[] = 'Please enter your name (up to 120 characters).';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (mb_strlen($subject) > 190) {
        $errors[] = 'Subject is too long (190 characters max).';
    }
    if (mb_strlen($message) < 10 || mb_strlen($message) > 5000) {
        $errors[] = 'Message must be between 10 and 5000 characters.';
    }
    if ($errors) {
        flash(implode(' ', $errors), 'error');
        redirect('/contact');
        return;
    }

    try {
        $stmt = db()->prepare(
            'INSERT INTO contact_messages (name, email, subject, message) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$name, $email, $subject, $message]);
        flash('Message received. We usually reply within 1–2 working days at ' . $email . '.', 'success');
    } catch (Throwable $ex) {
        flash('We could not save your message right now. Please email support@rozhost.in instead.', 'error');
    }
    redirect('/contact');
}

function page_docs(): void
{
    public_render('pages/docs', ['docs' => public_docs_list()],
        'Documentation — Its2Pawan AI Builder',
        'Guides for Its2Pawan AI Builder: getting started, Paper plugin builds, Discord bot builds, and how credits and plans work.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'Docs', 'url' => null]]);
}

function page_doc(string $slug): void
{
    $docs = public_docs_list();
    $doc = null;
    foreach ($docs as $d) {
        if ($d['slug'] === $slug) {
            $doc = $d;
            break;
        }
    }
    if ($doc === null || !preg_match('/^[a-z0-9-]+$/', $slug)) {
        http_response_code(404);
        public_render('pages/errors/404', [],
            'Page not found — Its2Pawan AI Builder',
            'The page you are looking for does not exist.',
            [['label' => 'Home', 'url' => '/'], ['label' => 'Docs', 'url' => '/docs'], ['label' => 'Not found', 'url' => null]]);
        return;
    }
    $markdown = (string) file_get_contents($doc['file']);
    $html = function_exists('markdown_to_html') ? markdown_to_html($markdown) : '<pre>' . e($markdown) . '</pre>';
    public_render('pages/doc', ['doc' => $doc, 'docs' => $docs, 'html' => $html],
        $doc['title'] . ' — Its2Pawan AI Builder Docs',
        $doc['description'] !== '' ? $doc['description'] : $doc['title'] . ' guide for Its2Pawan AI Builder.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'Docs', 'url' => '/docs'], ['label' => $doc['title'], 'url' => null]]);
}

function page_legal(string $slug): void
{
    $pages = [
        'terms' => ['Terms of Service', 'The terms that govern your use of Its2Pawan AI Builder, including AI-generated code ownership and credits.'],
        'privacy' => ['Privacy Policy', 'What data Its2Pawan AI Builder collects, why, and how it is handled.'],
        'refund' => ['Refund Policy', 'How refunds for credits and plans are reviewed at Its2Pawan AI Builder.'],
        'cookies' => ['Cookie Policy', 'The cookies Its2Pawan AI Builder uses and how to control them.'],
        'acceptable-use' => ['Acceptable Use Policy', 'What you may and may not build or do with Its2Pawan AI Builder.'],
    ];
    if (!isset($pages[$slug])) {
        http_response_code(404);
        public_render('pages/errors/404', [],
            'Page not found — Its2Pawan AI Builder',
            'The page you are looking for does not exist.',
            [['label' => 'Home', 'url' => '/'], ['label' => 'Not found', 'url' => null]]);
        return;
    }
    [$title, $meta] = $pages[$slug];
    public_render('pages/legal/' . $slug, [],
        $title . ' — Its2Pawan AI Builder', $meta,
        [['label' => 'Home', 'url' => '/'], ['label' => $title, 'url' => null]]);
}

function sitemap_xml(): void
{
    $base = public_base_url();
    $paths = ['/', '/features', '/pricing', '/docs', '/about', '/contact',
        '/legal/terms', '/legal/privacy', '/legal/refund', '/legal/cookies', '/legal/acceptable-use'];
    foreach (public_docs_list() as $d) {
        $paths[] = '/docs/' . $d['slug'];
    }
    $paths[] = '/blog'; $paths[] = '/tags';
    foreach (glob(BASE_PATH . '/content/blog/*.md') ?: [] as $f) { $paths[] = '/blog/' . basename($f, '.md'); }
    if (function_exists('all_tags_with_counts')) { try { foreach (all_tags_with_counts() as $t) { $paths[] = '/tags/' . $t['slug']; } } catch (Throwable) {} }
    header('Content-Type: application/xml; charset=UTF-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($paths as $p) {
        echo '  <url><loc>' . e($base . $p) . '</loc></url>' . "\n";
    }
    echo '</urlset>' . "\n";
}

function robots_txt(): void
{
    header('Content-Type: text/plain; charset=UTF-8');
    echo "User-agent: *\n";
    echo "Allow: /\n";
    echo "Disallow: /dashboard\nDisallow: /ai-docs\nDisallow: /admin\nDisallow: /login\nDisallow: /register\n";
    $base = public_base_url();
    if ($base !== '') {
        echo 'Sitemap: ' . $base . "/sitemap.xml\n";
    }
}

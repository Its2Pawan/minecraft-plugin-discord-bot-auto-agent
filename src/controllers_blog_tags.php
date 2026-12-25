<?php
/**
 * Blog + tags controllers — Its2Pawan AI Builder.
 *
 * Routes (registered by the parent in src/app.php):
 *   GET       /blog            page_blog()
 *   GET       /blog/{slug}     page_blog_post(slug)
 *   GET       /tags            page_tags()
 *   GET       /tags/{slug}     page_tag(slug)
 *   GET|POST  /admin/tags      admin_tags()      create / update / delete
 *   GET|POST  /admin/content   admin_content()   docs + blog tag assignment
 *
 * Blog posts are Markdown files in content/blog/*.md with simple
 * front-matter (title / description / tags / date), parsed by
 * blog_parse_front_matter() — no YAML library needed:
 *
 *   ---
 *   title: My post
 *   description: One-line summary for cards and SEO.
 *   tags: ai, paper-plugin, minecraft
 *   date: 2026-12-25
 *   ---
 *
 * Tags live in the database (created defensively by ensure_tags_tables(),
 * so this file works even before database/schema.sql knows about them):
 *   tags(id, slug UNIQUE, name, created_at)
 *   project_tags(project_id, tag_id)   PRIMARY KEY(project_id, tag_id)
 *   doc_tags(doc_slug, tag_id)         PRIMARY KEY(doc_slug, tag_id)
 *   blog_tags(blog_slug, tag_id)       PRIMARY KEY(blog_slug, tag_id)
 *
 * A blog post shows its database tags when an admin has assigned any
 * (blog_tags rows exist); until then its front-matter tags are shown.
 * That keeps a fresh install useful and lets /admin/content take over.
 *
 * Helpers used: e(), csrf_field(), csrf_check(), flash(), redirect(),
 * current_user(), require_admin(), view(), db(), env(), markdown_to_html(),
 * seo() when available.
 */

declare(strict_types=1);

/* ------------------------------------------------------------------- tags */

/** Seed tags: slug => display name. Created once, never overwritten. */
function tags_seed(): array
{
    return [
        'minecraft'        => 'Minecraft',
        'paper-plugin'     => 'Paper Plugin',
        'discord-bot'      => 'Discord Bot',
        'ai'               => 'AI',
        'byok'             => 'BYOK',
        'php'              => 'PHP',
        'web-app'          => 'Web App',
        'chrome-extension' => 'Chrome Extension',
        'hosting'          => 'Hosting',
        'credits'          => 'Credits',
    ];
}

/**
 * Create the tag tables + indexes if missing and seed the default tags.
 * Defensive and idempotent: safe to call on every request (runs once per
 * request thanks to the static flag). Returns true when the tables are
 * usable, false when the database is unavailable (callers then degrade
 * to empty tag lists instead of crashing the page).
 */
function ensure_tags_tables(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $pdo = db();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS tags (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                slug       TEXT NOT NULL UNIQUE,
                name       TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )"
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS project_tags (
                project_id INTEGER NOT NULL,
                tag_id     INTEGER NOT NULL REFERENCES tags (id) ON DELETE CASCADE,
                PRIMARY KEY (project_id, tag_id)
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS doc_tags (
                doc_slug TEXT NOT NULL,
                tag_id   INTEGER NOT NULL REFERENCES tags (id) ON DELETE CASCADE,
                PRIMARY KEY (doc_slug, tag_id)
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS blog_tags (
                blog_slug TEXT NOT NULL,
                tag_id    INTEGER NOT NULL REFERENCES tags (id) ON DELETE CASCADE,
                PRIMARY KEY (blog_slug, tag_id)
            )'
        );
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_tags_slug ON tags (slug)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_project_tags_tag_id ON project_tags (tag_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_doc_tags_tag_id ON doc_tags (tag_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_blog_tags_tag_id ON blog_tags (tag_id)');

        $seed = $pdo->prepare('INSERT OR IGNORE INTO tags (slug, name) VALUES (?, ?)');
        foreach (tags_seed() as $slug => $name) {
            $seed->execute([$slug, $name]);
        }

        $ready = true;
    } catch (Throwable $ex) {
        error_log('[tags] ensure_tags_tables failed: ' . $ex->getMessage());
        $ready = false;
    }

    return $ready;
}

/** "Paper Plugin!" -> "paper-plugin". Empty string when nothing usable. */
function tag_slugify(string $name): string
{
    $slug = trim($name);
    if (function_exists('iconv')) {
        $transliterated = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $slug);
        if (is_string($transliterated) && $transliterated !== '') {
            $slug = $transliterated;
        }
    }
    $slug = strtolower($slug);
    $slug = str_replace('&', ' and ', $slug);
    $slug = (string) preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim($slug, '-');
    if (strlen($slug) > 64) {
        $slug = rtrim(substr($slug, 0, 64), '-');
    }
    return $slug;
}

/** Display name for a slug when no better name is known: "paper-plugin" -> "Paper Plugin". */
function tag_name_from_slug(string $slug): string
{
    $known = tags_seed();
    if (isset($known[$slug])) {
        return $known[$slug];
    }
    return ucwords(str_replace('-', ' ', $slug));
}

/**
 * Pivot table + key column for a taggable type.
 * Accepts project|projects, doc|docs, blog|blogs|post|posts.
 *
 * @return array{0:string,1:string}|null [table, key column]
 */
function tags_pivot(string $type): ?array
{
    return match (strtolower(trim($type))) {
        'project', 'projects'          => ['project_tags', 'project_id'],
        'doc', 'docs'                  => ['doc_tags', 'doc_slug'],
        'blog', 'blogs', 'post', 'posts' => ['blog_tags', 'blog_slug'],
        default                        => null,
    };
}

/** Normalise a pivot key: int for projects, slug string for docs/blog. */
function tags_normalise_key(string $type, int|string $key): int|string|null
{
    $pivot = tags_pivot($type);
    if ($pivot === null) {
        return null;
    }
    if ($pivot[0] === 'project_tags') {
        $id = (int) $key;
        return $id > 0 ? $id : null;
    }
    $slug = strtolower(trim((string) $key));
    return preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) === 1 ? $slug : null;
}

/**
 * Normalise tag input (array of names, or one comma-separated string)
 * into a deduped list of ['slug' => ..., 'name' => ...], max 20 tags.
 */
function tags_normalise_names(array|string $tagNames): array
{
    if (is_string($tagNames)) {
        $tagNames = preg_split('/[,\n]+/', $tagNames) ?: [];
    }
    $out = [];
    foreach ($tagNames as $raw) {
        if (!is_string($raw) && !is_numeric($raw)) {
            continue;
        }
        $name = trim((string) $raw);
        $name = trim($name, " \t\n\r\0\x0B#[]\"'");
        if ($name === '') {
            continue;
        }
        $slug = tag_slugify($name);
        if ($slug === '' || isset($out[$slug])) {
            continue;
        }
        // Keep the human name the caller gave, unless it was just a slug.
        $display = ($name === $slug) ? tag_name_from_slug($slug) : mb_substr($name, 0, 80);
        $out[$slug] = ['slug' => $slug, 'name' => $display];
        if (count($out) >= 20) {
            break;
        }
    }
    return array_values($out);
}

/** Find a tag by slug, creating it when missing. Null on DB failure. */
function tag_find_or_create(string $name, ?string $slug = null): ?array
{
    if (!ensure_tags_tables()) {
        return null;
    }
    $slug = $slug !== null && $slug !== '' ? tag_slugify($slug) : tag_slugify($name);
    if ($slug === '') {
        return null;
    }
    $display = trim($name) !== '' && trim($name) !== $slug
        ? mb_substr(trim($name), 0, 80)
        : tag_name_from_slug($slug);

    try {
        $pdo = db();
        $insert = $pdo->prepare('INSERT OR IGNORE INTO tags (slug, name) VALUES (?, ?)');
        $insert->execute([$slug, $display]);
        $stmt = $pdo->prepare('SELECT id, slug, name, created_at FROM tags WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    } catch (Throwable $ex) {
        error_log('[tags] tag_find_or_create failed: ' . $ex->getMessage());
        return null;
    }
}

/** One tag row by slug, or null. Does not create anything. */
function tag_by_slug(string $slug): ?array
{
    $slug = tag_slugify($slug);
    if ($slug === '' || !ensure_tags_tables()) {
        return null;
    }
    try {
        $stmt = db()->prepare('SELECT id, slug, name, created_at FROM tags WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    } catch (Throwable) {
        return null;
    }
}

/** Tags attached to one project/doc/blog entry, ordered by name. */
function tags_for(string $type, int|string $key): array
{
    $pivot = tags_pivot($type);
    $normalised = tags_normalise_key($type, $key);
    if ($pivot === null || $normalised === null || !ensure_tags_tables()) {
        return [];
    }
    [$table, $column] = $pivot;
    try {
        $stmt = db()->prepare(
            "SELECT t.id, t.slug, t.name, t.created_at
             FROM {$table} AS p
             JOIN tags AS t ON t.id = p.tag_id
             WHERE p.{$column} = ?
             ORDER BY t.name COLLATE NOCASE ASC"
        );
        $stmt->execute([$normalised]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable) {
        return [];
    }
}

function tags_for_project(int $projectId): array
{
    return tags_for('project', $projectId);
}

function tags_for_doc(string $docSlug): array
{
    return tags_for('doc', $docSlug);
}

function tags_for_blog(string $blogSlug): array
{
    return tags_for('blog', $blogSlug);
}

/**
 * Attach tags to a project/doc/blog entry, creating tags that do not
 * exist yet. Additive: existing tags are kept (see sync_tags() to
 * replace the whole set). Returns the entry's full tag list afterwards.
 *
 *   attach_tags('project', 42, ['Minecraft', 'paper-plugin']);
 *   attach_tags('blog', 'my-post', 'ai, byok');
 */
function attach_tags(string $type, int|string $key, array|string $tagNames): array
{
    $pivot = tags_pivot($type);
    $normalised = tags_normalise_key($type, $key);
    if ($pivot === null || $normalised === null || !ensure_tags_tables()) {
        return [];
    }
    [$table, $column] = $pivot;

    try {
        $insert = db()->prepare(
            "INSERT OR IGNORE INTO {$table} ({$column}, tag_id) VALUES (?, ?)"
        );
        foreach (tags_normalise_names($tagNames) as $tag) {
            $row = tag_find_or_create($tag['name'], $tag['slug']);
            if ($row !== null) {
                $insert->execute([$normalised, (int) $row['id']]);
            }
        }
    } catch (Throwable $ex) {
        error_log('[tags] attach_tags failed: ' . $ex->getMessage());
    }

    return tags_for($type, $key);
}

/**
 * Replace an entry's tags with exactly $tagNames (empty array clears
 * them). Used by the admin assign forms. Returns the new tag list.
 */
function sync_tags(string $type, int|string $key, array|string $tagNames): array
{
    $pivot = tags_pivot($type);
    $normalised = tags_normalise_key($type, $key);
    if ($pivot === null || $normalised === null || !ensure_tags_tables()) {
        return [];
    }
    [$table, $column] = $pivot;

    try {
        $pdo = db();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $delete = $pdo->prepare("DELETE FROM {$table} WHERE {$column} = ?");
            $delete->execute([$normalised]);
            $insert = $pdo->prepare(
                "INSERT OR IGNORE INTO {$table} ({$column}, tag_id) VALUES (?, ?)"
            );
            foreach (tags_normalise_names($tagNames) as $tag) {
                $row = tag_find_or_create($tag['name'], $tag['slug']);
                if ($row !== null) {
                    $insert->execute([$normalised, (int) $row['id']]);
                }
            }
            if ($ownTransaction) {
                $pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
    } catch (Throwable $ex) {
        error_log('[tags] sync_tags failed: ' . $ex->getMessage());
    }

    return tags_for($type, $key);
}

/**
 * Every tag with usage counts:
 * [id, slug, name, created_at, project_count, doc_count, blog_count,
 *  total_count], busiest first, then A-Z.
 */
function all_tags_with_counts(): array
{
    if (!ensure_tags_tables()) {
        return [];
    }
    try {
        $rows = db()->query(
            'SELECT t.id, t.slug, t.name, t.created_at,
                    (SELECT COUNT(*) FROM project_tags pt WHERE pt.tag_id = t.id) AS project_count,
                    (SELECT COUNT(*) FROM doc_tags dt WHERE dt.tag_id = t.id) AS doc_count,
                    (SELECT COUNT(*) FROM blog_tags bt WHERE bt.tag_id = t.id) AS blog_count
             FROM tags t
             ORDER BY (project_count + doc_count + blog_count) DESC, t.name COLLATE NOCASE ASC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable) {
        return [];
    }

    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['project_count'] = (int) $row['project_count'];
        $row['doc_count'] = (int) $row['doc_count'];
        $row['blog_count'] = (int) $row['blog_count'];
        $row['total_count'] = $row['project_count'] + $row['doc_count'] + $row['blog_count'];
    }
    unset($row);
    return $rows;
}

/* ------------------------------------------------------------------- blog */

function blog_dir(): string
{
    $base = defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__);
    return $base . '/content/blog';
}

/**
 * Split simple front-matter from a Markdown document.
 *
 * @return array{0:array<string,string>,1:string} [meta, body]
 *         meta keys are lower-cased; values are plain strings
 *         (tags stay comma-separated — see blog_post_tags()).
 */
function blog_parse_front_matter(string $raw): array
{
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    if (!str_starts_with(ltrim($raw), '---')) {
        return [[], $raw];
    }

    // Opening fence must be the first line.
    $lines = explode("\n", $raw);
    $first = 0;
    while (isset($lines[$first]) && trim($lines[$first]) === '') {
        $first++;
    }
    if (!isset($lines[$first]) || trim($lines[$first]) !== '---') {
        return [[], $raw];
    }

    $meta = [];
    $i = $first + 1;
    $closed = false;
    for (; isset($lines[$i]); $i++) {
        $line = $lines[$i];
        if (trim($line) === '---' || trim($line) === '...') {
            $closed = true;
            $i++;
            break;
        }
        if (preg_match('/^([A-Za-z][A-Za-z0-9_-]*)\s*:\s*(.*)$/', trim($line), $m) === 1) {
            $value = trim($m[2]);
            if (strlen($value) >= 2
                && (($value[0] === '"' && str_ends_with($value, '"'))
                    || ($value[0] === "'" && str_ends_with($value, "'")))) {
                $value = substr($value, 1, -1);
            }
            $meta[strtolower($m[1])] = trim($value);
        }
    }

    if (!$closed) {
        return [[], $raw]; // unterminated fence: treat the file as plain Markdown
    }
    return [$meta, ltrim(implode("\n", array_slice($lines, $i)), "\n")];
}

/** Front-matter tags ("ai, paper-plugin" or "[ai, byok]") as tag arrays. */
function blog_front_matter_tags(array $meta): array
{
    $raw = trim((string) ($meta['tags'] ?? ''));
    if ($raw === '') {
        return [];
    }
    $raw = trim($raw, '[]');
    return tags_normalise_names($raw);
}

/** First real paragraph of a Markdown body, as a plain-text excerpt. */
function blog_excerpt(string $body, int $maxChars = 180): string
{
    foreach (preg_split('/\n\s*\n/', $body) ?: [] as $block) {
        $text = trim($block);
        if ($text === '' || str_starts_with($text, '#') || str_starts_with($text, '```')
            || str_starts_with($text, '-') || str_starts_with($text, '>')) {
            continue;
        }
        $text = (string) preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text);
        $text = str_replace(['**', '*', '`', '_'], '', $text);
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        if ($text === '') {
            continue;
        }
        if (mb_strlen($text) > $maxChars) {
            $text = rtrim(mb_substr($text, 0, $maxChars - 1)) . '…';
        }
        return $text;
    }
    return '';
}

/**
 * One blog post by slug, or null when content/blog/{slug}.md is missing.
 *
 * Shape: slug, title, description, date (Y-m-d), date_label, tags
 * (list of [slug, name] — DB tags when assigned, else front-matter),
 * front_matter_tags, body (Markdown), reading_minutes, file.
 */
function blog_post(string $slug): ?array
{
    $slug = strtolower(trim($slug));
    if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) !== 1) {
        return null;
    }
    $file = blog_dir() . '/' . $slug . '.md';
    if (!is_file($file)) {
        return null;
    }
    $raw = (string) @file_get_contents($file);
    if ($raw === '') {
        return null;
    }

    [$meta, $body] = blog_parse_front_matter($raw);

    $title = trim((string) ($meta['title'] ?? ''));
    if ($title === '' && preg_match('/^#\s+(.+)$/m', $body, $m) === 1) {
        $title = trim($m[1]);
    }
    if ($title === '') {
        $title = ucwords(str_replace('-', ' ', $slug));
    }

    $description = trim((string) ($meta['description'] ?? ''));
    if ($description === '') {
        $description = blog_excerpt($body);
    }

    $date = trim((string) ($meta['date'] ?? ''));
    $timestamp = $date !== '' ? strtotime($date) : false;
    if ($timestamp === false) {
        $timestamp = (int) @filemtime($file) ?: time();
    }
    $date = gmdate('Y-m-d', $timestamp);

    $frontMatterTags = blog_front_matter_tags($meta);
    $dbTags = tags_for_blog($slug);
    $tags = $dbTags !== []
        ? array_map(
            static fn (array $t): array => ['slug' => (string) $t['slug'], 'name' => (string) $t['name']],
            $dbTags
        )
        : $frontMatterTags;

    $words = str_word_count(strip_tags($body));

    return [
        'slug'              => $slug,
        'title'             => $title,
        'description'       => $description,
        'date'              => $date,
        'date_label'        => gmdate('j M Y', $timestamp),
        'timestamp'         => $timestamp,
        'tags'              => $tags,
        'front_matter_tags' => $frontMatterTags,
        'body'              => $body,
        'reading_minutes'   => max(1, (int) ceil($words / 200)),
        'file'              => $file,
    ];
}

/** All blog posts, newest first. */
function blog_posts(): array
{
    $posts = [];
    foreach (glob(blog_dir() . '/*.md') ?: [] as $file) {
        $post = blog_post(basename($file, '.md'));
        if ($post !== null) {
            $posts[] = $post;
        }
    }
    usort($posts, static fn (array $a, array $b): int =>
        [$b['timestamp'], $a['slug']] <=> [$a['timestamp'], $b['slug']]);
    return $posts;
}

/**
 * Docs available for tagging / tag pages: content/docs/*.md files plus
 * any DB docs rows that have no file. Shape: slug, title, description.
 */
function content_docs_for_tags(): array
{
    $base = defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__);
    $docs = [];

    foreach (glob($base . '/content/docs/*.md') ?: [] as $file) {
        $slug = basename($file, '.md');
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) !== 1) {
            continue;
        }
        $raw = (string) @file_get_contents($file);
        [$meta, $body] = blog_parse_front_matter($raw);
        $title = trim((string) ($meta['title'] ?? ''));
        if ($title === '' && preg_match('/^#\s+(.+)$/m', $body, $m) === 1) {
            $title = trim($m[1]);
        }
        $description = trim((string) ($meta['description'] ?? ''));
        if ($description === '') {
            $description = blog_excerpt($body);
        }
        $docs[$slug] = [
            'slug'        => $slug,
            'title'       => $title !== '' ? $title : ucwords(str_replace('-', ' ', $slug)),
            'description' => $description,
        ];
    }

    // DB-backed docs (schema.sql docs table) without a Markdown file.
    try {
        $rows = db()->query('SELECT slug, title FROM docs ORDER BY slug ASC')
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $row) {
            $slug = (string) ($row['slug'] ?? '');
            if ($slug !== '' && !isset($docs[$slug])
                && preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) === 1) {
                $docs[$slug] = [
                    'slug'        => $slug,
                    'title'       => (string) ($row['title'] ?? ucwords(str_replace('-', ' ', $slug))),
                    'description' => '',
                ];
            }
        }
    } catch (Throwable) {
        // docs table may not exist in a minimal install — files are enough.
    }

    ksort($docs);
    return array_values($docs);
}

/* -------------------------------------------------------------- rendering */

/** Render a page with SEO title/meta + breadcrumbs in the view data. */
function blog_tags_render(string $viewName, array $data, string $title, string $meta, array $breadcrumbs): void
{
    if (function_exists('seo')) {
        $data = array_merge(seo($title, $meta), $data);
    }
    $data['title'] = $title;
    $data['meta_description'] = $meta;
    $data['breadcrumbs'] = $breadcrumbs;
    if (!array_key_exists('user', $data)) {
        $data['user'] = function_exists('current_user') ? current_user() : null;
    }
    view($viewName, $data);
}

function blog_tags_not_found(array $breadcrumbs, string $what = 'page'): void
{
    http_response_code(404);
    $viewFile = (defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__))
        . '/views/pages/errors/404.php';
    if (is_file($viewFile)) {
        blog_tags_render('pages/errors/404', [],
            'Page not found — Its2Pawan AI Builder',
            'The ' . $what . ' you are looking for does not exist.',
            $breadcrumbs);
        return;
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<title>404 — Not found</title></head>'
        . '<body style="background:#000;color:#f5f5f5;font-family:system-ui,sans-serif;'
        . 'display:grid;place-items:center;min-height:100vh;margin:0;text-align:center">'
        . '<main><h1>404</h1><p>That ' . e($what) . ' does not exist.</p>'
        . '<p><a href="/blog" style="color:#fff">Read the blog</a></p></main></body></html>';
}

/* ------------------------------------------------------------------ pages */

function page_blog(): void
{
    $posts = blog_posts();
    // Tag cloud for the sidebar: only tags actually used by posts,
    // counting front-matter tags too so a fresh install is not empty.
    $used = [];
    foreach ($posts as $post) {
        foreach ($post['tags'] as $tag) {
            $used[$tag['slug']] ??= ['slug' => $tag['slug'], 'name' => $tag['name'], 'blog_count' => 0];
            $used[$tag['slug']]['blog_count']++;
        }
    }
    $tags = array_values($used);
    usort($tags, static fn (array $a, array $b): int =>
        [$b['blog_count'], $a['name']] <=> [$a['blog_count'], $b['name']]);

    blog_tags_render('pages/blog', ['posts' => $posts, 'tags' => $tags],
        'Blog — Its2Pawan AI Builder',
        'Practical guides from Its2Pawan AI Builder: building Paper plugins and Discord bots with AI, bringing your own API keys, and shipping real projects.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'Blog', 'url' => null]]);
}

function page_blog_post(string $slug): void
{
    $post = blog_post($slug);
    if ($post === null) {
        blog_tags_not_found(
            [['label' => 'Home', 'url' => '/'], ['label' => 'Blog', 'url' => '/blog'],
             ['label' => 'Not found', 'url' => null]],
            'blog post'
        );
        return;
    }

    $html = function_exists('markdown_to_html')
        ? markdown_to_html($post['body'])
        : '<pre>' . e($post['body']) . '</pre>';

    // Related: other posts sharing at least one tag, newest first.
    $myTags = array_column($post['tags'], 'slug');
    $related = [];
    foreach (blog_posts() as $other) {
        if ($other['slug'] === $post['slug']) {
            continue;
        }
        if (array_intersect($myTags, array_column($other['tags'], 'slug')) !== []) {
            $related[] = $other;
        }
        if (count($related) >= 3) {
            break;
        }
    }

    blog_tags_render('pages/blog-post',
        ['post' => $post, 'html' => $html, 'related' => $related],
        $post['title'] . ' — Its2Pawan AI Builder Blog',
        $post['description'] !== '' ? $post['description']
            : $post['title'] . ' — a guide from Its2Pawan AI Builder.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'Blog', 'url' => '/blog'],
         ['label' => $post['title'], 'url' => null]]);
}

function page_tags(): void
{
    $tags = all_tags_with_counts();
    // Front-matter-only blog tags count too, so the cloud matches /blog.
    $bySlug = [];
    foreach ($tags as $tag) {
        $bySlug[$tag['slug']] = $tag;
    }
    foreach (blog_posts() as $post) {
        if (tags_for_blog($post['slug']) !== []) {
            continue; // DB tags already counted in blog_count
        }
        foreach ($post['front_matter_tags'] as $tag) {
            $bySlug[$tag['slug']] ??= [
                'id' => 0, 'slug' => $tag['slug'], 'name' => $tag['name'],
                'created_at' => '', 'project_count' => 0, 'doc_count' => 0,
                'blog_count' => 0, 'total_count' => 0,
            ];
            $bySlug[$tag['slug']]['blog_count']++;
            $bySlug[$tag['slug']]['total_count']++;
        }
    }
    $tags = array_values($bySlug);
    usort($tags, static fn (array $a, array $b): int =>
        [$b['total_count'], $a['name']] <=> [$a['total_count'], $b['name']]);

    $maxCount = 0;
    foreach ($tags as $tag) {
        $maxCount = max($maxCount, (int) $tag['total_count']);
    }

    blog_tags_render('pages/tags', ['tags' => $tags, 'max_count' => $maxCount],
        'Tags — Its2Pawan AI Builder',
        'Browse Its2Pawan AI Builder by topic: Minecraft Paper plugins, Discord bots, BYOK API keys, PHP web apps, hosting and credits.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'Tags', 'url' => null]]);
}

function page_tag(string $slug): void
{
    $slug = tag_slugify($slug);
    $tag = $slug !== '' ? tag_by_slug($slug) : null;

    // Blog posts carrying this tag: DB assignments, plus front-matter
    // tags for posts an admin has not assigned yet.
    $posts = [];
    foreach (blog_posts() as $post) {
        if (in_array($slug, array_column($post['tags'], 'slug'), true)) {
            $posts[] = $post;
        }
    }

    if ($tag === null && $posts === []) {
        blog_tags_not_found(
            [['label' => 'Home', 'url' => '/'], ['label' => 'Tags', 'url' => '/tags'],
             ['label' => 'Not found', 'url' => null]],
            'tag'
        );
        return;
    }
    $tag ??= ['id' => 0, 'slug' => $slug, 'name' => tag_name_from_slug($slug), 'created_at' => ''];

    // Projects with this tag (public listing: name/type/status/owner).
    $projects = [];
    if ((int) $tag['id'] > 0 && ensure_tags_tables()) {
        try {
            $stmt = db()->prepare(
                'SELECT p.id, p.name, p.type, p.status, p.created_at, u.username
                 FROM project_tags pt
                 JOIN projects p ON p.id = pt.project_id
                 LEFT JOIN users u ON u.id = p.user_id
                 WHERE pt.tag_id = ?
                 ORDER BY p.created_at DESC, p.id DESC
                 LIMIT 50'
            );
            $stmt->execute([(int) $tag['id']]);
            $projects = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            $projects = [];
        }
    }

    // Docs with this tag, resolved to titles/descriptions.
    $docs = [];
    if ((int) $tag['id'] > 0 && ensure_tags_tables()) {
        try {
            $stmt = db()->prepare(
                'SELECT doc_slug FROM doc_tags WHERE tag_id = ? ORDER BY doc_slug ASC'
            );
            $stmt->execute([(int) $tag['id']]);
            $docSlugs = array_column($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'doc_slug');
            $known = [];
            foreach (content_docs_for_tags() as $doc) {
                $known[$doc['slug']] = $doc;
            }
            foreach ($docSlugs as $docSlug) {
                $docs[] = $known[$docSlug] ?? [
                    'slug'        => (string) $docSlug,
                    'title'       => ucwords(str_replace('-', ' ', (string) $docSlug)),
                    'description' => '',
                ];
            }
        } catch (Throwable) {
            $docs = [];
        }
    }

    blog_tags_render('pages/tag',
        ['tag' => $tag, 'projects' => $projects, 'docs' => $docs, 'posts' => $posts],
        $tag['name'] . ' — Tags — Its2Pawan AI Builder',
        'Projects, documentation and blog posts tagged ' . $tag['name']
            . ' on Its2Pawan AI Builder.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'Tags', 'url' => '/tags'],
         ['label' => $tag['name'], 'url' => null]]);
}

/* ------------------------------------------------------------------ admin */

function blog_tags_is_post(): bool
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
}

/** POST string input, trimmed. */
function blog_tags_input(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

/** GET|POST /admin/tags — list, create, rename, delete tags. */
function admin_tags(): void
{
    require_admin();
    ensure_tags_tables();

    if (blog_tags_is_post()) {
        csrf_check();
        $action = blog_tags_input('action');

        if ($action === 'create') {
            $name = blog_tags_input('name');
            $slug = tag_slugify(blog_tags_input('slug') !== '' ? blog_tags_input('slug') : $name);
            if (mb_strlen($name) < 2 || mb_strlen($name) > 80 || $slug === '') {
                flash('Give the tag a name of 2–80 characters.', 'error');
            } elseif (tag_by_slug($slug) !== null) {
                flash('A tag with slug "' . $slug . '" already exists.', 'error');
            } elseif (tag_find_or_create($name, $slug) !== null) {
                flash('Tag "' . $name . '" created.', 'success');
            } else {
                flash('Could not create the tag right now.', 'error');
            }
        } elseif ($action === 'update') {
            $id = (int) blog_tags_input('id');
            $name = blog_tags_input('name');
            if ($id <= 0 || mb_strlen($name) < 2 || mb_strlen($name) > 80) {
                flash('Give the tag a name of 2–80 characters.', 'error');
            } else {
                try {
                    $stmt = db()->prepare('UPDATE tags SET name = ? WHERE id = ?');
                    $stmt->execute([$name, $id]);
                    flash($stmt->rowCount() > 0 ? 'Tag renamed to "' . $name . '".'
                        : 'That tag no longer exists.', $stmt->rowCount() > 0 ? 'success' : 'error');
                } catch (Throwable) {
                    flash('Could not rename the tag right now.', 'error');
                }
            }
        } elseif ($action === 'delete') {
            $id = (int) blog_tags_input('id');
            if ($id <= 0) {
                flash('That tag no longer exists.', 'error');
            } else {
                try {
                    $pdo = db();
                    $ownTransaction = !$pdo->inTransaction();
                    if ($ownTransaction) {
                        $pdo->beginTransaction();
                    }
                    try {
                        // Remove assignments first so no orphans remain
                        // even when foreign-key cascades are off.
                        foreach (['project_tags', 'doc_tags', 'blog_tags'] as $table) {
                            $pdo->prepare("DELETE FROM {$table} WHERE tag_id = ?")
                                ->execute([$id]);
                        }
                        $stmt = $pdo->prepare('DELETE FROM tags WHERE id = ?');
                        $stmt->execute([$id]);
                        if ($ownTransaction) {
                            $pdo->commit();
                        }
                        flash($stmt->rowCount() > 0
                            ? 'Tag deleted. Its assignments were removed too.'
                            : 'That tag no longer exists.',
                            $stmt->rowCount() > 0 ? 'success' : 'error');
                    } catch (Throwable $ex) {
                        if ($ownTransaction && $pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        throw $ex;
                    }
                } catch (Throwable) {
                    flash('Could not delete the tag right now.', 'error');
                }
            }
        } else {
            flash('Unknown action.', 'error');
        }

        redirect('/admin/tags');
        return;
    }

    blog_tags_render('pages/admin/tags', ['tags' => all_tags_with_counts()],
        'Tags — Admin — Its2Pawan AI Builder',
        'Create, rename and delete the tags used across projects, docs and the blog.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'Admin', 'url' => '/admin'],
         ['label' => 'Tags', 'url' => null]]);
}

/**
 * GET|POST /admin/content — docs + blog list with a tag-assign form
 * per entry. POST fields: action=assign, type=doc|blog, key={slug},
 * tags="ai, byok" (comma-separated; empty clears the assignment).
 */
function admin_content(): void
{
    require_admin();
    ensure_tags_tables();

    if (blog_tags_is_post()) {
        csrf_check();
        $type = strtolower(blog_tags_input('type'));
        $key = strtolower(blog_tags_input('key'));
        $tagsInput = $_POST['tags'] ?? '';
        if (is_array($tagsInput)) {
            $tagsInput = implode(',', array_filter(array_map(
                static fn ($v): string => is_string($v) ? trim($v) : '',
                $tagsInput
            )));
        }
        $tagsInput = is_string($tagsInput) ? trim($tagsInput) : '';

        $known = false;
        if ($type === 'doc') {
            foreach (content_docs_for_tags() as $doc) {
                if ($doc['slug'] === $key) {
                    $known = true;
                    break;
                }
            }
        } elseif ($type === 'blog') {
            $known = blog_post($key) !== null;
        }

        if (!$known) {
            flash('That ' . ($type === 'blog' ? 'blog post' : 'doc') . ' does not exist.', 'error');
        } else {
            $assigned = sync_tags($type, $key, $tagsInput);
            flash($assigned === []
                ? 'Tags cleared for "' . $key . '".'
                : 'Tags saved for "' . $key . '": '
                    . implode(', ', array_column($assigned, 'name')) . '.',
                'success');
        }

        redirect('/admin/content');
        return;
    }

    $docs = content_docs_for_tags();
    foreach ($docs as &$doc) {
        $doc['tags'] = tags_for_doc($doc['slug']);
    }
    unset($doc);

    $posts = blog_posts(); // each post already carries its effective tags

    blog_tags_render('pages/admin/content',
        ['docs' => $docs, 'posts' => $posts, 'tags' => all_tags_with_counts()],
        'Content tags — Admin — Its2Pawan AI Builder',
        'Assign tags to documentation pages and blog posts.',
        [['label' => 'Home', 'url' => '/'], ['label' => 'Admin', 'url' => '/admin'],
         ['label' => 'Content', 'url' => null]]);
}

<?php
/**
 * Its2Pawan AI Builder — SEO registry, meta/OG/Twitter tags, JSON-LD schema
 * builders and dynamic Open Graph SVG cards.
 *
 * Integration (parent/layout):
 *   require_once __DIR__ . '/seo.php';           // or add to bootstrap list
 *   $seo = page_seo('home');                     // page key, see seo_registry()
 *   echo render_seo_tags($seo);                  // inside <head>, replaces
 *                                                // title/description/canonical/OG
 *   // Dynamic OG image route:  GET /og/{page}.svg
 *   //   og_image_response($page); exit;
 *
 * Canonical base: APP_URL env when set, otherwise the production default
 * https://its2pawan.us.ci/ai-builder  (note: keep APP_URL in .env in sync
 * with the real deployment URL — canonical/OG URLs are built from it).
 *
 * No Composer, PHP 8.1+. Self-contained: uses env()/e() from helpers.php when
 * available, falls back to getenv()/htmlspecialchars() otherwise.
 */

declare(strict_types=1);

/** Production canonical base used when APP_URL is not configured. */
const SEO_DEFAULT_BASE_URL = 'https://its2pawan.us.ci/ai-builder';
/** Default/fallback site name (admin Site Settings can override it). */
const SEO_SITE_NAME = 'Minecraft Plugin + Discord Bot Dev Auto Agent';
/** Legacy brand still embedded in registry strings; swapped at render. */
const SEO_LEGACY_SITE_NAME = 'Its2Pawan AI Builder';

/**
 * Effective site name for titles, og:site_name and schema: site_name()
 * from src/site_settings.php when present, else SITE_NAME / a customised
 * APP_NAME env, else SEO_SITE_NAME.
 */
function seo_site_name(): string
{
    if (function_exists('resolved_site_name')) {
        return resolved_site_name();
    }
    if (function_exists('site_name')) {
        try {
            $name = trim((string) site_name());
            if ($name !== '') {
                return $name;
            }
        } catch (Throwable) {
        }
    }
    foreach (['SITE_NAME', 'APP_NAME'] as $key) {
        $value = function_exists('env') ? env($key, '') : getenv($key);
        $name = trim((string) ($value ?: ''));
        if ($name !== '' && $name !== SEO_LEGACY_SITE_NAME) {
            return $name;
        }
    }
    return SEO_SITE_NAME;
}

/** Replace the legacy brand in registry/override text with seo_site_name(). */
function seo_brand_replace(string $text): string
{
    return str_replace(SEO_LEGACY_SITE_NAME, seo_site_name(), $text);
}
const SEO_AUTHOR = 'Its2Pawan';
const SEO_TWITTER_HANDLE = '@Its2Pawan';

/** Canonical base URL without trailing slash (APP_URL env wins). */
function seo_base_url(): string
{
    $url = '';
    if (function_exists('env')) {
        $url = trim((string) (env('APP_URL', '') ?? ''));
    }
    if ($url === '') {
        $fromEnv = getenv('APP_URL');
        $url = is_string($fromEnv) ? trim($fromEnv) : '';
    }
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        $url = SEO_DEFAULT_BASE_URL;
    }
    return rtrim($url, '/');
}

/** HTML-attribute escape (helpers e() when loaded). */
function seo_e(mixed $value): string
{
    if (function_exists('e')) {
        return e($value);
    }
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Absolute URL for a site path (already-absolute URLs pass through). */
function seo_url(string $path = '/'): string
{
    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }
    $path = '/' . ltrim($path, '/');
    return seo_base_url() . ($path === '/' ? '/' : $path);
}

/**
 * Per-page SEO registry. Every key has a unique title, description,
 * keywords and Open Graph type. `path` is the canonical path, `subtitle`
 * is the line drawn on the dynamic OG card, `robots` defaults to indexable
 * (auth/builder screens are noindex — they are app UI, not landing pages).
 *
 * @return array<string,array{title:string,description:string,keywords:string,type:string,path:string,subtitle:string,robots:string}>
 */
function seo_registry(): array
{
    $index = 'index, follow, max-image-preview:large, max-snippet:-1';
    $noindex = 'noindex, nofollow';

    $registry = [
        'home' => [
            'title' => 'Its2Pawan AI Builder — Describe It. Build It. Ship It.',
            'description' => 'Turn a plain-English prompt into a real, downloadable project: websites, Discord bots and Minecraft plugins, generated and packaged by Its2Pawan AI Builder.',
            'keywords' => 'AI builder, AI website builder, prompt to project, Discord bot generator, Minecraft plugin generator, Its2Pawan',
            'type' => 'website',
            'path' => '/',
            'subtitle' => 'Describe it. Build it. Ship it.',
            'robots' => $index,
        ],
        'about' => [
            'title' => 'About Its2Pawan AI Builder — Built by Its2Pawan',
            'description' => 'Who builds Its2Pawan AI Builder, why it exists, and the tools behind it — Discord bots, Minecraft plugins and web projects from developer Its2Pawan in Delhi, India.',
            'keywords' => 'about Its2Pawan, Its2Pawan AI Builder story, indie developer India, Discord bot developer',
            'type' => 'profile',
            'path' => '/about',
            'subtitle' => 'Built by Its2Pawan, in Delhi.',
            'robots' => $index,
        ],
        'features' => [
            'title' => 'Features — What Its2Pawan AI Builder Can Generate',
            'description' => 'Explore the generators inside Its2Pawan AI Builder: full websites, Discord bots with slash commands, Paper Minecraft plugins, live previews and one-click project downloads.',
            'keywords' => 'AI builder features, website generator, Discord bot maker, Paper plugin generator, project download',
            'type' => 'website',
            'path' => '/features',
            'subtitle' => 'Websites, Discord bots, Minecraft plugins.',
            'robots' => $index,
        ],
        'pricing' => [
            'title' => 'Pricing — Credit Packs, No Subscriptions | Its2Pawan AI Builder',
            'description' => 'Simple credit packs for Its2Pawan AI Builder. Pay once, spend credits per build, no subscription, no auto-renewal and no card stored anywhere.',
            'keywords' => 'AI builder pricing, credit packs, pay per build, no subscription AI tool, Its2Pawan credits',
            'type' => 'website',
            'path' => '/pricing',
            'subtitle' => 'Credits, not subscriptions.',
            'robots' => $index,
        ],
        'contact' => [
            'title' => 'Contact Its2Pawan AI Builder — Support and Credit Top-Ups',
            'description' => 'Get in touch with Its2Pawan AI Builder support for credit top-ups, build problems, refunds or feature requests. Email support@rozhost.in or use the contact form.',
            'keywords' => 'contact Its2Pawan, AI builder support, credit top-up help, support@rozhost.in',
            'type' => 'website',
            'path' => '/contact',
            'subtitle' => 'Support, top-ups and feedback.',
            'robots' => $index,
        ],
        'docs' => [
            'title' => 'Documentation — Guides for Its2Pawan AI Builder',
            'description' => 'Step-by-step documentation for Its2Pawan AI Builder: getting started, credits and plans, Discord bot guide, Paper plugin guide, payments and currency.',
            'keywords' => 'AI builder docs, getting started guide, Discord bot guide, Paper plugin guide, credits documentation',
            'type' => 'website',
            'path' => '/docs',
            'subtitle' => 'Guides for every generator.',
            'robots' => $index,
        ],
        'blog' => [
            'title' => 'Blog — Build Logs and Tutorials | Its2Pawan AI Builder',
            'description' => 'Build logs, tutorials and release notes from Its2Pawan AI Builder: what shipped, how generators work under the hood, and tips for better prompts.',
            'keywords' => 'Its2Pawan blog, AI builder tutorials, build log, prompt tips, release notes',
            'type' => 'website',
            'path' => '/blog',
            'subtitle' => 'Build logs, tutorials, release notes.',
            'robots' => $index,
        ],
        'legal' => [
            'title' => 'Legal — Terms, Privacy, Refunds and Policies | Its2Pawan AI Builder',
            'description' => 'All legal documents for Its2Pawan AI Builder in one place: Terms of Service, Privacy Policy, Refund Policy, Cookie Policy and Acceptable Use Policy.',
            'keywords' => 'Its2Pawan legal, terms privacy refund policies, AI builder legal documents',
            'type' => 'website',
            'path' => '/legal',
            'subtitle' => 'Terms, privacy, refunds, policies.',
            'robots' => $index,
        ],
        'terms' => [
            'title' => 'Terms of Service | Its2Pawan AI Builder',
            'description' => 'The Terms of Service for Its2Pawan AI Builder: accounts, credits, generated project ownership, acceptable use and the rules that keep the service running.',
            'keywords' => 'terms of service, Its2Pawan terms, AI builder terms, generated code ownership',
            'type' => 'article',
            'path' => '/legal/terms',
            'subtitle' => 'The rules of the service.',
            'robots' => $index,
        ],
        'privacy' => [
            'title' => 'Privacy Policy | Its2Pawan AI Builder',
            'description' => 'How Its2Pawan AI Builder handles your data: what is collected, why, how long it is kept, and the choices you have over your account and projects.',
            'keywords' => 'privacy policy, Its2Pawan privacy, data handling, account data',
            'type' => 'article',
            'path' => '/legal/privacy',
            'subtitle' => 'Your data, handled plainly.',
            'robots' => $index,
        ],
        'refund' => [
            'title' => 'Refund Policy | Its2Pawan AI Builder',
            'description' => 'When credit purchases on Its2Pawan AI Builder qualify for a refund, how to request one, and how manual review and processing timelines work.',
            'keywords' => 'refund policy, credit refund, Its2Pawan refunds, payment refund request',
            'type' => 'article',
            'path' => '/legal/refund',
            'subtitle' => 'How credit refunds work.',
            'robots' => $index,
        ],
        'cookies' => [
            'title' => 'Cookie Policy | Its2Pawan AI Builder',
            'description' => 'Which cookies Its2Pawan AI Builder sets, what each one does, and how to control them in your browser without breaking sign-in.',
            'keywords' => 'cookie policy, Its2Pawan cookies, session cookie, browser cookie controls',
            'type' => 'article',
            'path' => '/legal/cookies',
            'subtitle' => 'The few cookies we set.',
            'robots' => $index,
        ],
        'acceptable-use' => [
            'title' => 'Acceptable Use Policy | Its2Pawan AI Builder',
            'description' => 'What you may and may not build with Its2Pawan AI Builder: prohibited content, abuse limits, and how violations are handled.',
            'keywords' => 'acceptable use policy, prohibited content, AI builder abuse rules, Its2Pawan policy',
            'type' => 'article',
            'path' => '/legal/acceptable-use',
            'subtitle' => 'Build good things only.',
            'robots' => $index,
        ],
        'builder' => [
            'title' => 'Builder — Create a Project | Its2Pawan AI Builder',
            'description' => 'Open the Its2Pawan AI Builder workspace: describe your website, Discord bot or Minecraft plugin and generate a downloadable project.',
            'keywords' => 'AI builder workspace, create project, generate website, generate Discord bot',
            'type' => 'website',
            'path' => '/builder',
            'subtitle' => 'Describe it. Build it. Ship it.',
            'robots' => $noindex,
        ],
        'login' => [
            'title' => 'Log In | Its2Pawan AI Builder',
            'description' => 'Log in to your Its2Pawan AI Builder account to open the builder, see your projects and check your credit balance.',
            'keywords' => 'log in, Its2Pawan account, AI builder sign in',
            'type' => 'website',
            'path' => '/login',
            'subtitle' => 'Welcome back, builder.',
            'robots' => $noindex,
        ],
        'register' => [
            'title' => 'Create Your Account | Its2Pawan AI Builder',
            'description' => 'Create a free Its2Pawan AI Builder account and start generating websites, Discord bots and Minecraft plugins from a single prompt.',
            'keywords' => 'sign up, create account, Its2Pawan register, free AI builder account',
            'type' => 'website',
            'path' => '/register',
            'subtitle' => 'Start building in minutes.',
            'robots' => $noindex,
        ],
    ];

    // Registry copy still carries the legacy brand; swap in the configured
    // site name at render time so titles/descriptions always contain it.
    foreach ($registry as $key => $entry) {
        foreach (['title', 'description', 'keywords', 'subtitle'] as $field) {
            if (isset($entry[$field])) {
                $registry[$key][$field] = seo_brand_replace((string) $entry[$field]);
            }
        }
    }
    return $registry;
}

/* ---------------------------------------------------------- schema builders */

/** WebSite + Organization graph for the home page. */
function schema_website(): array
{
    $base = seo_base_url();
    return [
        '@context' => 'https://schema.org',
        '@graph' => [
            [
                '@type' => 'WebSite',
                '@id' => $base . '/#website',
                'url' => $base . '/',
                'name' => seo_site_name(),
                'description' => seo_registry()['home']['description'],
                'inLanguage' => 'en',
                'publisher' => ['@id' => $base . '/#organization'],
            ],
            [
                '@type' => 'Organization',
                '@id' => $base . '/#organization',
                'name' => seo_site_name(),
                'url' => $base . '/',
                'logo' => seo_url('/assets/og-default.svg'),
                'founder' => ['@type' => 'Person', 'name' => 'Pawan Kumar', 'alternateName' => SEO_AUTHOR],
                'email' => 'support@rozhost.in',
                'sameAs' => [
                    'https://github.com/Its2Pawan',
                    'https://its2pawan.us.ci',
                ],
            ],
        ],
    ];
}

/** AboutPage schema for /about. */
function schema_about(): array
{
    $page = seo_registry()['about'];
    return [
        '@context' => 'https://schema.org',
        '@type' => 'AboutPage',
        'name' => $page['title'],
        'description' => $page['description'],
        'url' => seo_url($page['path']),
        'isPartOf' => ['@type' => 'WebSite', 'name' => seo_site_name(), 'url' => seo_base_url() . '/'],
        'about' => [
            '@type' => 'Person',
            'name' => 'Pawan Kumar',
            'alternateName' => SEO_AUTHOR,
            'url' => 'https://its2pawan.us.ci',
            'sameAs' => ['https://github.com/Its2Pawan'],
        ],
    ];
}

/**
 * FAQPage schema. Pass [['question' => ..., 'answer' => ...], ...]
 * (or ['q' => ..., 'a' => ...]); defaults to the pricing-page FAQs.
 */
function schema_faq(array $faqs = []): array
{
    if ($faqs === []) {
        $faqs = [
            ['question' => 'Is there an automatic payment gateway?', 'answer' => 'No. Credits are added manually by an admin after payment confirmation, so no card details are ever collected or stored by this site.'],
            ['question' => 'Do credits expire?', 'answer' => 'Credits stay on your account while it is active, unless a specific pack states otherwise at purchase time.'],
            ['question' => 'What does one build cost?', 'answer' => 'Cost depends on project size and complexity and is shown before you confirm generation, so you can approve the plan checkpoint before credits are spent.'],
            ['question' => 'Will I be charged automatically next month?', 'answer' => 'Never. There is no subscription and no auto-renewal. You only pay when you choose to buy another credit pack.'],
        ];
    }
    $entities = [];
    foreach ($faqs as $faq) {
        $question = trim((string) ($faq['question'] ?? $faq['q'] ?? ''));
        $answer = trim((string) ($faq['answer'] ?? $faq['a'] ?? ''));
        if ($question === '' || $answer === '') {
            continue;
        }
        $entities[] = [
            '@type' => 'Question',
            'name' => $question,
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
        ];
    }
    return [
        '@context' => 'https://schema.org',
        '@type' => 'FAQPage',
        'mainEntity' => $entities,
    ];
}

/**
 * Product schema for the pricing page. Offers are included ONLY from real
 * plan rows passed in — never invent prices. Each offer/plan row may use
 * plan-table keys (name, description, price_inr, billing_period) or schema
 * keys (name, description, price, priceCurrency, url, availability).
 * With no priced offers the Product is emitted without an offers block.
 */
function schema_product(array $offers = []): array
{
    $page = seo_registry()['pricing'];
    $schema = [
        '@context' => 'https://schema.org',
        '@type' => 'Product',
        'name' => seo_site_name() . ' Credits',
        'description' => $page['description'],
        'url' => seo_url($page['path']),
        'image' => seo_url('/og/pricing.svg'),
        'brand' => ['@type' => 'Brand', 'name' => seo_site_name()],
        'category' => 'AI software credits',
    ];

    $built = [];
    foreach ($offers as $offer) {
        if (!is_array($offer)) {
            continue;
        }
        $price = $offer['price'] ?? $offer['price_inr'] ?? null;
        if ($price === null || $price === '' || !is_numeric($price)) {
            continue; // unpriced plan: no offer (never fake a price)
        }
        $built[] = [
            '@type' => 'Offer',
            'name' => (string) ($offer['name'] ?? 'Credit pack'),
            'description' => (string) ($offer['description'] ?? ''),
            'price' => number_format((float) $price, 2, '.', ''),
            'priceCurrency' => (string) ($offer['priceCurrency'] ?? $offer['currency'] ?? 'INR'),
            'url' => seo_url((string) ($offer['url'] ?? $page['path'])),
            'availability' => (string) ($offer['availability'] ?? 'https://schema.org/InStock'),
            'seller' => ['@type' => 'Organization', 'name' => seo_site_name()],
        ];
    }
    if (count($built) === 1) {
        $schema['offers'] = $built[0];
    } elseif (count($built) > 1) {
        $prices = array_map(static fn (array $o): float => (float) $o['price'], $built);
        $schema['offers'] = [
            '@type' => 'AggregateOffer',
            'priceCurrency' => $built[0]['priceCurrency'],
            'lowPrice' => number_format(min($prices), 2, '.', ''),
            'highPrice' => number_format(max($prices), 2, '.', ''),
            'offerCount' => count($built),
            'offers' => $built,
        ];
    }
    return $schema;
}

/**
 * Article schema for blog posts / docs / legal pages.
 * $data keys: title, description, path|url, image, datePublished,
 * dateModified, author (defaults to Its2Pawan).
 */
function schema_article(array $data = []): array
{
    $url = seo_url((string) ($data['url'] ?? $data['path'] ?? '/blog'));
    $schema = [
        '@context' => 'https://schema.org',
        '@type' => 'Article',
        'headline' => seo_brand_replace((string) ($data['title'] ?? seo_site_name())),
        'description' => (string) ($data['description'] ?? ''),
        'url' => $url,
        'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $url],
        'image' => seo_url((string) ($data['image'] ?? '/assets/og-default.svg')),
        'author' => ['@type' => 'Person', 'name' => (string) ($data['author'] ?? SEO_AUTHOR), 'url' => 'https://its2pawan.us.ci'],
        'publisher' => ['@type' => 'Organization', 'name' => seo_site_name(), 'url' => seo_base_url() . '/'],
        'inLanguage' => 'en',
    ];
    foreach (['datePublished', 'dateModified'] as $field) {
        if (!empty($data[$field])) {
            $schema[$field] = (string) $data[$field];
        }
    }
    return $schema;
}

/**
 * BreadcrumbList schema. Items: [['name' => 'Home', 'path' => '/'], ...]
 * ('url' also accepted; last item may omit path for the current page).
 */
function schema_breadcrumb(array $items): array
{
    $elements = [];
    $position = 1;
    foreach ($items as $item) {
        if (!is_array($item) || trim((string) ($item['name'] ?? '')) === '') {
            continue;
        }
        $element = [
            '@type' => 'ListItem',
            'position' => $position++,
            'name' => (string) $item['name'],
        ];
        $target = (string) ($item['url'] ?? $item['path'] ?? '');
        if ($target !== '') {
            $element['item'] = seo_url($target);
        }
        $elements[] = $element;
    }
    return [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => $elements,
    ];
}

/** Default JSON-LD graph for a registry key (array of schema arrays). */
function seo_default_schema(string $key, array $page, array $overrides): array
{
    $crumbName = trim((string) preg_replace('/\s*[|—].*$/u', '', $page['title']));
    $crumbs = schema_breadcrumb([
        ['name' => 'Home', 'path' => '/'],
        ['name' => $crumbName !== '' ? $crumbName : ucfirst($key), 'path' => $page['path']],
    ]);

    return match ($key) {
        'home' => [schema_website()],
        'about' => [schema_about(), $crumbs],
        'pricing' => [
            schema_product(is_array($overrides['offers'] ?? null) ? $overrides['offers'] : []),
            schema_faq(is_array($overrides['faqs'] ?? null) ? $overrides['faqs'] : []),
            $crumbs,
        ],
        'blog', 'docs', 'terms', 'privacy', 'refund', 'cookies', 'acceptable-use' => [
            schema_article([
                'title' => $page['title'],
                'description' => $page['description'],
                'path' => $page['path'],
                'image' => '/og/' . $key . '.svg',
            ]),
            $crumbs,
        ],
        'builder', 'login', 'register' => [], // app screens: no schema noise
        default => [$crumbs],
    };
}

/* --------------------------------------------------------------- page_seo */

/**
 * Full SEO payload for a page key (unknown keys fall back to 'home' values
 * with the requested path if given). Overrides win over the registry:
 * title, description, keywords, type, path, canonical, image/og_image,
 * robots, subtitle, offers (pricing), faqs, schema (array, replaces
 * default), schema_extra (array, appended), breadcrumbs (items array).
 *
 * @return array{key:string,title:string,description:string,keywords:string,type:string,path:string,canonical:string,robots:string,author:string,og_type:string,og_site_name:string,og_title:string,og_description:string,og_url:string,og_image:string,og_image_alt:string,twitter_card:string,twitter_site:string,twitter_title:string,twitter_description:string,twitter_image:string,schema:array,schema_jsonld:string}
 */
function page_seo(string $key, array $overrides = []): array
{
    $registry = seo_registry();
    $known = isset($registry[$key]);
    $page = $registry[$known ? $key : 'home'];

    foreach (['title', 'description', 'keywords', 'type', 'path', 'subtitle', 'robots'] as $field) {
        if (isset($overrides[$field]) && (string) $overrides[$field] !== '') {
            $page[$field] = (string) $overrides[$field];
        }
    }

    foreach (['title', 'description', 'keywords', 'subtitle'] as $field) {
        $page[$field] = seo_brand_replace((string) $page[$field]);
    }

    $canonical = isset($overrides['canonical']) && (string) $overrides['canonical'] !== ''
        ? seo_url((string) $overrides['canonical'])
        : seo_url($page['path']);

    $ogImage = (string) ($overrides['og_image'] ?? $overrides['image'] ?? '');
    $ogImage = $ogImage !== '' ? seo_url($ogImage) : seo_url('/og/' . ($known ? $key : 'home') . '.svg');

    if (isset($overrides['schema']) && is_array($overrides['schema'])) {
        $schema = array_values(array_filter($overrides['schema'], 'is_array'));
        // A single schema array (not a list of them) is accepted too.
        if ($schema !== [] && isset($overrides['schema']['@type'])) {
            $schema = [$overrides['schema']];
        }
    } else {
        $schema = seo_default_schema($known ? $key : 'home', $page, $overrides);
    }
    if (!empty($overrides['breadcrumbs']) && is_array($overrides['breadcrumbs'])) {
        $schema[] = schema_breadcrumb($overrides['breadcrumbs']);
    }
    if (!empty($overrides['schema_extra']) && is_array($overrides['schema_extra'])) {
        foreach ($overrides['schema_extra'] as $extra) {
            if (is_array($extra)) {
                $schema[] = $extra;
            }
        }
    }

    $jsonld = '';
    if ($schema !== []) {
        $payload = count($schema) === 1 ? $schema[0] : $schema;
        // HEX flags keep </script> and quotes inside strings from breaking out.
        $encoded = json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        $jsonld = is_string($encoded) ? $encoded : '';
    }

    return [
        'key' => $known ? $key : 'home',
        'title' => $page['title'],
        'description' => $page['description'],
        'keywords' => $page['keywords'],
        'type' => $page['type'],
        'path' => $page['path'],
        'subtitle' => $page['subtitle'],
        'canonical' => $canonical,
        'robots' => $page['robots'],
        'author' => SEO_AUTHOR,
        'og_type' => $page['type'],
        'og_site_name' => seo_site_name(),
        'og_title' => seo_brand_replace((string) ($overrides['og_title'] ?? $page['title'])),
        'og_description' => seo_brand_replace((string) ($overrides['og_description'] ?? $page['description'])),
        'og_url' => $canonical,
        'og_image' => $ogImage,
        'og_image_alt' => seo_brand_replace((string) ($overrides['og_image_alt'] ?? ($page['title'] . ' — ' . seo_site_name()))),
        'twitter_card' => 'summary_large_image',
        'twitter_site' => SEO_TWITTER_HANDLE,
        'twitter_title' => seo_brand_replace((string) ($overrides['twitter_title'] ?? $page['title'])),
        'twitter_description' => seo_brand_replace((string) ($overrides['twitter_description'] ?? $page['description'])),
        'twitter_image' => (string) ($overrides['twitter_image'] ?? $ogImage),
        'schema' => $schema,
        'schema_jsonld' => $jsonld,
    ];
}

/* --------------------------------------------------------- render_seo_tags */

/**
 * Render the full <head> SEO block: title, description, keywords, robots,
 * author, canonical, Open Graph, Twitter card and JSON-LD script.
 * Every attribute value is escaped; JSON-LD is emitted as encoded by
 * page_seo() (HEX-escaped, safe inside <script>).
 */
function render_seo_tags(array $seo): string
{
    $lines = [];
    $lines[] = '<title>' . seo_e(seo_brand_replace((string) ($seo['title'] ?? seo_site_name()))) . '</title>';
    $lines[] = '<meta name="description" content="' . seo_e($seo['description'] ?? '') . '">';
    if (!empty($seo['keywords'])) {
        $lines[] = '<meta name="keywords" content="' . seo_e($seo['keywords']) . '">';
    }
    $lines[] = '<meta name="robots" content="' . seo_e($seo['robots'] ?? 'index, follow') . '">';
    $lines[] = '<meta name="author" content="' . seo_e($seo['author'] ?? SEO_AUTHOR) . '">';
    $lines[] = '<meta name="theme-color" content="#000000">';
    if (!empty($seo['canonical'])) {
        $lines[] = '<link rel="canonical" href="' . seo_e($seo['canonical']) . '">';
    }

    $og = [
        'og:type' => $seo['og_type'] ?? 'website',
        'og:site_name' => $seo['og_site_name'] ?? seo_site_name(),
        'og:title' => $seo['og_title'] ?? ($seo['title'] ?? ''),
        'og:description' => $seo['og_description'] ?? ($seo['description'] ?? ''),
        'og:url' => $seo['og_url'] ?? ($seo['canonical'] ?? ''),
        'og:image' => $seo['og_image'] ?? '',
        'og:image:alt' => $seo['og_image_alt'] ?? '',
        'og:image:width' => '1200',
        'og:image:height' => '630',
        'og:locale' => 'en_IN',
    ];
    foreach ($og as $property => $content) {
        if ((string) $content !== '') {
            $lines[] = '<meta property="' . seo_e($property) . '" content="' . seo_e($content) . '">';
        }
    }

    $twitter = [
        'twitter:card' => $seo['twitter_card'] ?? 'summary_large_image',
        'twitter:site' => $seo['twitter_site'] ?? SEO_TWITTER_HANDLE,
        'twitter:title' => $seo['twitter_title'] ?? ($seo['title'] ?? ''),
        'twitter:description' => $seo['twitter_description'] ?? ($seo['description'] ?? ''),
        'twitter:image' => $seo['twitter_image'] ?? ($seo['og_image'] ?? ''),
        'twitter:image:alt' => $seo['og_image_alt'] ?? '',
    ];
    foreach ($twitter as $name => $content) {
        if ((string) $content !== '') {
            $lines[] = '<meta name="' . seo_e($name) . '" content="' . seo_e($content) . '">';
        }
    }

    if (!empty($seo['schema_jsonld'])) {
        $lines[] = '<script type="application/ld+json">' . $seo['schema_jsonld'] . '</script>';
    }

    return implode("\n", $lines) . "\n";
}

/* --------------------------------------------------------------- OG images */

/** XML-escape text for SVG content/attributes. */
function og_xml_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Wrap a title into at most $maxLines lines of ~$perLine characters
 * (word-aware, ellipsis on overflow) for the OG card.
 *
 * @return string[]
 */
function og_wrap_title(string $title, int $perLine = 26, int $maxLines = 3): array
{
    $title = trim((string) preg_replace('/\s+/u', ' ', $title));
    if ($title === '') {
        return [seo_site_name()];
    }
    $lines = [];
    $current = '';
    foreach (explode(' ', $title) as $word) {
        $candidate = $current === '' ? $word : $current . ' ' . $word;
        if (mb_strlen($candidate) <= $perLine || $current === '') {
            $current = $candidate;
            continue;
        }
        $lines[] = $current;
        $current = $word;
        if (count($lines) === $maxLines) {
            break;
        }
    }
    if (count($lines) < $maxLines && $current !== '') {
        $lines[] = $current;
    }
    // Ellipsis when words were dropped.
    $joined = implode(' ', $lines);
    if (mb_strlen($joined) < mb_strlen($title) && $lines !== []) {
        $last = count($lines) - 1;
        $lines[$last] = rtrim(mb_substr($lines[$last], 0, $perLine - 1)) . '…';
    }
    return $lines;
}

/**
 * Dynamic Open Graph card: 1200x630 pure-black SVG, white text,
 * site-name branding (seo_site_name()). Title/subtitle are XML-escaped.
 */
function og_svg(string $title, string $subtitle = ''): string
{
    $title = seo_brand_replace($title);
    $subtitle = seo_brand_replace($subtitle);
    $lines = og_wrap_title($title);
    $fontSize = count($lines) >= 3 ? 58 : 68;
    $lineHeight = (int) round($fontSize * 1.18);
    $blockHeight = $lineHeight * count($lines);
    $startY = (int) round((630 - $blockHeight) / 2) + $fontSize - 70;

    $tspans = '';
    foreach ($lines as $i => $line) {
        $dy = $i === 0 ? '0' : (string) $lineHeight;
        $tspans .= '<tspan x="80" dy="' . $dy . '">' . og_xml_escape($line) . '</tspan>';
    }
    $subtitleY = $startY + $blockHeight + 18;
    $subtitleSvg = $subtitle !== ''
        ? '<text x="80" y="' . $subtitleY . '" font-family="ui-monospace, SFMono-Regular, Menlo, Consolas, monospace" font-size="30" fill="#a3a3a3">'
            . og_xml_escape(mb_strlen($subtitle) > 56 ? mb_substr($subtitle, 0, 55) . '…' : $subtitle) . '</text>'
        : '';

    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="630" viewBox="0 0 1200 630" role="img" aria-label="'
        . og_xml_escape(seo_brand_replace($title) . ' — ' . seo_site_name()) . '">' . "\n"
        . '<rect width="1200" height="630" fill="#000000"/>' . "\n"
        . '<rect x="0" y="0" width="1200" height="8" fill="#ffffff"/>' . "\n"
        . '<rect x="79" y="79" width="1042" height="472" fill="none" stroke="#262626" stroke-width="2"/>' . "\n"
        . '<text x="80" y="140" font-family="ui-monospace, SFMono-Regular, Menlo, Consolas, monospace" font-size="26" letter-spacing="4" fill="#ffffff">' . og_xml_escape(mb_strtoupper(seo_site_name())) . '</text>' . "\n"
        . '<text x="80" y="' . $startY . '" font-family="Inter, system-ui, -apple-system, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif" font-size="'
        . $fontSize . '" font-weight="700" fill="#ffffff">' . $tspans . '</text>' . "\n"
        . $subtitleSvg . "\n"
        . '<text x="80" y="580" font-family="ui-monospace, SFMono-Regular, Menlo, Consolas, monospace" font-size="24" fill="#737373">its2pawan.us.ci/ai-builder</text>' . "\n"
        . '<circle cx="1080" cy="545" r="34" fill="none" stroke="#ffffff" stroke-width="3"/>' . "\n"
        . '<text x="1080" y="558" text-anchor="middle" font-family="ui-monospace, Menlo, Consolas, monospace" font-size="30" font-weight="700" fill="#ffffff">IP</text>' . "\n"
        . '</svg>' . "\n";
}

/**
 * Serve the OG card for a registry page key (route: /og/{page}.svg).
 * Unknown keys fall back to the home card. Sends headers and echoes SVG;
 * the caller should exit afterwards.
 */
function og_image_response(string $page): void
{
    $registry = seo_registry();
    $entry = $registry[$page] ?? $registry['home'];
    // Card headline: short part of the title before the brand suffix.
    $headline = trim((string) preg_replace('/\s*[|—].*$/u', '', $entry['title']));
    if ($headline === '' || strcasecmp($headline, seo_site_name()) === 0 || strcasecmp($headline, SEO_LEGACY_SITE_NAME) === 0) {
        $headline = $page === 'home' || !isset($registry[$page])
            ? 'Describe It. Build It. Ship It.'
            : ucwords(str_replace('-', ' ', $page));
    }
    $svg = og_svg($headline, $entry['subtitle']);

    if (!headers_sent()) {
        header('Content-Type: image/svg+xml; charset=UTF-8');
        header('Cache-Control: public, max-age=86400');
        header('Content-Length: ' . strlen($svg));
    }
    echo $svg;
}

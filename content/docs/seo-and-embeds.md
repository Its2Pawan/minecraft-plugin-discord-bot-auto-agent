# SEO and Embeds

How Its2Pawan AI Builder handles search engines and social link previews:
meta tags, Open Graph, Twitter cards, JSON-LD structured data and the
dynamic share images. Everything lives in `src/seo.php` — no plugins, no
Composer packages.

## The short version

- Every public page has a unique title, description and keywords in one
  registry (`seo_registry()` in `src/seo.php`).
- The layout prints the full tag block with `render_seo_tags(page_seo($key))`.
- Share images are generated per page as 1200×630 black SVG cards at
  `/og/{page}.svg`, with `public/assets/og-default.svg` as the static
  fallback.
- Canonical and Open Graph URLs are built from the `APP_URL` environment
  variable. If it is not set, they fall back to
  `https://its2pawan.us.ci/ai-builder` — keep `APP_URL` in `.env` in sync
  with the real deployment URL, or search engines will canonicalise to the
  wrong address.

## Page keys

`seo_registry()` knows these keys, each with its own title, description,
keywords, Open Graph type, canonical path and OG-card subtitle:

| Key | Path | OG type | Indexed |
| --- | --- | --- | --- |
| `home` | `/` | website | yes |
| `about` | `/about` | profile | yes |
| `features` | `/features` | website | yes |
| `pricing` | `/pricing` | website | yes |
| `contact` | `/contact` | website | yes |
| `docs` | `/docs` | website | yes |
| `blog` | `/blog` | website | yes |
| `legal` | `/legal` | website | yes |
| `terms` | `/legal/terms` | article | yes |
| `privacy` | `/legal/privacy` | article | yes |
| `refund` | `/legal/refund` | article | yes |
| `cookies` | `/legal/cookies` | article | yes |
| `acceptable-use` | `/legal/acceptable-use` | article | yes |
| `builder` | `/builder` | website | no (`noindex`) |
| `login` | `/login` | website | no (`noindex`) |
| `register` | `/register` | website | no (`noindex`) |

App screens (`builder`, `login`, `register`) are `noindex, nofollow` on
purpose — they are workspace UI, not landing pages.

## Using it in a page

```php
$seo = page_seo('pricing');
echo render_seo_tags($seo);   // inside <head>
```

`page_seo($key, $overrides)` returns an array with `title`, `description`,
`keywords`, `canonical`, `robots`, `og_*`, `twitter_*`, `schema` and
`schema_jsonld`. `render_seo_tags()` prints the escaped HTML block:
`<title>`, description, keywords, robots, author, theme-color, canonical,
Open Graph (`og:type`, `og:site_name`, `og:title`, `og:description`,
`og:url`, `og:image` + size/alt, `og:locale`), Twitter
`summary_large_image` card, and the JSON-LD `<script>`.

Overrides win over the registry — use them for dynamic pages:

```php
// A blog post
$seo = page_seo('blog', [
    'title'       => 'How the Discord Bot Generator Works | Its2Pawan AI Builder',
    'description' => 'Inside the generator: prompts, templates and packaging.',
    'path'        => '/blog/how-the-discord-bot-generator-works',
    'breadcrumbs' => [
        ['name' => 'Home', 'path' => '/'],
        ['name' => 'Blog', 'path' => '/blog'],
        ['name' => 'How the Discord Bot Generator Works'],
    ],
]);

// Pricing with real plan rows (offers come from the database, never invented)
$seo = page_seo('pricing', ['offers' => $plans]);
```

Supported overrides: `title`, `description`, `keywords`, `type`, `path`,
`canonical`, `image` / `og_image`, `og_title`, `og_description`,
`twitter_title`, `twitter_description`, `twitter_image`, `robots`,
`subtitle`, `offers` (pricing), `faqs`, `breadcrumbs`, `schema` (replace
the default structured data) and `schema_extra` (append to it).

## Structured data (JSON-LD)

Default schema per page, built by the `schema_*` helpers in `src/seo.php`:

- `home` — `WebSite` + `Organization` graph (`schema_website()`).
- `about` — `AboutPage` (`schema_about()`).
- `pricing` — `Product` with offers (`schema_product($offers)`) plus the
  billing `FAQPage` (`schema_faq()`). Offers are only emitted for plan
  rows that carry a real price (`price_inr` or `price`); unpriced plans
  produce no offer, so the markup never advertises a fake price.
- `blog`, `docs` and the legal pages — `Article` (`schema_article()`).
- Every indexed inner page also gets a `BreadcrumbList`
  (`schema_breadcrumb()`).

Validate changes with Google's Rich Results Test or the Schema Markup
Validator before deploying — invalid JSON-LD is ignored by search engines,
not penalised, but it also does nothing for you.

## Share images (Open Graph / embeds)

Each page key has a generated card:

```
GET /og/home.svg
GET /og/pricing.svg
GET /og/terms.svg
```

The route calls `og_image_response($page)`, which renders `og_svg($title,
$subtitle)` — a 1200×630 pure-black SVG with white text and Its2Pawan AI
Builder branding — and serves it as `image/svg+xml` with a one-day cache.
Unknown keys fall back to the home card. The static fallback at
`/assets/og-default.svg` is used where a fixed image is needed (for
example the Organization logo in structured data).

One honest caveat: some social platforms (notably older Facebook/X
crawlers) do not render SVG `og:image`s and will show no preview image.
Discord, Telegram and most modern crawlers handle SVG fine. If a platform
matters enough, export the same card as PNG (1200×630) and pass it via the
`og_image` override for those pages.

## Embedding a page elsewhere

To embed a link preview in your own site or docs, the Open Graph tags do
the work automatically — just link the canonical URL. For a manual card,
use the page's OG image:

```html
<a href="https://its2pawan.us.ci/ai-builder/pricing">
  <img src="https://its2pawan.us.ci/ai-builder/og/pricing.svg"
       alt="Pricing — Its2Pawan AI Builder" width="1200" height="630">
</a>
```

## Checklist when adding a page

1. Add a registry entry in `seo_registry()` with a unique title (under
   ~60 characters), description (under ~155 characters) and keywords.
2. Pass the new key to `page_seo()` from the controller/layout.
3. Check `/og/{key}.svg` renders and the title fits the card.
4. Confirm the canonical URL matches the real route and `APP_URL`.
5. Run the page through a rich-results / OG debugger once after deploy.

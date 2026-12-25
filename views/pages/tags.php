<?php
/**
 * Tag cloud. Expects: $tags (all_tags_with_counts() shape), $max_count.
 */
$tags = $tags ?? [];
$maxCount = max(1, (int) ($max_count ?? 1));
?>
<section class="hero"><div class="container">
<p class="eyebrow">Tags</p>
<h1>Browse by topic</h1>
<p class="muted">Every tag across projects, documentation and the blog. Bigger tag, more content behind it.</p>
</div></section>

<section class="section"><div class="container">
<?php if ($tags): ?>
<div class="card">
<p style="line-height:2.6" aria-label="All tags">
<?php foreach ($tags as $tag): ?>
<?php $scale = 0.85 + 0.9 * ((int) $tag['total_count'] / $maxCount); ?>
<a class="badge" style="font-size:<?= e(number_format($scale, 2, '.', '')) ?>rem;padding:6px 14px" href="/tags/<?= e($tag['slug']) ?>"><?= e($tag['name']) ?> · <?= e((string) (int) $tag['total_count']) ?></a>
<?php endforeach; ?>
</p>
</div>

<div class="grid grid-3">
<?php foreach ($tags as $tag): ?>
<article class="card">
<h2><a href="/tags/<?= e($tag['slug']) ?>"><?= e($tag['name']) ?></a></h2>
<p class="muted">
<?= e((string) (int) $tag['project_count']) ?> project(s) ·
<?= e((string) (int) $tag['doc_count']) ?> doc(s) ·
<?= e((string) (int) $tag['blog_count']) ?> post(s)
</p>
<p><a class="btn btn-ghost" href="/tags/<?= e($tag['slug']) ?>">View tag</a></p>
</article>
<?php endforeach; ?>
</div>
<?php else: ?>
<div class="empty-state">
<h3>No tags yet</h3>
<p class="muted">Tags appear here once projects, docs or blog posts are tagged. Start with the guides instead.</p>
<p><a class="btn" href="/docs">Read the docs</a> <a class="btn btn-ghost" href="/blog">Read the blog</a></p>
</div>
<?php endif; ?>
</div></section>

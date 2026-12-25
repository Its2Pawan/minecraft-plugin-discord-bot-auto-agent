<?php
/**
 * Blog index. Expects: $posts (blog_posts()), $tags (used blog tags).
 */
$posts = $posts ?? [];
$tags = $tags ?? [];
?>
<section class="hero"><div class="container">
<p class="eyebrow">Blog</p>
<h1>Guides from the builder's desk</h1>
<p class="muted">Paper plugins, Discord bots, your own API keys — practical notes on building real projects with Its2Pawan AI Builder.</p>
</div></section>

<section class="section"><div class="container">
<?php if ($tags): ?>
<p aria-label="Blog tags">
<?php foreach ($tags as $tag): ?>
<a class="badge" href="/tags/<?= e($tag['slug']) ?>"><?= e($tag['name']) ?> · <?= e((string) (int) ($tag['blog_count'] ?? 0)) ?></a>
<?php endforeach; ?>
<a class="badge" href="/tags">All tags</a>
</p>
<?php endif; ?>

<?php if ($posts): ?>
<div class="grid grid-2">
<?php foreach ($posts as $post): ?>
<article class="card">
<p class="muted"><time datetime="<?= e($post['date']) ?>"><?= e($post['date_label']) ?></time> · <?= e((string) (int) $post['reading_minutes']) ?> min read</p>
<h2><a href="/blog/<?= e($post['slug']) ?>"><?= e($post['title']) ?></a></h2>
<?php if (!empty($post['description'])): ?><p class="muted"><?= e($post['description']) ?></p><?php endif; ?>
<?php if (!empty($post['tags'])): ?>
<p>
<?php foreach ($post['tags'] as $tag): ?>
<a class="badge" href="/tags/<?= e($tag['slug']) ?>"><?= e($tag['name']) ?></a>
<?php endforeach; ?>
</p>
<?php endif; ?>
<p><a class="btn btn-ghost" href="/blog/<?= e($post['slug']) ?>">Read post</a></p>
</article>
<?php endforeach; ?>
</div>
<?php else: ?>
<div class="empty-state">
<h3>No posts yet</h3>
<p class="muted">The first guides are being written. Meanwhile, the documentation covers getting started, Paper plugins and Discord bots.</p>
<p><a class="btn" href="/docs">Read the docs</a> <a class="btn btn-ghost" href="/register">Start building</a></p>
</div>
<?php endif; ?>
</div></section>

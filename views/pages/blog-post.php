<?php
/**
 * Single blog post. Expects: $post (blog_post()), $html (rendered
 * Markdown), $related (other posts sharing a tag).
 */
$post = $post ?? ['title' => 'Blog post', 'slug' => '', 'date' => '', 'date_label' => '', 'reading_minutes' => 1, 'tags' => [], 'description' => ''];
$related = $related ?? [];
?>
<section class="section"><div class="container">
<p class="eyebrow">Blog</p>
<h1><?= e($post['title']) ?></h1>
<p class="muted">
<?php if (!empty($post['date'])): ?><time datetime="<?= e($post['date']) ?>"><?= e($post['date_label']) ?></time> · <?php endif; ?>
<?= e((string) (int) ($post['reading_minutes'] ?? 1)) ?> min read · by Its2Pawan
</p>
<?php if (!empty($post['tags'])): ?>
<p aria-label="Post tags">
<?php foreach ($post['tags'] as $tag): ?>
<a class="badge" href="/tags/<?= e($tag['slug']) ?>"><?= e($tag['name']) ?></a>
<?php endforeach; ?>
</p>
<?php endif; ?>

<article class="card markdown-body">
<?= $html ?? '<p class="muted">This post is empty right now.</p>' ?>
</article>

<p><a class="btn btn-ghost" href="/blog">← All posts</a> <a class="btn" href="/register">Start building</a></p>

<?php if ($related): ?>
<h2>Related posts</h2>
<div class="grid grid-3">
<?php foreach ($related as $other): ?>
<article class="card">
<p class="muted"><time datetime="<?= e($other['date']) ?>"><?= e($other['date_label']) ?></time> · <?= e((string) (int) $other['reading_minutes']) ?> min read</p>
<h3><a href="/blog/<?= e($other['slug']) ?>"><?= e($other['title']) ?></a></h3>
<?php if (!empty($other['description'])): ?><p class="muted"><?= e($other['description']) ?></p><?php endif; ?>
<p><a class="btn btn-ghost" href="/blog/<?= e($other['slug']) ?>">Read post</a></p>
</article>
<?php endforeach; ?>
</div>
<?php endif; ?>
</div></section>

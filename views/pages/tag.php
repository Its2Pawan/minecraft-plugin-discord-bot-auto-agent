<?php
/**
 * One tag: its projects, docs and blog posts.
 * Expects: $tag, $projects, $docs, $posts.
 */
$tag = $tag ?? ['slug' => '', 'name' => 'Tag'];
$projects = $projects ?? [];
$docs = $docs ?? [];
$posts = $posts ?? [];
$total = count($projects) + count($docs) + count($posts);
?>
<section class="hero"><div class="container">
<p class="eyebrow">Tag</p>
<h1><?= e($tag['name']) ?></h1>
<p class="muted"><?= e((string) $total) ?> item(s) tagged <?= e($tag['name']) ?> — projects, documentation and blog posts.</p>
<p><a class="badge" href="/tags">← All tags</a></p>
</div></section>

<section class="section"><div class="container">
<?php if ($total === 0): ?>
<div class="empty-state">
<h3>Nothing tagged <?= e($tag['name']) ?> yet</h3>
<p class="muted">This tag exists but has no projects, docs or posts yet. Build something and tag it, or browse the other topics.</p>
<p><a class="btn" href="/register">Start building</a> <a class="btn btn-ghost" href="/tags">All tags</a></p>
</div>
<?php endif; ?>

<?php if ($posts): ?>
<h2>Blog posts</h2>
<div class="grid grid-2">
<?php foreach ($posts as $post): ?>
<article class="card">
<p class="muted"><time datetime="<?= e($post['date']) ?>"><?= e($post['date_label']) ?></time> · <?= e((string) (int) $post['reading_minutes']) ?> min read</p>
<h3><a href="/blog/<?= e($post['slug']) ?>"><?= e($post['title']) ?></a></h3>
<?php if (!empty($post['description'])): ?><p class="muted"><?= e($post['description']) ?></p><?php endif; ?>
<p><a class="btn btn-ghost" href="/blog/<?= e($post['slug']) ?>">Read post</a></p>
</article>
<?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($docs): ?>
<h2>Documentation</h2>
<div class="grid grid-2">
<?php foreach ($docs as $doc): ?>
<article class="card">
<h3><a href="/docs/<?= e($doc['slug']) ?>"><?= e($doc['title']) ?></a></h3>
<?php if (!empty($doc['description'])): ?><p class="muted"><?= e($doc['description']) ?></p><?php endif; ?>
<p><a class="btn btn-ghost" href="/docs/<?= e($doc['slug']) ?>">Read guide</a></p>
</article>
<?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($projects): ?>
<h2>Projects</h2>
<div class="grid grid-3">
<?php foreach ($projects as $project): ?>
<article class="card">
<h3><?= e($project['name'] ?? 'Untitled project') ?></h3>
<p>
<span class="badge"><?= e($project['type'] ?? 'project') ?></span>
<span class="badge"><?= e($project['status'] ?? 'draft') ?></span>
</p>
<p class="muted">
<?php if (!empty($project['username'])): ?>by <?= e($project['username']) ?> · <?php endif; ?>
<?= e(substr((string) ($project['created_at'] ?? ''), 0, 10)) ?>
</p>
</article>
<?php endforeach; ?>
</div>
<?php endif; ?>
</div></section>

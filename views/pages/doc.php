<?php $doc = $doc ?? ['title' => 'Guide', 'slug' => '']; $docs = $docs ?? []; ?>
<section class="section"><div class="container">
<div class="grid grid-2">
<article class="card doc-content">
<?= $html ?? '<p class="muted">This guide is empty right now.</p>' ?>
</article>
<aside>
<div class="card">
<h3>All guides</h3>
<?php if ($docs): ?>
<ul>
<?php foreach ($docs as $d): ?>
<li><?php if ($d['slug'] === $doc['slug']): ?><strong aria-current="page"><?= e($d['title']) ?></strong><?php else: ?><a href="/docs/<?= e($d['slug']) ?>"><?= e($d['title']) ?></a><?php endif; ?></li>
<?php endforeach; ?>
</ul>
<?php else: ?>
<p class="muted">No other guides yet.</p>
<?php endif; ?>
<p><a class="btn" href="/register">Start building</a></p>
<p class="muted">Stuck? Email <a href="mailto:support@rozhost.in">support@rozhost.in</a>.</p>
</div>
</aside>
</div>
</div></section>

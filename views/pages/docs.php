<?php $docs = $docs ?? []; ?>
<section class="hero"><div class="container">
<p class="eyebrow">Documentation</p>
<h1>Guides that get you shipping</h1>
<p class="muted">Short, practical guides for your first build, Paper plugins, Discord bots, and how credits work.</p>
</div></section>

<section class="section"><div class="container">
<?php if ($docs): ?>
<div class="grid grid-2">
<?php foreach ($docs as $doc): ?>
<article class="card">
<h2><a href="/docs/<?= e($doc['slug']) ?>"><?= e($doc['title']) ?></a></h2>
<?php if (!empty($doc['description'])): ?><p class="muted"><?= e($doc['description']) ?></p><?php endif; ?>
<p><a class="btn btn-ghost" href="/docs/<?= e($doc['slug']) ?>">Read guide</a></p>
</article>
<?php endforeach; ?>
</div>
<?php else: ?>
<div class="card">
<h2>No guides published yet</h2>
<p class="muted">Documentation is being written. In the meantime, email <a href="mailto:support@rozhost.in">support@rozhost.in</a> with your question and we will help directly.</p>
<p><a class="btn" href="/contact">Contact support</a></p>
</div>
<?php endif; ?>
</div></section>

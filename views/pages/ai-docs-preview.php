<?php
/**
 * AI Doc preview (pure black theme).
 * Expects: $doc (row like ai-docs list), $content (raw text),
 *          $rendered_html (markdown renderer output — already escaped,
 *          echoed raw; it is the ONLY raw echo on this page),
 *          $chunks_count. Optional: $user (for admin detection).
 * Mutation forms POST /ai-docs/{id}/toggle|delete|reindex, or
 * /admin/ai-docs/{id}/... for a global doc viewed by an admin.
 */
$doc = $doc ?? [];
$content = (string) ($content ?? '');
$rendered_html = (string) ($rendered_html ?? '');
$chunks_count = (int) ($chunks_count ?? 0);
$viewer = $user ?? (function_exists('current_user') ? current_user() : null);
$is_admin = !empty($is_admin) || (($viewer['role'] ?? '') === 'admin');
$is_global = !empty($doc['is_global']) || ($doc['scope'] ?? '') === 'global';
$can_mutate = !$is_global || $is_admin;
$base = ($is_global && $is_admin) ? '/admin/ai-docs' : '/ai-docs';
$back_url = $base;
$doc_id = (string) ($doc['id'] ?? '');

$fmt_size = static function ($bytes): string {
    $bytes = (int) $bytes;
    if ($bytes < 1024) { return $bytes . ' B'; }
    if ($bytes < 1048576) { return number_format($bytes / 1024, 1) . ' KB'; }
    return number_format($bytes / 1048576, 2) . ' MB';
};
$created = !empty($doc['created_at']) && ($ts = strtotime((string) $doc['created_at']))
    ? date('d M Y, H:i', $ts) : (string) ($doc['created_at'] ?? '');
$tags = is_array($doc['tags'] ?? null)
    ? array_values(array_filter(array_map('trim', $doc['tags'])))
    : array_values(array_filter(array_map('trim', explode(',', (string) ($doc['tags'] ?? '')))));
?>
<section class="section">
  <div class="container">
    <nav class="breadcrumbs" aria-label="Breadcrumb">
      <ol>
        <li><a href="/dashboard">Dashboard</a></li>
        <li><a href="<?= e($back_url) ?>"><?= $base === '/admin/ai-docs' ? 'Admin AI Docs' : 'AI Docs' ?></a></li>
        <li><span aria-current="page"><?= e($doc['title'] ?? 'Untitled') ?></span></li>
      </ol>
    </nav>

    <p class="eyebrow">AI Doc</p>
    <h1><?= e($doc['title'] ?? 'Untitled') ?></h1>

    <p>
      <?php if ($is_global): ?>
        <span class="badge">Global</span>
      <?php elseif (($doc['scope'] ?? 'user') === 'project'): ?>
        <span class="badge">Project<?= !empty($doc['project_id']) ? ' #' . e((string) $doc['project_id']) : '' ?></span>
      <?php else: ?>
        <span class="badge">User</span>
      <?php endif; ?>
      <?= !empty($doc['enabled'])
            ? '<span class="badge">Enabled</span>'
            : '<span class="badge">Disabled</span>' ?>
      <?php if (!empty($doc['source_type'])): ?><span class="badge"><?= e($doc['source_type']) ?></span><?php endif; ?>
      <?php foreach ($tags as $tag): ?><span class="badge"><?= e($tag) ?></span><?php endforeach; ?>
    </p>

    <div class="card">
      <dl class="ai-docs-meta">
        <?php if (!empty($doc['original_name'])): ?>
          <div><dt>Original file</dt><dd><?= e($doc['original_name']) ?></dd></div>
        <?php endif; ?>
        <div><dt>Size</dt><dd><?= e($fmt_size($doc['size_bytes'] ?? 0)) ?></dd></div>
        <div><dt>Characters</dt><dd><?= e(number_format((int) ($doc['char_count'] ?? strlen($content)))) ?></dd></div>
        <div><dt>AI chunks</dt><dd><?= e(number_format($chunks_count)) ?></dd></div>
        <div><dt>Added</dt><dd><?= e($created) ?></dd></div>
      </dl>
      <?php if ($is_global && !$is_admin): ?>
        <p class="muted small">Admin global doc — used by AI for everyone. Only an admin can change it.</p>
      <?php endif; ?>
      <div class="ai-docs-actions">
        <a class="btn btn-ghost" href="<?= e($back_url) ?>">← Back to AI Docs</a>
        <?php if ($can_mutate && $doc_id !== ''): ?>
          <form method="post" action="<?= e($base) ?>/<?= e($doc_id) ?>/toggle">
            <?= csrf_field() ?>
            <button class="btn btn-ghost" type="submit"><?= !empty($doc['enabled']) ? 'Disable' : 'Enable' ?></button>
          </form>
          <form method="post" action="<?= e($base) ?>/<?= e($doc_id) ?>/reindex">
            <?= csrf_field() ?>
            <button class="btn btn-ghost" type="submit">Reindex</button>
          </form>
          <form method="post" action="<?= e($base) ?>/<?= e($doc_id) ?>/delete"
                onsubmit="return confirm('Delete this AI doc? The AI will stop using it.')">
            <?= csrf_field() ?>
            <button class="btn btn-danger" type="submit">Delete</button>
          </form>
        <?php endif; ?>
      </div>
    </div>

    <h2>Preview</h2>
    <div class="card">
      <?php if (trim($rendered_html) !== ''): ?>
        <div class="markdown-body"><?= $rendered_html /* pre-escaped by markdown renderer */ ?></div>
      <?php else: ?>
        <p class="muted">Nothing to preview — no text was extracted from this doc yet.
          Try Reindex, or check that the source contains readable text
          (scanned / image-only PDFs extract little or no text).</p>
      <?php endif; ?>
    </div>

    <details>
      <summary>Raw extracted text</summary>
      <div>
        <pre class="ai-docs-raw"><?= e($content) ?></pre>
      </div>
    </details>
  </div>
</section>

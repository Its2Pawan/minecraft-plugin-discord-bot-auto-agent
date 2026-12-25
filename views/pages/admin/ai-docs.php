<?php
/**
 * Admin AI Docs — global knowledge docs (pure black theme).
 * Expects: $docs (global rows: id,title,tags,scope,source_type,original_name,
 *   size_bytes,char_count,enabled,created_at,is_global?,project_id).
 * Optional: $search, $max_mb, $extensions.
 * Forms: POST multipart /admin/ai-docs/upload (doc,title,tags,enabled),
 *   POST /admin/ai-docs/paste (title,tags,content),
 *   POST /admin/ai-docs/import-url (url,title,tags),
 *   POST /admin/ai-docs/{id}/toggle|delete|reindex
 */
$docs = $docs ?? [];
$search = (string) ($search ?? '');
$max_mb = $max_mb ?? 2;
$extensions = $extensions ?? ['txt', 'md', 'pdf', 'csv', 'json', 'log'];
if (is_string($extensions)) { $extensions = array_filter(array_map('trim', explode(',', $extensions))); }

$fmt_size = static function ($bytes): string {
    $bytes = (int) $bytes;
    if ($bytes < 1024) { return $bytes . ' B'; }
    if ($bytes < 1048576) { return number_format($bytes / 1024, 1) . ' KB'; }
    return number_format($bytes / 1048576, 2) . ' MB';
};
$fmt_date = static function ($value): string {
    $ts = $value ? strtotime((string) $value) : false;
    return $ts ? date('d M Y, H:i', $ts) : (string) ($value ?? '');
};
$tag_list = static function ($tags): array {
    if (is_array($tags)) { return array_values(array_filter(array_map('trim', $tags))); }
    return array_values(array_filter(array_map('trim', explode(',', (string) $tags))));
};
?>
<section class="section">
  <div class="container">
    <p class="eyebrow">Admin</p>
    <h1>Global AI Docs</h1>
    <p class="muted">
      Global docs sab users ke AI ko milte hain — enabled global docs are given to
      the AI as context for <strong>every</strong> user's builds, and they do not
      count against any user's quota. Users can read them but cannot change them.
    </p>
    <p class="muted small">
      Supported types: <?= e(implode(', ', array_map(static fn ($x) => '.' . ltrim((string) $x, '.'), $extensions))) ?>
      · max <?= e((string) $max_mb) ?> MB per file.
      PDF note: text-based PDFs work best — scanned / image-only PDFs may extract little or no text.
      Security note: files are checked for type and size; we do <strong>not</strong> claim
      virus scanning — only add files you trust, never secrets.
    </p>

    <div class="grid grid-3">
      <div class="card">
        <h2>Upload global file</h2>
        <form class="form" method="post" action="/admin/ai-docs/upload" enctype="multipart/form-data">
          <?= csrf_field() ?>
          <label for="admin-ai-doc-file">File (max <?= e((string) $max_mb) ?> MB)</label>
          <input id="admin-ai-doc-file" type="file" name="doc" required
                 accept="<?= e(implode(',', array_map(static fn ($x) => '.' . ltrim((string) $x, '.'), $extensions))) ?>">
          <label for="admin-ai-doc-upload-title">Title <span class="muted">(blank = file name)</span></label>
          <input id="admin-ai-doc-upload-title" type="text" name="title" maxlength="200" placeholder="e.g. Paper API basics">
          <label for="admin-ai-doc-upload-tags">Tags <span class="muted">(comma separated)</span></label>
          <input id="admin-ai-doc-upload-tags" type="text" name="tags" maxlength="300" placeholder="paper, api">
          <label>
            <input type="hidden" name="enabled_present" value="1"><input type="checkbox" name="enabled" value="1" checked>
            Enabled — give this doc to every user's AI
          </label>
          <button class="btn" type="submit">Upload global doc</button>
        </form>
      </div>

      <div class="card">
        <h2>Paste global text</h2>
        <form class="form" method="post" action="/admin/ai-docs/paste">
          <?= csrf_field() ?>
          <label for="admin-ai-doc-paste-title">Title</label>
          <input id="admin-ai-doc-paste-title" type="text" name="title" maxlength="200" required placeholder="e.g. Global build rules">
          <label for="admin-ai-doc-paste-tags">Tags <span class="muted">(comma separated)</span></label>
          <input id="admin-ai-doc-paste-tags" type="text" name="tags" maxlength="300" placeholder="rules, style">
          <label for="admin-ai-doc-paste-content">Content</label>
          <textarea id="admin-ai-doc-paste-content" name="content" rows="8" required
                    placeholder="Paste markdown or plain text here…"></textarea>
          <button class="btn" type="submit">Save global doc</button>
        </form>
      </div>

      <div class="card">
        <h2>Import global URL</h2>
        <form class="form" method="post" action="/admin/ai-docs/import-url">
          <?= csrf_field() ?>
          <label for="admin-ai-doc-url">URL</label>
          <input id="admin-ai-doc-url" type="url" name="url" required placeholder="https://example.com/docs/page">
          <label for="admin-ai-doc-url-title">Title <span class="muted">(blank = page title)</span></label>
          <input id="admin-ai-doc-url-title" type="text" name="title" maxlength="200" placeholder="e.g. Library docs">
          <label for="admin-ai-doc-url-tags">Tags <span class="muted">(comma separated)</span></label>
          <input id="admin-ai-doc-url-tags" type="text" name="tags" maxlength="300" placeholder="docs, reference">
          <button class="btn" type="submit">Import global URL</button>
        </form>
        <p class="muted small">Only import pages you have the right to use. Reindex a doc to refresh it.</p>
      </div>
    </div>

    <h2>Global docs (<?= e((string) count($docs)) ?>)</h2>
    <form class="form ai-docs-search" method="get" action="/admin/ai-docs" role="search">
      <label for="admin-ai-docs-q">Search global docs</label>
      <div class="ai-docs-search-row">
        <input id="admin-ai-docs-q" type="search" name="q" value="<?= e($search) ?>"
               placeholder="Search by title or tag…">
        <button class="btn btn-ghost" type="submit">Search</button>
        <?php if ($search !== ''): ?><a class="btn btn-ghost" href="/admin/ai-docs">Clear</a><?php endif; ?>
      </div>
    </form>

    <?php if ($docs === []): ?>
      <div class="card empty-state">
        <h3><?= $search !== '' ? 'No global docs match your search' : 'No global AI docs yet' ?></h3>
        <p><?= $search !== ''
            ? 'Try a different title or tag, or clear the search.'
            : 'Add one above — it will be given to every user\'s AI as context.' ?></p>
      </div>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr><th>Doc</th><th>Scope</th><th>Status</th><th>Size</th><th>Added</th><th>Actions</th></tr>
          </thead>
          <tbody>
          <?php foreach ($docs as $doc): ?>
            <tr>
              <td>
                <a href="/ai-docs/<?= e((string) $doc['id']) ?>"><strong><?= e($doc['title'] ?? 'Untitled') ?></strong></a>
                <?php if (!empty($doc['source_type'])): ?><span class="badge"><?= e($doc['source_type']) ?></span><?php endif; ?>
                <?php if (!empty($doc['original_name'])): ?><br><span class="muted small"><?= e($doc['original_name']) ?></span><?php endif; ?>
                <?php foreach ($tag_list($doc['tags'] ?? '') as $tag): ?>
                  <span class="badge"><?= e($tag) ?></span>
                <?php endforeach; ?>
              </td>
              <td><span class="badge">Global</span></td>
              <td><?= !empty($doc['enabled'])
                    ? '<span class="badge">Enabled</span>'
                    : '<span class="badge">Disabled</span>' ?></td>
              <td>
                <?= e($fmt_size($doc['size_bytes'] ?? 0)) ?>
                <?php if (!empty($doc['char_count'])): ?><br><span class="muted small"><?= e(number_format((int) $doc['char_count'])) ?> chars</span><?php endif; ?>
              </td>
              <td class="muted"><?= e($fmt_date($doc['created_at'] ?? '')) ?></td>
              <td>
                <div class="ai-docs-actions">
                  <form method="post" action="/admin/ai-docs/<?= e((string) $doc['id']) ?>/toggle">
                    <?= csrf_field() ?>
                    <button class="btn btn-ghost" type="submit"><?= !empty($doc['enabled']) ? 'Disable' : 'Enable' ?></button>
                  </form>
                  <form method="post" action="/admin/ai-docs/<?= e((string) $doc['id']) ?>/reindex">
                    <?= csrf_field() ?>
                    <button class="btn btn-ghost" type="submit">Reindex</button>
                  </form>
                  <form method="post" action="/admin/ai-docs/<?= e((string) $doc['id']) ?>/delete"
                        onsubmit="return confirm('Delete this global AI doc? Every user\'s AI will stop using it.')">
                    <?= csrf_field() ?>
                    <button class="btn btn-danger" type="submit">Delete</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</section>

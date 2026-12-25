<?php
/**
 * AI Docs — user's knowledge docs for the AI builder (pure black theme).
 * Expects: $user, $docs (rows: id,title,tags,scope,source_type,original_name,
 *   size_bytes,char_count,enabled,created_at,is_global?,project_id),
 *   $search, $quota, $used, $projects, $max_mb, $extensions
 * Forms: POST multipart /ai-docs/upload (doc,title,tags,scope,project_id,enabled),
 *   POST /ai-docs/paste (title,tags,scope,project_id,content),
 *   POST /ai-docs/import-url (url,title,tags,scope,project_id),
 *   GET /ai-docs?q=..., POST /ai-docs/{id}/toggle|delete|reindex
 */
$docs = $docs ?? [];
$search = (string) ($search ?? '');
$quota = (int) ($quota ?? 0);
$used = (int) ($used ?? 0);
$projects = $projects ?? [];
$max_mb = $max_mb ?? 2;
$extensions = $extensions ?? ['txt', 'md', 'pdf', 'csv', 'json', 'log'];
if (is_string($extensions)) { $extensions = array_filter(array_map('trim', explode(',', $extensions))); }
$quota_pct = $quota > 0 ? min(100, (int) round($used / $quota * 100)) : 0;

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
$scope_fields = static function (string $prefix) use ($projects): void {
    ?>
    <label for="<?= e($prefix) ?>-scope">Scope</label>
    <select id="<?= e($prefix) ?>-scope" name="scope">
      <option value="user">All my builds (user)</option>
      <option value="project">One project only</option>
    </select>
    <label for="<?= e($prefix) ?>-project">Project <span class="muted">(only for project scope)</span></label>
    <select id="<?= e($prefix) ?>-project" name="project_id">
      <option value="">— No project —</option>
      <?php foreach ($projects as $project): ?>
        <option value="<?= e((string) ($project['id'] ?? '')) ?>"><?= e($project['name'] ?? $project['title'] ?? ('Project #' . ($project['id'] ?? ''))) ?></option>
      <?php endforeach; ?>
    </select>
    <?php
};
?>
<section class="section">
  <div class="container">
    <p class="eyebrow">AI Docs</p>
    <h1>Teach the AI your docs</h1>
    <p class="muted">
      Upload docs, paste text or import a URL — enabled docs are given to the AI
      as context when it builds for you. Scope <strong>user</strong> = every build,
      <strong>project</strong> = only that project.
    </p>

    <div class="card">
      <h2>Your quota</h2>
      <p class="muted">
        <strong><?= e((string) $used) ?> / <?= e((string) $quota) ?></strong> docs used
        <?php if (!empty($user['plan'])): ?>· Plan: <span class="badge"><?= e(ucfirst((string) $user['plan'])) ?></span><?php endif; ?>
      </p>
      <div class="ai-docs-quota" role="progressbar" aria-valuemin="0"
           aria-valuemax="<?= e((string) max($quota, 1)) ?>" aria-valuenow="<?= e((string) $used) ?>"
           aria-label="AI Docs quota used">
        <div class="ai-docs-quota-fill" style="width:<?= e((string) $quota_pct) ?>%"></div>
      </div>
      <p class="muted small">Plan quota: Free = 5 docs · Pro = 50 docs · Studio = 200 docs.
        Admin global docs do not count against your quota.</p>
      <p class="muted small">
        Supported types: <?= e(implode(', ', array_map(static fn ($x) => '.' . ltrim((string) $x, '.'), $extensions))) ?>
        · max <?= e((string) $max_mb) ?> MB per file.
        PDF note: text-based PDFs work best — scanned / image-only PDFs may extract little or no text.
      </p>
      <p class="muted small">
        Security note: files are checked for type and size and stored as text for AI
        context. We do <strong>not</strong> claim virus scanning — only upload files you
        trust, and never upload passwords, API keys or other secrets.
      </p>
    </div>

    <div class="grid grid-3">
      <div class="card">
        <h2>Upload a file</h2>
        <form class="form" method="post" action="/ai-docs/upload" enctype="multipart/form-data">
          <?= csrf_field() ?>
          <label for="ai-doc-file">File (max <?= e((string) $max_mb) ?> MB)</label>
          <input id="ai-doc-file" type="file" name="doc" required
                 accept="<?= e(implode(',', array_map(static fn ($x) => '.' . ltrim((string) $x, '.'), $extensions))) ?>">
          <label for="ai-doc-upload-title">Title <span class="muted">(blank = file name)</span></label>
          <input id="ai-doc-upload-title" type="text" name="title" maxlength="200" placeholder="e.g. My API reference">
          <label for="ai-doc-upload-tags">Tags <span class="muted">(comma separated)</span></label>
          <input id="ai-doc-upload-tags" type="text" name="tags" maxlength="300" placeholder="api, paper, config">
          <?php $scope_fields('ai-doc-upload'); ?>
          <label>
            <input type="hidden" name="enabled_present" value="1"><input type="checkbox" name="enabled" value="1" checked>
            Enabled — give this doc to the AI
          </label>
          <button class="btn" type="submit">Upload doc</button>
        </form>
      </div>

      <div class="card">
        <h2>Paste text</h2>
        <form class="form" method="post" action="/ai-docs/paste">
          <?= csrf_field() ?>
          <label for="ai-doc-paste-title">Title</label>
          <input id="ai-doc-paste-title" type="text" name="title" maxlength="200" required placeholder="e.g. House style rules">
          <label for="ai-doc-paste-tags">Tags <span class="muted">(comma separated)</span></label>
          <input id="ai-doc-paste-tags" type="text" name="tags" maxlength="300" placeholder="style, rules">
          <?php $scope_fields('ai-doc-paste'); ?>
          <label for="ai-doc-paste-content">Content</label>
          <textarea id="ai-doc-paste-content" name="content" rows="8" required
                    placeholder="Paste markdown or plain text here…"></textarea>
          <button class="btn" type="submit">Save doc</button>
        </form>
      </div>

      <div class="card">
        <h2>Import from URL</h2>
        <form class="form" method="post" action="/ai-docs/import-url">
          <?= csrf_field() ?>
          <label for="ai-doc-url">URL</label>
          <input id="ai-doc-url" type="url" name="url" required placeholder="https://example.com/docs/page">
          <label for="ai-doc-url-title">Title <span class="muted">(blank = page title)</span></label>
          <input id="ai-doc-url-title" type="text" name="title" maxlength="200" placeholder="e.g. Library docs">
          <label for="ai-doc-url-tags">Tags <span class="muted">(comma separated)</span></label>
          <input id="ai-doc-url-tags" type="text" name="tags" maxlength="300" placeholder="docs, reference">
          <?php $scope_fields('ai-doc-url'); ?>
          <button class="btn" type="submit">Import URL</button>
        </form>
        <p class="muted small">Only import pages you have the right to use. The page text is
          stored as a doc; reindex later to refresh it.</p>
      </div>
    </div>

    <h2>Your docs</h2>
    <form class="form ai-docs-search" method="get" action="/ai-docs" role="search">
      <label for="ai-docs-q">Search docs</label>
      <div class="ai-docs-search-row">
        <input id="ai-docs-q" type="search" name="q" value="<?= e($search) ?>"
               placeholder="Search by title or tag…">
        <button class="btn btn-ghost" type="submit">Search</button>
        <?php if ($search !== ''): ?><a class="btn btn-ghost" href="/ai-docs">Clear</a><?php endif; ?>
      </div>
    </form>

    <?php if ($docs === []): ?>
      <div class="card empty-state">
        <h3><?= $search !== '' ? 'No docs match your search' : 'No AI docs yet' ?></h3>
        <p><?= $search !== ''
            ? 'Try a different title or tag, or clear the search.'
            : 'Upload a file, paste text or import a URL above — the AI will use enabled docs as context in your builds.' ?></p>
      </div>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead>
            <tr><th>Doc</th><th>Scope</th><th>Status</th><th>Size</th><th>Added</th><th>Actions</th></tr>
          </thead>
          <tbody>
          <?php foreach ($docs as $doc): ?>
            <?php $is_global = !empty($doc['is_global']) || ($doc['scope'] ?? '') === 'global'; ?>
            <tr>
              <td>
                <a href="/ai-docs/<?= e((string) $doc['id']) ?>"><strong><?= e($doc['title'] ?? 'Untitled') ?></strong></a>
                <?php if (!empty($doc['source_type'])): ?><span class="badge"><?= e($doc['source_type']) ?></span><?php endif; ?>
                <?php if (!empty($doc['original_name'])): ?><br><span class="muted small"><?= e($doc['original_name']) ?></span><?php endif; ?>
                <?php foreach ($tag_list($doc['tags'] ?? '') as $tag): ?>
                  <span class="badge"><?= e($tag) ?></span>
                <?php endforeach; ?>
              </td>
              <td>
                <?php if ($is_global): ?>
                  <span class="badge">Global</span>
                <?php elseif (($doc['scope'] ?? 'user') === 'project'): ?>
                  <span class="badge">Project<?= !empty($doc['project_id']) ? ' #' . e((string) $doc['project_id']) : '' ?></span>
                <?php else: ?>
                  <span class="badge">User</span>
                <?php endif; ?>
              </td>
              <td><?= !empty($doc['enabled'])
                    ? '<span class="badge">Enabled</span>'
                    : '<span class="badge">Disabled</span>' ?></td>
              <td>
                <?= e($fmt_size($doc['size_bytes'] ?? 0)) ?>
                <?php if (!empty($doc['char_count'])): ?><br><span class="muted small"><?= e(number_format((int) $doc['char_count'])) ?> chars</span><?php endif; ?>
              </td>
              <td class="muted"><?= e($fmt_date($doc['created_at'] ?? '')) ?></td>
              <td>
                <?php if ($is_global): ?>
                  <span class="muted small">Admin global doc — used by AI for everyone</span>
                <?php else: ?>
                  <div class="ai-docs-actions">
                    <form method="post" action="/ai-docs/<?= e((string) $doc['id']) ?>/toggle">
                      <?= csrf_field() ?>
                      <button class="btn btn-ghost" type="submit"><?= !empty($doc['enabled']) ? 'Disable' : 'Enable' ?></button>
                    </form>
                    <form method="post" action="/ai-docs/<?= e((string) $doc['id']) ?>/reindex">
                      <?= csrf_field() ?>
                      <button class="btn btn-ghost" type="submit">Reindex</button>
                    </form>
                    <form method="post" action="/ai-docs/<?= e((string) $doc['id']) ?>/delete"
                          onsubmit="return confirm('Delete this AI doc? The AI will stop using it.')">
                      <?= csrf_field() ?>
                      <button class="btn btn-danger" type="submit">Delete</button>
                    </form>
                  </div>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</section>

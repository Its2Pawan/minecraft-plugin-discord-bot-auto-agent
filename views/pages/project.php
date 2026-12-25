<?php
/**
 * Project page. Expects: $project, $tree, $selected, $content, $checkpoints,
 * $builds, $readme_html, $preview_html, $sandbox_size_label, $quota_label,
 * $quota_percent, $breadcrumb.
 */
$project = $project ?? [];
$tree = $tree ?? [];
$selected = (string) ($selected ?? '');
$content = $content ?? null;
$checkpoints = $checkpoints ?? [];
$builds = $builds ?? [];
$readmeHtml = $readme_html ?? null;
$previewHtml = $preview_html ?? null;
$breadcrumb = $breadcrumb ?? ['Sandboxes'];
$id = (int) ($project['id'] ?? 0);
$isMarkdown = $selected !== '' && (bool) preg_match('/\.md$/i', $selected);
?>
<div class="container">
  <section class="section">
    <p class="muted mono">
      <?php foreach ($breadcrumb as $i => $crumb): ?>
        <?= $i > 0 ? ' / ' : '' ?><?= e((string) $crumb) ?>
      <?php endforeach; ?>
      <?php if ($selected !== ''): ?> / <?= e($selected) ?><?php endif; ?>
    </p>

    <h1><?= e((string) ($project['name'] ?? 'Project')) ?></h1>
    <p class="muted">
      <span class="badge"><?= e((string) ($project['type'] ?? '')) ?></span>
      <span class="badge"><?= e((string) ($project['status'] ?? '')) ?></span>
      <span class="badge">Sandbox: <?= e((string) ($sandbox_size_label ?? '0 B')) ?>
        / <?= e((string) ($quota_label ?? '')) ?>
        (<?= e((string) (int) ($quota_percent ?? 0)) ?>%)</span>
    </p>
    <?php if (!empty($project['prompt'])): ?>
      <p class="muted"><?= e((string) $project['prompt']) ?></p>
    <?php endif; ?>

    <p>
      <a class="btn" href="/projects/<?= e((string) $id) ?>/zip">Download zip</a>
      <a class="btn" href="/builder">New project</a>
    </p>

    <form class="form" method="post" action="/projects/<?= e((string) $id) ?>/rename">
      <?= csrf_field() ?>
      <label>Rename
        <input class="input" type="text" name="name" maxlength="80" required
               value="<?= e((string) ($project['name'] ?? '')) ?>">
      </label>
      <button class="btn" type="submit">Rename</button>
    </form>
    <form method="post" action="/projects/<?= e((string) $id) ?>/duplicate">
      <?= csrf_field() ?>
      <button class="btn" type="submit">Duplicate</button>
    </form>
    <form method="post" action="/projects/<?= e((string) $id) ?>/delete"
          onsubmit="return confirm('Delete this project and its whole sandbox? This cannot be undone.');">
      <?= csrf_field() ?>
      <button class="btn" type="submit">Delete project</button>
    </form>
  </section>

  <section class="section">
    <h2>Files</h2>
    <?php if ($tree === []): ?>
      <div class="card">
        <p>No files in this sandbox yet.</p>
        <p class="muted">The build may have failed — check the build log below,
        or start a <a href="/builder">new build</a>.</p>
      </div>
    <?php else: ?>
      <ul class="file-tree mono">
        <?php foreach ($tree as $file): ?>
          <li>
            <a href="/projects/<?= e((string) $id) ?>?file=<?= e(urlencode((string) $file)) ?>"
               <?= $file === $selected ? 'aria-current="true"' : '' ?>><?= e((string) $file) ?></a>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <?php if ($readmeHtml !== null && $selected !== 'README.md'): ?>
    <section class="section">
      <h2>README preview</h2>
      <div class="card"><?= $readmeHtml /* server-rendered by markdown_to_html() */ ?></div>
    </section>
  <?php endif; ?>

  <section class="section">
    <h2>Editor</h2>
    <?php if ($selected === '' || $content === null): ?>
      <div class="card">
        <p class="muted">Select a file from the tree above to view and edit it.</p>
      </div>
    <?php else: ?>
      <p class="mono"><?= e($selected) ?></p>
      <?php if ($isMarkdown && $previewHtml !== null): ?>
        <p>
          <button class="btn" type="button" id="tabEdit">Edit</button>
          <button class="btn" type="button" id="tabPreview">Preview</button>
        </p>
        <div class="card" id="mdPreview" hidden>
          <?= $previewHtml /* server-rendered by markdown_to_html() */ ?>
        </div>
      <?php endif; ?>
      <form class="form" method="post" id="editorForm"
            action="/projects/<?= e((string) $id) ?>/save">
        <?= csrf_field() ?>
        <input type="hidden" name="file" value="<?= e($selected) ?>">
        <textarea class="textarea editor mono" name="content" rows="24"
                  spellcheck="false"><?= e((string) $content) ?></textarea>
        <button class="btn" type="submit">Save (creates checkpoint)</button>
      </form>
      <?php if ($isMarkdown && $previewHtml !== null): ?>
        <script>
        (function () {
          var form = document.getElementById('editorForm');
          var preview = document.getElementById('mdPreview');
          document.getElementById('tabEdit').addEventListener('click', function () {
            form.hidden = false; preview.hidden = true;
          });
          document.getElementById('tabPreview').addEventListener('click', function () {
            form.hidden = true; preview.hidden = false;
          });
        })();
        </script>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="section">
    <h2>Build log</h2>
    <?php if (empty($project['log'])): ?>
      <div class="card"><p class="muted">No build log yet — this project has not been built.</p></div>
    <?php else: ?>
      <pre class="log mono"><?= e((string) $project['log']) ?></pre>
    <?php endif; ?>

    <?php if ($builds !== []): ?>
      <h3>Build history</h3>
      <table class="table">
        <thead><tr><th>#</th><th>Mode</th><th>Status</th><th>When</th></tr></thead>
        <tbody>
          <?php foreach ($builds as $build): ?>
            <tr>
              <td><?= e((string) ($build['id'] ?? '')) ?></td>
              <td><?= e((string) ($build['mode'] ?? '')) ?></td>
              <td><?= e((string) ($build['status'] ?? '')) ?></td>
              <td><?= e((string) ($build['created_at'] ?? '')) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <section class="section">
    <h2>Checkpoints</h2>
    <form class="form" method="post" action="/projects/<?= e((string) $id) ?>/checkpoint">
      <?= csrf_field() ?>
      <label>Label
        <input class="input" type="text" name="label" maxlength="80"
               placeholder="e.g. before big change">
      </label>
      <button class="btn" type="submit">Create checkpoint</button>
    </form>
    <?php if ($checkpoints === []): ?>
      <div class="card">
        <p class="muted">No checkpoints yet. One is created automatically after
        every build and every file save.</p>
      </div>
    <?php else: ?>
      <table class="table">
        <thead><tr><th>#</th><th>Label</th><th>When</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($checkpoints as $checkpoint): ?>
            <tr>
              <td><?= e((string) ($checkpoint['id'] ?? '')) ?></td>
              <td><?= e((string) ($checkpoint['label'] ?? '')) ?></td>
              <td><?= e((string) ($checkpoint['created_at'] ?? '')) ?></td>
              <td>
                <form method="post"
                      action="/projects/<?= e((string) $id) ?>/rollback/<?= e((string) (int) ($checkpoint['id'] ?? 0)) ?>"
                      onsubmit="return confirm('Roll back to this checkpoint? Current files are checkpointed first.');">
                  <?= csrf_field() ?>
                  <button class="btn" type="submit">Rollback</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>
</div>

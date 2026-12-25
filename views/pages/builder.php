<?php
/** Builder page. Expects: $mode, $credits, $cost, $types, $quota, $ai_docs. */
$mode = $mode ?? 'local-template';
$credits = (int) ($credits ?? 0);
$cost = (int) ($cost ?? 10);
$types = $types ?? [];
$quota = $quota ?? '50 MB';
$prefillPrompt = (string) ($prefill_prompt ?? '');
$prefillType = (string) ($prefill_type ?? 'web-app');
$aiDocs = is_array($ai_docs ?? null) ? $ai_docs : [];
?>
<div class="container">
  <section class="section">
    <h1>AI Builder</h1>
    <p class="muted">
      Describe it, pick a type, and get a real working project in your sandbox.
      <span class="badge"><?= e($mode === 'ai' ? 'AI mode' : 'Local template mode') ?></span>
      <span class="badge"><?= e((string) $credits) ?> credits</span>
      <span class="badge">Cost: <?= e((string) $cost) ?> credits</span>
      <span class="badge">Sandbox quota: <?= e((string) $quota) ?></span>
    </p>
    <?php if ($mode !== 'ai'): ?>
      <p class="muted">No AI key configured — projects are generated from tested local
      templates and validated in your sandbox. Add <span class="mono">AI_API_KEY</span>
      in the server env to enable AI generation.</p>
    <?php endif; ?>
    <?php if ($credits < $cost): ?>
      <p class="muted">You need <?= e((string) $cost) ?> credits for a generation and have
      <?= e((string) $credits) ?>. Top up before building.</p>
    <?php endif; ?>

    <form class="form" method="post" action="/builder">
      <?= csrf_field() ?>

      <label>
        Project name
        <input class="input" type="text" name="name" maxlength="80" required
               placeholder="e.g. My Music Bot" autocomplete="off">
      </label>

      <fieldset>
        <legend>Project type</legend>
        <div class="grid">
          <?php foreach ($types as $value => $meta): ?>
            <label class="card">
              <input type="radio" name="type" value="<?= e((string) $value) ?>"
                     <?= $value === $prefillType ? 'checked' : '' ?> required>
              <strong><?= e((string) ($meta['label'] ?? $value)) ?></strong>
              <span class="muted"><?= e((string) ($meta['hint'] ?? '')) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
        <label>
          Or pick from the list
          <select class="select" id="typeSelect" aria-label="Project type">
            <?php foreach ($types as $value => $meta): ?>
              <option value="<?= e((string) $value) ?>" <?= $value === $prefillType ? 'selected' : '' ?>><?= e((string) ($meta['label'] ?? $value)) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </fieldset>

      <label>
        What should it do?
        <textarea class="textarea" name="prompt" rows="7" maxlength="4000" required
          placeholder="e.g. A Discord music bot with /play /skip /queue commands and a help menu. Mention commands like /heal and they will be generated."><?= e($prefillPrompt) ?></textarea>
      </label>

      <fieldset>
        <legend>Custom AI Docs</legend>
        <input type="hidden" name="ai_doc_ids_present" value="1">
        <p class="muted">Selected docs ke relevant chunks build ke time auto retrieve honge.
          <a href="/ai-docs">Manage AI Docs</a></p>
        <?php if ($aiDocs === []): ?>
          <p class="muted">No custom docs yet.
            <a href="/ai-docs">Upload a doc</a> to teach the builder your APIs/commands.</p>
        <?php else: ?>
          <div class="grid">
            <?php foreach ($aiDocs as $doc): ?>
              <label class="card">
                <input type="checkbox" name="ai_doc_ids[]" value="<?= e((string) (int) ($doc['id'] ?? 0)) ?>" checked>
                <strong><?= e((string) ($doc['title'] ?? 'Untitled doc')) ?></strong>
                <span class="badge"><?= e((string) ($doc['scope'] ?? 'user')) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </fieldset>

      <button class="btn" type="submit" <?= $credits < $cost ? 'disabled' : '' ?>>
        Build project (<?= e((string) $cost) ?> credits)
      </button>
      <p class="muted">Files are written only inside your sandbox
        (<span class="mono">storage/sandboxes/you/project/files</span>), validated,
        and checkpointed. Failed builds are auto-fixed and refunded.</p>
    </form>
  </section>
</div>
<script>
// Keep the type cards and the select in sync (cards are what gets submitted).
(function () {
  var select = document.getElementById('typeSelect');
  var radios = document.querySelectorAll('input[name="type"]');
  if (!select || !radios.length) return;
  select.addEventListener('change', function () {
    radios.forEach(function (r) { r.checked = r.value === select.value; });
  });
  radios.forEach(function (r) {
    r.addEventListener('change', function () { if (r.checked) select.value = r.value; });
  });
})();
</script>

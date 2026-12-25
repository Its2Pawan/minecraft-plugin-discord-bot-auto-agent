<?php
/**
 * BYOK API keys page (black theme).
 * User mode expects: $user, $keys (masked), $providers, $counts, $plan,
 *                    $build (can_build result), $has_own_key
 * Admin mode ($admin_mode = true): $providers with enabled + saved_keys,
 *                    enable/disable toggle forms posting to /admin/providers.
 */
$admin_mode = !empty($admin_mode);
$keys = $keys ?? [];
$providers = $providers ?? [];
$counts = $counts ?? ['free' => 0, 'paid' => 0, 'total' => count($providers)];
$build = $build ?? null;
$tierBadge = static function (string $tier): string {
    return match ($tier) {
        'free'  => '<span class="badge" title="Usable for free">Free</span>',
        'paid'  => '<span class="badge" title="Needs a paid account">Paid</span>',
        default => '<span class="badge" title="Free tier + paid plans">Free + Paid</span>',
    };
};
?>
<section class="section">
  <div class="container">
    <?php if ($admin_mode): ?>
      <p class="eyebrow">Admin</p>
      <h1>AI providers (BYOK)</h1>
      <p class="muted">
        <?= e((string) $counts['total']) ?> providers in the catalog —
        <?= e((string) $counts['free']) ?> with a free tier,
        <?= e((string) $counts['paid']) ?> paid-capable.
        Disabled providers disappear from the user dropdown and builds skip
        saved keys for them (keys stay stored, encrypted).
      </p>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Provider</th><th>Tier</th><th>Adapter</th><th>Base URL</th>
              <th>Saved keys</th><th>Status</th><th></th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($providers as $provider): ?>
            <tr>
              <td>
                <strong><?= e($provider['name']) ?></strong><br>
                <span class="muted"><?= e($provider['slug']) ?></span>
              </td>
              <td><?= $tierBadge((string) $provider['tier']) ?></td>
              <td><?= e($provider['adapter']) ?></td>
              <td><?php if (!empty($provider['base_url'])): ?>
                    <code><?= e($provider['base_url']) ?></code>
                  <?php else: ?>
                    <span class="muted">user-pasted (account-specific)</span>
                  <?php endif; ?></td>
              <td><?= e((string) ($provider['saved_keys'] ?? 0)) ?></td>
              <td><?= !empty($provider['enabled'])
                    ? '<span class="badge">Enabled</span>'
                    : '<span class="badge">Disabled</span>' ?></td>
              <td>
                <form method="post" action="/admin/providers">
                  <?= csrf_field() ?>
                  <input type="hidden" name="slug" value="<?= e($provider['slug']) ?>">
                  <button class="btn btn-ghost" type="submit">
                    <?= !empty($provider['enabled']) ? 'Disable' : 'Enable' ?>
                  </button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>

    <?php else: ?>
      <p class="eyebrow">Settings</p>
      <h1>API keys — bring your own key</h1>
      <div class="card">
        <h2>Build without limits, no paid plan needed</h2>
        <p>
          Add your own AI provider API key and builds run on <strong>your</strong>
          key: <strong>no site credits are spent and there is no daily build
          limit</strong> — even on the Free plan. Many providers below are
          genuinely free (Groq, Google Gemini, OpenRouter free models, Cerebras,
          GitHub Models, local Ollama…), so you can build all day for ₹0.
        </p>
        <p class="muted">
          Without your own key: Free = <?= e((string) free_daily_limit()) ?>
          successful build/day, Pro = 20/day, Studio = unlimited.
          Your plan: <span class="badge"><?= e(ucfirst((string) ($plan ?? 'free'))) ?></span>
          <?php if ($build): ?>· <?= e($build['reason']) ?><?php endif; ?>
        </p>
        <p class="muted">
          Keys are stored encrypted (AES-256-GCM), shown masked (last 4
          characters only), and used only to run your builds. Delete a key
          any time. Full guide: <a href="/docs/byok-api-keys">BYOK docs</a>.
        </p>
      </div>

      <h2>Your keys</h2>
      <?php if ($keys === []): ?>
        <div class="card empty-state">
          <p>No API key saved yet. Pick a free provider below, grab a key from
             its site (signup links in the catalog), and paste it here.</p>
        </div>
      <?php else: ?>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Provider</th><th>Model</th><th>Key</th><th>Base URL</th>
                <th>Default</th><th>Actions</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($keys as $key): ?>
              <tr>
                <td>
                  <strong><?= e($key['provider_name']) ?></strong>
                  <?= !empty($key['tier']) ? $tierBadge((string) $key['tier']) : '' ?><br>
                  <span class="muted"><?= e($key['provider_slug']) ?></span>
                </td>
                <td><code><?= e($key['model']) ?></code></td>
                <td><code><?= e($key['masked_key']) ?></code></td>
                <td><code><?= e($key['base_url']) ?></code></td>
                <td><?= !empty($key['is_default'])
                      ? '<span class="badge">Default</span>' : '<span class="muted">—</span>' ?></td>
                <td>
                  <form method="post" action="/settings/api-keys/test" style="display:inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= e((string) $key['id']) ?>">
                    <button class="btn btn-ghost" type="submit">Test</button>
                  </form>
                  <?php if (empty($key['is_default'])): ?>
                  <form method="post" action="/settings/api-keys/default" style="display:inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= e((string) $key['id']) ?>">
                    <button class="btn btn-ghost" type="submit">Make default</button>
                  </form>
                  <?php endif; ?>
                  <form method="post" action="/settings/api-keys/delete" style="display:inline"
                        onsubmit="return confirm('Delete this API key? This cannot be undone.')">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= e((string) $key['id']) ?>">
                    <button class="btn btn-danger" type="submit">Delete</button>
                  </form>
                  <details>
                    <summary class="muted">Edit</summary>
                    <form class="form" method="post" action="/settings/api-keys">
                      <?= csrf_field() ?>
                      <input type="hidden" name="id" value="<?= e((string) $key['id']) ?>">
                      <label>Provider
                        <select name="provider_slug" required>
                          <?php foreach ($providers as $provider): ?>
                            <option value="<?= e($provider['slug']) ?>"
                              <?= $provider['slug'] === $key['provider_slug'] ? 'selected' : '' ?>>
                              <?= e($provider['name']) ?> (<?= e($provider['tier']) ?>)
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </label>
                      <label>New API key <span class="muted">(leave blank to keep the saved key)</span>
                        <input type="password" name="api_key" autocomplete="off"
                               placeholder="••••••••<?= e($key['key_last4']) ?>">
                      </label>
                      <label>Base URL
                        <input type="url" name="base_url" value="<?= e($key['base_url']) ?>">
                      </label>
                      <label>Model
                        <input type="text" name="model" value="<?= e($key['model']) ?>" required>
                      </label>
                      <label>
                        <input type="checkbox" name="is_default" value="1"
                          <?= !empty($key['is_default']) ? 'checked' : '' ?>>
                        Use as default key for builds
                      </label>
                      <button class="btn" type="submit">Save changes</button>
                    </form>
                  </details>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

      <h2>Add a key</h2>
      <div class="card">
        <form class="form" method="post" action="/settings/api-keys" id="byok-add-form">
          <?= csrf_field() ?>
          <label for="byok-provider">Provider
            (<?= e((string) $counts['free']) ?> free-tier · <?= e((string) $counts['paid']) ?> paid-capable)</label>
          <select id="byok-provider" name="provider_slug" required>
            <option value="">Choose a provider…</option>
            <?php foreach ($providers as $provider): ?>
              <option value="<?= e($provider['slug']) ?>"
                      data-base="<?= e($provider['base_url']) ?>"
                      data-model="<?= e((string) ($provider['example_models'][0] ?? '')) ?>"
                      data-note="<?= e($provider['free_tier_note'] ?? $provider['free_note'] ?? '') ?>"
                      data-signup="<?= e($provider['signup_url']) ?>">
                <?= e($provider['name']) ?> — <?= e($provider['tier'] === 'both' ? 'free + paid' : $provider['tier']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <p class="muted" id="byok-provider-note"></p>
          <p id="byok-signup-wrap" hidden>
            <a id="byok-signup" href="#" target="_blank" rel="noopener noreferrer">
              Get an API key from the provider ↗</a>
          </p>

          <label for="byok-key">API key</label>
          <input id="byok-key" type="password" name="api_key" autocomplete="off"
                 placeholder="Paste your key — stored encrypted, shown masked">
          <p class="muted">Local providers (Ollama, LM Studio) and Pollinations
             work without a key — leave it blank for those.</p>

          <label for="byok-base">Base URL <span class="muted">(blank = provider default)</span></label>
          <input id="byok-base" type="url" name="base_url"
                 placeholder="https://api.example.com/v1">

          <label for="byok-model">Model</label>
          <input id="byok-model" type="text" name="model"
                 placeholder="Exact model id from the provider site">

          <label>
            <input type="checkbox" name="is_default" value="1" checked>
            Use as default key for builds
          </label>

          <button class="btn" type="submit">Save key</button>
          <button class="btn btn-ghost" type="submit"
                  formaction="/settings/api-keys/test">Test before saving</button>
        </form>
      </div>

      <h2>Provider catalog</h2>
      <p class="muted">Free tiers change often — the note is a guide, the
         provider's own site is the truth. “User-pasted base URL” means the
         endpoint depends on your account/region; paste it from their console.</p>
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Provider</th><th>Tier</th><th>Example models</th>
              <th>Free-tier note</th><th>Get a key</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($providers as $provider): ?>
            <tr>
              <td>
                <strong><?= e($provider['name']) ?></strong><br>
                <span class="muted"><?= e($provider['adapter']) ?></span>
                <?php if (!empty($provider['base_url'])): ?>
                  <br><code><?= e($provider['base_url']) ?></code>
                <?php else: ?>
                  <br><span class="muted">user-pasted base URL</span>
                <?php endif; ?>
              </td>
              <td><?= $tierBadge((string) $provider['tier']) ?></td>
              <td><?php foreach (($provider['example_models'] ?? []) as $model): ?>
                    <code><?= e($model) ?></code><br>
                  <?php endforeach; ?></td>
              <td><?= e($provider['free_tier_note'] ?? $provider['free_note'] ?? '') ?></td>
              <td><?php if (!empty($provider['signup_url'])): ?>
                    <a href="<?= e($provider['signup_url']) ?>" target="_blank"
                       rel="noopener noreferrer">Sign up ↗</a>
                  <?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <script>
      (function () {
        var select = document.getElementById('byok-provider');
        if (!select) return;
        var base = document.getElementById('byok-base');
        var model = document.getElementById('byok-model');
        var note = document.getElementById('byok-provider-note');
        var signupWrap = document.getElementById('byok-signup-wrap');
        var signup = document.getElementById('byok-signup');
        select.addEventListener('change', function () {
          var opt = select.options[select.selectedIndex];
          if (!opt || !opt.value) { note.textContent = ''; signupWrap.hidden = true; return; }
          base.placeholder = opt.dataset.base || 'Paste the base URL from your provider account';
          if (!base.value && opt.dataset.base) base.value = opt.dataset.base;
          if (!model.value && opt.dataset.model) model.value = opt.dataset.model;
          note.textContent = opt.dataset.note || '';
          if (opt.dataset.signup) { signup.href = opt.dataset.signup; signupWrap.hidden = false; }
          else { signupWrap.hidden = true; }
        });
      })();
      </script>
    <?php endif; ?>
  </div>
</section>

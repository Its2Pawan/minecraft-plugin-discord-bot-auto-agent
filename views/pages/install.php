<?php
/**
 * Web installer view — rendered by install_page() inside views/layout.php.
 *
 * Variables: $requirements (rows of [label, ok, detail, required]),
 * $requirements_ok, $errors (list), $old (form values), $currencies.
 */
$requirements = $requirements ?? [];
$requirementsOk = $requirements_ok ?? false;
$errors = $errors ?? [];
$old = $old ?? [];
$currencies = $currencies ?? ['INR', 'USD', 'EUR', 'GBP', 'AED'];
?>
<style>
.install-checks{list-style:none;margin:0;padding:0;display:grid;gap:8px}
.install-checks li{display:flex;gap:10px;align-items:flex-start}
.install-checks .mark{flex:0 0 auto;width:22px;height:22px;border-radius:50%;display:grid;place-items:center;font-size:13px;border:1px solid currentColor}
.install-checks .ok{color:#3ddc84}
.install-checks .fail{color:#ff5c5c}
.install-checks .warn{color:#ffb84d}
.install-errors{border:1px solid #ff5c5c;border-radius:12px;padding:14px 18px;margin:0 0 20px}
.install-errors ul{margin:6px 0 0;padding-left:18px}
</style>

<section class="hero"><div class="container">
<p class="eyebrow">Setup</p>
<h1>Install Its2Pawan AI Builder</h1>
<p class="muted">One quick step: we check your server, save your site settings, create the first admin account and set up the database. After this, the installer locks itself permanently.</p>
</div></section>

<section class="section"><div class="container">
<div class="grid grid-2">

<article class="card">
<h3>Server requirements</h3>
<ul class="install-checks">
<?php foreach ($requirements as [$label, $ok, $detail, $required]): ?>
<li>
<span class="mark <?= $ok ? 'ok' : ($required ? 'fail' : 'warn') ?>" aria-hidden="true"><?= $ok ? '✓' : '✗' ?></span>
<span>
<strong><?= e($label) ?></strong><?= $required ? '' : ' <span class="muted">(optional)</span>' ?><br>
<span class="muted"><?= e($detail) ?></span>
</span>
</li>
<?php endforeach; ?>
</ul>
<?php if ($requirementsOk): ?>
<p class="muted">All required checks passed — you are ready to install.</p>
<?php else: ?>
<p class="muted">Fix the failed required checks above, then refresh this page. On Ubuntu/Debian: <code>sudo bash install.sh</code> sets everything up automatically.</p>
<?php endif; ?>
</article>

<div>
<?php if ($errors !== []): ?>
<div class="install-errors" role="alert">
<strong>Please fix the following:</strong>
<ul>
<?php foreach ($errors as $error): ?>
<li><?= e($error) ?></li>
<?php endforeach; ?>
</ul>
</div>
<?php endif; ?>

<form class="form card" method="post" action="/install">
<?= csrf_field() ?>

<h3>Site settings</h3>
<label>Site name
<input class="input" type="text" name="site_name" maxlength="80" required
       value="<?= e($old['site_name'] ?? '') ?>" placeholder="Its2Pawan AI Builder">
</label>
<label>Site URL
<input class="input" type="url" name="site_url" maxlength="190" required
       value="<?= e($old['site_url'] ?? '') ?>" placeholder="https://builder.example.com">
</label>
<label>Currency
<select class="input" name="currency" required>
<?php foreach ($currencies as $currency): ?>
<option value="<?= e($currency) ?>"<?= ($old['currency'] ?? 'INR') === $currency ? ' selected' : '' ?>><?= e($currency) ?></option>
<?php endforeach; ?>
</select>
</label>

<h3>Admin account</h3>
<label>Admin email
<input class="input" type="email" name="admin_email" maxlength="190" required
       autocomplete="email" value="<?= e($old['admin_email'] ?? '') ?>"
       placeholder="you@example.com">
</label>
<label>Admin username <span class="muted">(optional — made from your email if blank)</span>
<input class="input" type="text" name="admin_username" maxlength="30"
       autocomplete="username" value="<?= e($old['admin_username'] ?? '') ?>"
       placeholder="admin">
</label>
<label>Admin password
<input class="input" type="password" name="admin_password" minlength="8" required
       autocomplete="new-password" placeholder="Minimum 8 characters">
</label>
<label>Confirm password
<input class="input" type="password" name="admin_password_confirm" minlength="8" required
       autocomplete="new-password" placeholder="Type it again">
</label>

<button class="btn" type="submit"<?= $requirementsOk ? '' : ' disabled' ?>>Install now</button>
<p class="muted">This creates the database tables, seeds the Free / Pro / Studio plans, saves your settings and locks this installer (<code>storage/installed.lock</code>). Existing data is never deleted.</p>
</form>
</div>

</div>
</div></section>

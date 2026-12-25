<?php
/**
 * Admin site settings.
 * Expects: $settings assoc with keys site_name, tagline, logo_text,
 * support_email, default_currency, free_builds_per_day, maintenance_mode,
 * registration_enabled, announcement_bar, test_mode.
 */
$settings = array_merge([
    'site_name' => '',
    'tagline' => '',
    'logo_text' => '',
    'support_email' => '',
    'default_currency' => 'INR',
    'free_builds_per_day' => 0,
    'maintenance_mode' => 0,
    'registration_enabled' => 1,
    'announcement_bar' => '',
    'test_mode' => 0,
], is_array($settings ?? null) ? $settings : []);
$currencies = ['INR', 'USD', 'EUR', 'GBP', 'JPY'];
$toggles = [
    'maintenance_mode' => ['Maintenance mode', 'Visitors see a maintenance notice; admins can still sign in and work.'],
    'registration_enabled' => ['Registration enabled', 'Allow new users to create an account.'],
    'test_mode' => ['Test mode', 'Show a TEST MODE banner across the site (use with test payment keys).'],
];
?>
<section class="section">
    <div class="container">
        <h1>Site Settings</h1>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/users">Users</a>
            <a class="btn btn-ghost" href="/admin/projects">Projects</a>
            <a class="btn btn-ghost" href="/admin/messages">Messages</a>
            <a class="btn btn-ghost" href="/admin/plans">Plans</a>
            <a class="btn btn-ghost" href="/admin/payments">Payments</a>
            <a class="btn btn-ghost" href="/admin/settings">Site Settings</a>
            <a class="btn btn-ghost" href="/admin/env">Env Manager</a>
        </p>

        <form class="form card" method="post" action="/admin/settings">
            <?= csrf_field() ?>
            <h2>Identity</h2>

            <label for="site_name">Site name</label>
            <input class="input" type="text" id="site_name" name="site_name"
                   maxlength="120" required value="<?= e($settings['site_name']) ?>">

            <label for="tagline">Tagline</label>
            <input class="input" type="text" id="tagline" name="tagline"
                   maxlength="255" value="<?= e($settings['tagline']) ?>">

            <label for="logo_text">Logo text</label>
            <input class="input" type="text" id="logo_text" name="logo_text"
                   maxlength="60" value="<?= e($settings['logo_text']) ?>">
            <p class="muted">Shown in the header and footer. Leave empty to use the site name.</p>

            <label for="support_email">Support email</label>
            <input class="input" type="email" id="support_email" name="support_email"
                   maxlength="190" value="<?= e($settings['support_email']) ?>">

            <h2>Defaults</h2>
            <div class="grid grid-2">
                <div>
                    <label for="default_currency">Default currency</label>
                    <select class="select" id="default_currency" name="default_currency">
                        <?php foreach ($currencies as $code): ?>
                            <option value="<?= e($code) ?>"<?= $code === (string) $settings['default_currency'] ? ' selected' : '' ?>><?= e($code) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="free_builds_per_day">Free builds per day</label>
                    <input class="input" type="number" id="free_builds_per_day" name="free_builds_per_day"
                           min="0" step="1" value="<?= e((string) (int) $settings['free_builds_per_day']) ?>">
                </div>
            </div>

            <h2>Announcement</h2>
            <label for="announcement_bar">Announcement bar</label>
            <input class="input" type="text" id="announcement_bar" name="announcement_bar"
                   maxlength="255" value="<?= e($settings['announcement_bar']) ?>"
                   placeholder="Leave empty to hide the bar">
            <p class="muted">Shown at the very top of every page when non-empty.</p>

            <h2>Modes</h2>
            <?php foreach ($toggles as $key => [$label, $hint]): ?>
                <p>
                    <input type="hidden" name="<?= e($key) ?>" value="0">
                    <label>
                        <input type="checkbox" name="<?= e($key) ?>" value="1"
                            <?= !empty($settings[$key]) ? 'checked' : '' ?>>
                        <?= e($label) ?>
                    </label>
                    <span class="muted">— <?= e($hint) ?></span>
                </p>
            <?php endforeach; ?>

            <button class="btn" type="submit">Save settings</button>
        </form>

        <div class="grid grid-2">
            <div class="card">
                <h2>Cache</h2>
                <p class="muted">Clear cached settings and compiled views after manual
                    database or file changes.</p>
                <form method="post" action="/admin/settings/cache-clear">
                    <?= csrf_field() ?>
                    <button class="btn btn-ghost" type="submit">Clear cache</button>
                </form>
            </div>
            <div class="card">
                <h2>Environment</h2>
                <p class="muted">API keys, SMTP, gateways and other <span class="mono">.env</span>
                    values are managed separately — secrets are only ever shown masked.</p>
                <a class="btn btn-ghost" href="/admin/env">Open Env Manager</a>
            </div>
        </div>
    </div>
</section>

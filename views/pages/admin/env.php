<?php
/**
 * Admin Env Manager.
 * Expects: $env_rows — list of rows with key, masked, is_secret, configured,
 * value (non-secret rows only); $test_results — list of name/ok/detail.
 * Secret values are NEVER rendered here: only the masked placeholder is
 * shown, and a secret field replaces the stored value only when filled.
 */
$env_rows = is_array($env_rows ?? null) ? $env_rows : [];
$test_results = is_array($test_results ?? null) ? $test_results : [];
$tests = [
    'smtp' => 'Test SMTP',
    'ai' => 'Test AI providers',
    'gateways' => 'Test payment gateways',
    'db' => 'Test database',
    'storage' => 'Test storage',
    'all' => 'Run all tests',
];
?>
<section class="section">
    <div class="container">
        <h1>Env Manager</h1>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/settings">Site Settings</a>
            <a class="btn btn-ghost" href="/admin/env">Env Manager</a>
            <a class="btn btn-ghost" href="/admin/payments">Payments</a>
        </p>

        <div class="alert alert-warning">
            <strong>Back up first:</strong> take a backup copy of the server
            <span class="mono">.env</span> file before saving changes here. A wrong
            value can take the site, mail or payments offline. Secret values are
            shown masked only — leave a secret field empty to keep the current
            value, or type a new one to replace it.
        </div>

        <div class="card">
            <h2>Connection tests</h2>
            <p class="muted">Tests run against the currently saved values. Save first,
                then test.</p>
            <div class="ai-docs-actions">
                <?php foreach ($tests as $slug => $label): ?>
                    <form method="post" action="/admin/env/test/<?= e($slug) ?>">
                        <?= csrf_field() ?>
                        <button class="btn btn-ghost" type="submit"><?= e($label) ?></button>
                    </form>
                <?php endforeach; ?>
            </div>

            <?php if ($test_results): ?>
                <h3>Test results</h3>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Test</th><th>Result</th><th>Detail</th></tr></thead>
                        <tbody>
                            <?php foreach ($test_results as $result): ?>
                                <tr>
                                    <td><?= e($result['name'] ?? '') ?></td>
                                    <td>
                                        <?php if (!empty($result['ok'])): ?>
                                            <span class="badge">OK</span>
                                        <?php else: ?>
                                            <span class="badge">FAIL</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="muted"><?= e($result['detail'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <form class="form card" method="post" action="/admin/env">
            <?= csrf_field() ?>
            <h2>Environment values</h2>

            <?php if (!$env_rows): ?>
                <div class="empty-state">
                    <p class="muted">No environment keys are available to manage.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Key</th><th>Status</th><th>Value</th></tr></thead>
                        <tbody>
                            <?php foreach ($env_rows as $row): ?>
                                <?php
                                $key = (string) ($row['key'] ?? '');
                                $masked = (string) ($row['masked'] ?? '');
                                $isSecret = !empty($row['is_secret']);
                                $configured = !empty($row['configured']);
                                ?>
                                <tr>
                                    <td class="mono"><?= e($key) ?></td>
                                    <td>
                                        <?php if ($isSecret): ?><span class="badge">secret</span><?php endif; ?>
                                        <?php if ($configured): ?>
                                            <span class="badge">configured</span>
                                        <?php else: ?>
                                            <span class="badge">not set</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($key === 'APP_KEY'): ?>
                                            <input class="input mono" type="password" id="env-APP_KEY"
                                                   value="" disabled autocomplete="off"
                                                   placeholder="<?= e($masked !== '' ? $masked : 'Not set') ?>">
                                            <p class="muted">APP_KEY change blocked — keys encrypted with it</p>
                                        <?php elseif ($isSecret): ?>
                                            <input class="input mono" type="password"
                                                   id="env-<?= e($key) ?>" name="env[<?= e($key) ?>]"
                                                   value="" autocomplete="new-password"
                                                   placeholder="<?= e($masked !== '' ? $masked : 'Not set — enter value') ?>">
                                            <p class="muted">Empty = keep current value.</p>
                                        <?php else: ?>
                                            <input class="input mono" type="text"
                                                   id="env-<?= e($key) ?>" name="env[<?= e($key) ?>]"
                                                   value="<?= e($row['value'] ?? '') ?>"
                                                   autocomplete="off" spellcheck="false">
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <button class="btn" type="submit">Save environment</button>
            <?php endif; ?>
        </form>
    </div>
</section>

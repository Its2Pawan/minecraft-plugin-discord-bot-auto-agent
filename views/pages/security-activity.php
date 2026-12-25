<?php
/** User security activity. Expects: $user, $loginAttempts, $attacks,
 *  $currentIpMasked, $ipIsBlocked, $ipBlockedUntil. Times are UTC. */
$loginAttempts = $loginAttempts ?? [];
$attacks = $attacks ?? [];
?>
<section class="section">
    <div class="container">
        <p class="eyebrow">Settings</p>
        <h1>Security activity</h1>
        <p class="muted">Recent sign-in attempts for your account and any security
            events recorded while you were logged in. IP addresses are masked —
            we store only a one-way hash. All times UTC.</p>
        <p>
            <a class="btn btn-ghost" href="/dashboard">Dashboard</a>
            <a class="btn btn-ghost" href="/profile">Profile</a>
            <a class="btn" href="/settings/security" aria-current="page">Security activity</a>
        </p>

        <div class="card">
            <h2>This connection</h2>
            <p>Your IP (masked): <code><?= e($currentIpMasked ?? '***') ?></code></p>
            <?php if (!empty($ipIsBlocked)): ?>
                <p class="alert alert-error" role="alert">
                    This IP is currently blocked after repeated suspicious requests
                    <?php if (!empty($ipBlockedUntil)): ?>
                        until <?= e($ipBlockedUntil) ?> UTC
                    <?php endif; ?>.
                    If this was not you, contact
                    <a href="mailto:support@rozhost.in">support@rozhost.in</a>.
                </p>
            <?php else: ?>
                <p class="muted">This IP is not blocked.</p>
            <?php endif; ?>
        </div>

        <h2>Login attempts</h2>
        <?php if (!$loginAttempts): ?>
            <div class="empty-state">
                <h3>No login attempts recorded yet</h3>
                <p class="muted">Successful and failed sign-ins for your account will
                    appear here. If you ever see an attempt you do not recognise,
                    change your password from your profile page.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>When (UTC)</th><th>Result</th><th>IP (masked)</th></tr></thead>
                    <tbody>
                    <?php foreach ($loginAttempts as $row): ?>
                        <tr>
                            <td class="muted"><?= e($row['created_at'] ?? '') ?></td>
                            <td><span class="badge"><?= !empty($row['success']) ? 'success' : 'failed' ?></span></td>
                            <td><code><?= e($row['ip_masked'] ?? '') ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <h2>Security events on your account</h2>
        <?php if (!$attacks): ?>
            <div class="empty-state">
                <h3>No security events</h3>
                <p class="muted">Requests blocked by the security filter while you were
                    logged in would be listed here. Nothing so far — good.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>When (UTC)</th><th>Type</th><th>Path</th><th>IP (masked)</th></tr></thead>
                    <tbody>
                    <?php foreach ($attacks as $row): ?>
                        <tr>
                            <td class="muted"><?= e($row['created_at'] ?? '') ?></td>
                            <td><span class="badge"><?= e($row['type'] ?? '') ?></span></td>
                            <td><code><?= e($row['path'] ?? '') ?></code></td>
                            <td><code><?= e($row['ip_masked'] ?? '') ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="muted">Blocked while pasting code into a public form? That can
                happen — the builder itself accepts code prompts normally. Repeated
                blocked requests can temporarily block an IP.</p>
        <?php endif; ?>
    </div>
</section>

<?php
/** Admin security. Expects: $stats, $attacks, $blocked, $loginAttempts,
 *  $attacksByType, $threshold, $blockHours. Times are UTC. */
$stats = $stats ?? [];
$attacks = $attacks ?? [];
$blocked = $blocked ?? [];
$loginAttempts = $loginAttempts ?? [];
$attacksByType = $attacksByType ?? [];
?>
<section class="section">
    <div class="container">
        <p class="eyebrow">Admin</p>
        <h1>Security</h1>
        <p class="muted">WAF attack log, auto-blocked IPs and login attempts.
            IPs are stored hashed and shown masked. All times UTC.</p>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/users">Users</a>
            <a class="btn btn-ghost" href="/admin/projects">Projects</a>
            <a class="btn btn-ghost" href="/admin/messages">Messages</a>
            <a class="btn btn-ghost" href="/admin/plans">Plans</a>
            <a class="btn btn-ghost" href="/admin/payments">Payments</a>
            <a class="btn" href="/admin/security" aria-current="page">Security</a>
            <a class="btn btn-ghost" href="/admin/traffic">Traffic</a>
        </p>

        <div class="stats">
            <div class="stat"><strong><?= e(number_format((int) ($stats['attacks_today'] ?? 0))) ?></strong><span>Attacks today</span></div>
            <div class="stat"><strong><?= e(number_format((int) ($stats['attacks_7d'] ?? 0))) ?></strong><span>Attacks (7 days)</span></div>
            <div class="stat"><strong><?= e(number_format((int) ($stats['blocked_active'] ?? 0))) ?></strong><span>IPs blocked now</span></div>
            <div class="stat"><strong><?= e(number_format((int) ($stats['failed_logins_24h'] ?? 0))) ?></strong><span>Failed logins (24h)</span></div>
        </div>

        <p class="muted">
            <?php if ((int) ($threshold ?? 5) > 0): ?>
                Auto-block: <?= e((int) $threshold) ?> attacks from one IP within an hour
                blocks it for <?= e((int) ($blockHours ?? 24)) ?> hours
                (env <code>ATTACK_BLOCK_THRESHOLD</code> / <code>ATTACK_BLOCK_HOURS</code>).
            <?php else: ?>
                Auto-block is disabled (<code>ATTACK_BLOCK_THRESHOLD</code> is 0).
                Attacks are still logged and answered with 403.
            <?php endif; ?>
        </p>

        <?php if ($attacksByType): ?>
            <p>
                <?php foreach ($attacksByType as $row): ?>
                    <span class="badge"><?= e($row['type'] ?? '') ?> · <?= e(number_format((int) ($row['total'] ?? 0))) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>

        <h2>Blocked IPs</h2>
        <?php if (!$blocked): ?>
            <div class="empty-state">
                <h3>No IPs are blocked</h3>
                <p class="muted">When an IP crosses the attack threshold it will appear here
                    and can be unblocked manually.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>IP (masked)</th><th>Reason</th><th>Blocked at</th><th>Blocked until</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($blocked as $row): ?>
                        <tr>
                            <td><code><?= e($row['ip_masked'] ?? '') ?></code></td>
                            <td><?= e($row['reason'] ?? '') ?></td>
                            <td class="muted"><?= e($row['created_at'] ?? '') ?></td>
                            <td class="muted"><?= e(($row['blocked_until'] ?? '') !== '' && ($row['blocked_until'] ?? null) !== null ? $row['blocked_until'] . ' UTC' : 'Permanent') ?></td>
                            <td>
                                <form method="post" action="/admin/security">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="unblock">
                                    <input type="hidden" name="blocked_id" value="<?= e($row['id'] ?? '') ?>">
                                    <button class="btn btn-ghost" type="submit">Unblock</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <h2>Recent attacks</h2>
        <?php if (!$attacks): ?>
            <div class="empty-state">
                <h3>No attacks recorded</h3>
                <p class="muted">Blocked traversal, SQL-injection and XSS attempts will be listed here.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>When (UTC)</th><th>Type</th><th>IP (masked)</th><th>User</th><th>Path</th><th>Detail</th></tr></thead>
                    <tbody>
                    <?php foreach ($attacks as $row): ?>
                        <tr>
                            <td class="muted"><?= e($row['created_at'] ?? '') ?></td>
                            <td><span class="badge"><?= e($row['type'] ?? '') ?></span></td>
                            <td><code><?= e($row['ip_masked'] ?? '') ?></code></td>
                            <td><?= e(($row['username'] ?? '') !== '' && ($row['username'] ?? null) !== null ? $row['username'] : 'guest') ?></td>
                            <td><code><?= e($row['path'] ?? '') ?></code></td>
                            <td class="muted"><?= e($row['detail'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <h2>Recent login attempts</h2>
        <?php if (!$loginAttempts): ?>
            <div class="empty-state">
                <h3>No login attempts recorded yet</h3>
                <p class="muted">Successful and failed logins will appear here once the
                    auth flow records them.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>When (UTC)</th><th>Result</th><th>IP (masked)</th><th>User</th></tr></thead>
                    <tbody>
                    <?php foreach ($loginAttempts as $row): ?>
                        <tr>
                            <td class="muted"><?= e($row['created_at'] ?? '') ?></td>
                            <td><span class="badge"><?= !empty($row['success']) ? 'success' : 'failed' ?></span></td>
                            <td><code><?= e($row['ip_masked'] ?? '') ?></code></td>
                            <td><?= e(($row['username'] ?? '') !== '' && ($row['username'] ?? null) !== null ? $row['username'] : '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>

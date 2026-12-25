<?php
/**
 * Admin dashboard.
 * Expects: $stats, $recentUsers, $recentProjects, $recentMessages, $revenueNote
 */
?>
<section class="section">
    <div class="container">
        <h1>Admin dashboard</h1>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/users">Users</a>
            <a class="btn btn-ghost" href="/admin/projects">Projects</a>
            <a class="btn btn-ghost" href="/admin/messages">Messages</a>
            <a class="btn btn-ghost" href="/admin/plans">Plans</a>
            <a class="btn btn-ghost" href="/admin/settings">Site Settings</a>
            <a class="btn btn-ghost" href="/admin/env">Env Manager</a>
        </p>

        <div class="stats grid grid-3">
            <div class="card">
                <p class="muted">Users</p>
                <h2><?= e(number_format((int) ($stats['users'] ?? 0))) ?></h2>
                <p class="muted"><?= e(number_format((int) ($stats['admins'] ?? 0))) ?> admin(s)</p>
            </div>
            <div class="card">
                <p class="muted">Projects</p>
                <h2><?= e(number_format((int) ($stats['projects'] ?? 0))) ?></h2>
                <a class="btn btn-ghost" href="/admin/projects">View projects</a>
            </div>
            <div class="card">
                <p class="muted">Contact messages</p>
                <h2><?= e(number_format((int) ($stats['messages'] ?? 0))) ?></h2>
                <a class="btn btn-ghost" href="/admin/messages">View messages</a>
            </div>
            <div class="card">
                <p class="muted">Credits held by users</p>
                <h2><?= e(number_format((int) ($stats['credits_held'] ?? 0))) ?></h2>
            </div>
            <div class="card">
                <p class="muted">Credits issued (all time)</p>
                <h2><?= e(number_format((int) ($stats['credits_issued'] ?? 0))) ?></h2>
                <a class="btn btn-ghost" href="/admin/users">Manage credits</a>
            </div>
            <div class="card">
                <p class="muted">Plans</p>
                <h2><?= e(number_format((int) ($stats['plans'] ?? 0))) ?></h2>
                <a class="btn btn-ghost" href="/admin/plans">Edit plans</a>
            </div>
        </div>

        <div class="alert">
            <strong>Revenue:</strong> <?= e($revenueNote ?? 'Revenue is not tracked yet.') ?>
        </div>

        <div class="card">
            <h2>Latest users</h2>
            <?php if (empty($recentUsers)): ?>
                <p class="muted">No users yet.</p>
            <?php else: ?>
                <table class="table">
                    <thead>
                        <tr><th>Username</th><th>Email</th><th>Role</th><th>Credits</th><th>Joined</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentUsers as $u): ?>
                            <tr>
                                <td><?= e($u['username'] ?? '') ?></td>
                                <td><?= e($u['email'] ?? '') ?></td>
                                <td><span class="badge"><?= e($u['role'] ?? 'user') ?></span></td>
                                <td><?= e(number_format((int) ($u['credits'] ?? 0))) ?></td>
                                <td class="muted"><?= e($u['created_at'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>Latest projects</h2>
            <?php if (empty($recentProjects)): ?>
                <p class="muted">No projects yet.</p>
            <?php else: ?>
                <table class="table">
                    <thead>
                        <tr><th>Name</th><th>Owner</th><th>Type</th><th>Status</th><th>Created</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentProjects as $p): ?>
                            <tr>
                                <td><?= e($p['name'] ?? 'Untitled') ?></td>
                                <td><?= e($p['username'] ?? $p['email'] ?? '') ?></td>
                                <td><?= e($p['type'] ?? '') ?></td>
                                <td><span class="badge"><?= e($p['status'] ?? '') ?></span></td>
                                <td class="muted"><?= e($p['created_at'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>Latest messages</h2>
            <?php if (empty($recentMessages)): ?>
                <p class="muted">No messages yet.</p>
            <?php else: ?>
                <table class="table">
                    <thead>
                        <tr><th>From</th><th>Email</th><th>Subject</th><th>Date</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentMessages as $m): ?>
                            <tr>
                                <td><?= e($m['name'] ?? '') ?></td>
                                <td><?= e($m['email'] ?? '') ?></td>
                                <td><?= e($m['subject'] ?? '') ?></td>
                                <td class="muted"><?= e($m['created_at'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
<div class="container grid grid-3"><a class="card" href="/admin/traffic"><h3>Traffic</h3></a><a class="card" href="/admin/security"><h3>Security Center</h3></a><a class="card" href="/admin/providers"><h3>AI Providers</h3></a><a class="card" href="/admin/payments"><h3>Gateways & Currency</h3></a><a class="card" href="/admin/tags"><h3>Tags</h3></a><a class="card" href="/admin/content"><h3>Docs & Blog</h3></a><a class="card" href="/admin/settings"><h3>Site Settings</h3><p class="muted">Site name, logo, tagline, announcement bar, maintenance &amp; test mode.</p></a><a class="card" href="/admin/env"><h3>Env Manager</h3><p class="muted">Masked .env values, secret replacement and connection tests.</p></a></div></section>

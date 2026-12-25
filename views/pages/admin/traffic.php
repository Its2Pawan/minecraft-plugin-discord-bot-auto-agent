<?php
/** Admin traffic. Expects: $stats (traffic_stats + chart height_pct), $days.
 *  Chart bars are pure CSS: .chart-bar with inline height %. */
$stats = $stats ?? [];
$days = (int) ($days ?? 14);
$viewsByDay = $stats['views_by_day'] ?? [];
$buildsByDay = $stats['builds_by_day'] ?? [];
$popular = $stats['popular_pages'] ?? [];
$totalViews = array_sum(array_map(static fn ($r) => (int) ($r['views'] ?? 0), $viewsByDay));
?>
<style>
.chart{display:flex;align-items:flex-end;gap:6px;height:180px;padding:16px 4px 0;border-bottom:1px solid var(--border,#262626)}
.chart-col{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;height:100%;min-width:0}
.chart-value{font-family:var(--mono,monospace);font-size:.68rem;color:var(--muted,#999);margin-bottom:4px}
.chart-bar{width:100%;max-width:38px;background:#fff;border-radius:4px 4px 0 0;min-height:0}
.chart-bar-builds{background:#8a8a8a}
.chart-labels{display:flex;gap:6px;padding:6px 4px 0}
.chart-labels span{flex:1;text-align:center;font-family:var(--mono,monospace);font-size:.62rem;color:var(--muted,#999);white-space:nowrap;overflow:hidden}
@media (max-width:640px){.chart-labels span:nth-child(even){visibility:hidden}}
</style>
<section class="section">
    <div class="container">
        <p class="eyebrow">Admin</p>
        <h1>Traffic</h1>
        <p class="muted">Public page views only — admin, account, builder and asset
            requests are not counted. Visitors are hashed daily; no raw IPs or
            cookies are stored. Days are UTC.</p>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/users">Users</a>
            <a class="btn btn-ghost" href="/admin/projects">Projects</a>
            <a class="btn btn-ghost" href="/admin/messages">Messages</a>
            <a class="btn btn-ghost" href="/admin/plans">Plans</a>
            <a class="btn btn-ghost" href="/admin/payments">Payments</a>
            <a class="btn btn-ghost" href="/admin/security">Security</a>
            <a class="btn" href="/admin/traffic" aria-current="page">Traffic</a>
        </p>

        <div class="stats">
            <div class="stat"><strong><?= e(number_format((int) ($stats['views_today'] ?? 0))) ?></strong><span>Views today</span></div>
            <div class="stat"><strong><?= e(number_format((int) ($stats['uniques_today'] ?? 0))) ?></strong><span>Unique visitors today</span></div>
            <div class="stat"><strong><?= e(number_format((int) ($stats['views_period'] ?? 0))) ?></strong><span>Views (<?= e($days) ?> days)</span></div>
            <div class="stat"><strong><?= e(number_format((int) ($stats['builds_today'] ?? 0))) ?></strong><span>Builds today</span></div>
        </div>

        <div class="card">
            <h2>Page views — last <?= e($days) ?> days</h2>
            <?php if ($totalViews === 0): ?>
                <div class="empty-state">
                    <h3>No page views yet</h3>
                    <p class="muted">Views of public pages (home, pricing, docs…) will
                        chart here as visitors arrive.</p>
                </div>
            <?php else: ?>
                <div class="chart" role="img"
                     aria-label="Bar chart of page views per day for the last <?= e($days) ?> days">
                    <?php foreach ($viewsByDay as $row): ?>
                        <div class="chart-col">
                            <span class="chart-value"><?= e(number_format((int) ($row['views'] ?? 0))) ?></span>
                            <div class="chart-bar" style="height:<?= e((int) ($row['height_pct'] ?? 0)) ?>%"
                                 title="<?= e($row['date'] ?? '') ?>: <?= e(number_format((int) ($row['views'] ?? 0))) ?> views, <?= e(number_format((int) ($row['uniques'] ?? 0))) ?> uniques"></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="chart-labels" aria-hidden="true">
                    <?php foreach ($viewsByDay as $row): ?>
                        <span><?= e(substr((string) ($row['date'] ?? ''), 5)) ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>Builds — last <?= e($days) ?> days</h2>
            <?php if (array_sum(array_map(static fn ($r) => (int) ($r['builds'] ?? 0), $buildsByDay)) === 0): ?>
                <div class="empty-state">
                    <h3>No builds yet</h3>
                    <p class="muted">Builder runs will chart here day by day.</p>
                </div>
            <?php else: ?>
                <div class="chart" role="img"
                     aria-label="Bar chart of builds per day for the last <?= e($days) ?> days">
                    <?php foreach ($buildsByDay as $row): ?>
                        <div class="chart-col">
                            <span class="chart-value"><?= e(number_format((int) ($row['builds'] ?? 0))) ?></span>
                            <div class="chart-bar chart-bar-builds" style="height:<?= e((int) ($row['height_pct'] ?? 0)) ?>%"
                                 title="<?= e($row['date'] ?? '') ?>: <?= e(number_format((int) ($row['builds'] ?? 0))) ?> builds"></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="chart-labels" aria-hidden="true">
                    <?php foreach ($buildsByDay as $row): ?>
                        <span><?= e(substr((string) ($row['date'] ?? ''), 5)) ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <h2>Popular pages (<?= e($days) ?> days)</h2>
        <?php if (!$popular): ?>
            <div class="empty-state">
                <h3>Nothing to rank yet</h3>
                <p class="muted">Once public pages get views, the most visited will list here.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Page</th><th>Views</th><th>Unique visitors</th></tr></thead>
                    <tbody>
                    <?php foreach ($popular as $row): ?>
                        <tr>
                            <td><code><?= e($row['path'] ?? '') ?></code></td>
                            <td><?= e(number_format((int) ($row['views'] ?? 0))) ?></td>
                            <td><?= e(number_format((int) ($row['uniques'] ?? 0))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <div class="grid grid-2">
            <?php foreach (['devices' => 'Devices', 'browsers' => 'Browsers', 'countries' => 'Countries'] as $key => $label): ?>
                <div class="card">
                    <h3><?= e($label) ?></h3>
                    <?php if (empty($stats[$key])): ?>
                        <p class="muted">No data yet.</p>
                    <?php else: ?>
                        <p>
                            <?php foreach ($stats[$key] as $row): ?>
                                <span class="badge"><?= e($row['label'] ?? '') ?> · <?= e(number_format((int) ($row['views'] ?? 0))) ?></span>
                            <?php endforeach; ?>
                        </p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="muted">Country is shown only when the hosting CDN provides it;
            otherwise it stays “unknown” — IPs are never looked up.</p>
    </div>
</section>

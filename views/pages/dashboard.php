<?php
/**
 * User dashboard.
 * Expects: $user, $credits, $projectCount, $recentProjects, $recentTransactions
 */
?>
<section class="section">
    <div class="container">
        <h1>Welcome, <?= e($user['username'] ?? 'builder') ?> 👋</h1>
        <p class="muted">Describe an idea and let the AI build it for you.</p>

        <div class="stats grid grid-3">
            <div class="card">
                <p class="muted">Credit balance</p>
                <h2><?= e(number_format((int) ($credits ?? 0))) ?></h2>
                <a class="btn btn-ghost" href="/credits">View credits</a>
            </div>
            <div class="card">
                <p class="muted">Projects created</p>
                <h2><?= e(number_format((int) ($projectCount ?? 0))) ?></h2>
                <a class="btn btn-ghost" href="/builder">Open builder</a>
            </div>
            <div class="card">
                <p class="muted">Account</p>
                <h2><?= e($user['email'] ?? '') ?></h2>
                <span class="badge"><?= e($user['role'] ?? 'user') ?></span>
                <a class="btn btn-ghost" href="/profile">Edit profile</a>
            </div>
        </div>

        <div class="card">
            <h2>Quick create</h2>
            <p class="muted">Tell the builder what you want — a website, app, bot or tool.</p>
            <form class="form" method="get" action="/builder">
                <label for="prompt">What do you want to build?</label>
                <textarea class="textarea" id="prompt" name="prompt" rows="4" required
                          placeholder="e.g. A portfolio website for a photographer with a gallery and contact form"></textarea>

                <label for="type">Project type</label>
                <select class="select" id="type" name="type">
                    <option value="website">Website</option>
                    <option value="webapp">Web app</option>
                    <option value="bot">Bot</option>
                    <option value="tool">Tool / script</option>
                    <option value="other">Other</option>
                </select>

                <button class="btn" type="submit">Start building</button>
            </form>
        </div>

        <div class="card">
            <h2>Recent projects</h2>
            <?php if (empty($recentProjects)): ?>
                <p class="muted">No projects yet. Use quick create above to build your first one.</p>
            <?php else: ?>
                <table class="table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Type</th>
                            <th>Mode</th>
                            <th>Status</th>
                            <th>Created</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentProjects as $project): ?>
                            <tr>
                                <td><?= e($project['name'] ?? 'Untitled') ?></td>
                                <td><?= e($project['type'] ?? '') ?></td>
                                <td><?= e($project['mode'] ?? '') ?></td>
                                <td><span class="badge"><?= e($project['status'] ?? '') ?></span></td>
                                <td class="muted"><?= e($project['created_at'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <?php if (!empty($recentTransactions)): ?>
            <div class="card">
                <h2>Recent credit activity</h2>
                <table class="table">
                    <thead>
                        <tr>
                            <th>Amount</th>
                            <th>Reason</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentTransactions as $tx): ?>
                            <tr>
                                <td><?= e(((int) ($tx['amount'] ?? 0) > 0 ? '+' : '') . number_format((int) ($tx['amount'] ?? 0))) ?></td>
                                <td><?= e($tx['reason'] ?? '') ?></td>
                                <td class="muted"><?= e($tx['created_at'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<div class="container grid grid-3"><a class="card" href="/ai-docs"><h3>AI Docs</h3><p class="muted">Upload docs, paste text or import a URL — the AI uses them as context in your builds.</p></a><a class="card" href="/settings/api-keys"><h3>API Keys (BYOK)</h3><p class="muted">Own key = unlimited builds, no credits.</p></a><a class="card" href="/buy-credits"><h3>Buy Credits</h3><p class="muted">INR pricing, gateway or manual.</p></a><a class="card" href="/settings/security"><h3>Security Activity</h3><p class="muted">Your login and attack log.</p></a></div></section>

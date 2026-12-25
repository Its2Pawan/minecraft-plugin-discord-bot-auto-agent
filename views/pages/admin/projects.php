<?php /** Admin projects list. Expects: $projects, $search, $status */ ?>
<section class="section">
    <div class="container">
        <h1>Projects</h1>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/users">Users</a>
            <a class="btn btn-ghost" href="/admin/projects">Projects</a>
            <a class="btn btn-ghost" href="/admin/messages">Messages</a>
            <a class="btn btn-ghost" href="/admin/plans">Plans</a>
        </p>

        <form class="form" method="get" action="/admin/projects">
            <label for="q">Search by project name, owner email or username</label>
            <input class="input" type="search" id="q" name="q"
                   value="<?= e($search ?? '') ?>" placeholder="Search projects">

            <label for="status">Status</label>
            <select class="select" id="status" name="status">
                <option value="" <?= ($status ?? '') === '' ? 'selected' : '' ?>>All statuses</option>
                <?php foreach (['queued', 'building', 'done', 'completed', 'failed', 'error'] as $s): ?>
                    <option value="<?= e($s) ?>" <?= ($status ?? '') === $s ? 'selected' : '' ?>><?= e(ucfirst($s)) ?></option>
                <?php endforeach; ?>
            </select>

            <button class="btn" type="submit">Filter</button>
            <?php if (!empty($search) || !empty($status)): ?>
                <a class="btn btn-ghost" href="/admin/projects">Clear</a>
            <?php endif; ?>
        </form>

        <?php if (empty($projects)): ?>
            <p class="muted">No projects found.</p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Name</th>
                        <th>Owner</th>
                        <th>Type</th>
                        <th>Mode</th>
                        <th>Status</th>
                        <th>Prompt</th>
                        <th>Created</th>
                        <th>Updated</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($projects as $p): ?>
                        <?php
                        $prompt = trim((string) ($p['prompt'] ?? ''));
                        if (function_exists('mb_strlen') && mb_strlen($prompt) > 120) {
                            $prompt = mb_substr($prompt, 0, 120) . '…';
                        } elseif (strlen($prompt) > 120) {
                            $prompt = substr($prompt, 0, 120) . '…';
                        }
                        ?>
                        <tr>
                            <td><?= e($p['id'] ?? '') ?></td>
                            <td><?= e($p['name'] ?? 'Untitled') ?></td>
                            <td><?= e($p['username'] ?? '') ?><br>
                                <span class="muted"><?= e($p['email'] ?? '') ?></span></td>
                            <td><?= e($p['type'] ?? '') ?></td>
                            <td><?= e($p['mode'] ?? '') ?></td>
                            <td><span class="badge"><?= e($p['status'] ?? '') ?></span></td>
                            <td class="muted"><?= e($prompt) ?></td>
                            <td class="muted"><?= e($p['created_at'] ?? '') ?></td>
                            <td class="muted"><?= e($p['updated_at'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>

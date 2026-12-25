<?php /** Admin users + credit management. Expects: $users, $search */ ?>
<section class="section">
    <div class="container">
        <h1>Users</h1>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/users">Users</a>
            <a class="btn btn-ghost" href="/admin/projects">Projects</a>
            <a class="btn btn-ghost" href="/admin/messages">Messages</a>
            <a class="btn btn-ghost" href="/admin/plans">Plans</a>
        </p>

        <form class="form" method="get" action="/admin/users">
            <label for="q">Search by email or username</label>
            <input class="input" type="search" id="q" name="q"
                   value="<?= e($search ?? '') ?>" placeholder="Search users">
            <button class="btn" type="submit">Search</button>
            <?php if (!empty($search)): ?>
                <a class="btn btn-ghost" href="/admin/users">Clear</a>
            <?php endif; ?>
        </form>

        <?php if (empty($users)): ?>
            <p class="muted">No users found.</p>
        <?php else: ?>
            <table class="table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Credits</th>
                        <th>Projects</th>
                        <th>Joined</th>
                        <th>Adjust credits</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                        <tr>
                            <td><?= e($u['id'] ?? '') ?></td>
                            <td><?= e($u['username'] ?? '') ?></td>
                            <td><?= e($u['email'] ?? '') ?></td>
                            <td><span class="badge"><?= e($u['role'] ?? 'user') ?></span></td>
                            <td><?= e(number_format((int) ($u['credits'] ?? 0))) ?></td>
                            <td><?= e(number_format((int) ($u['project_count'] ?? 0))) ?></td>
                            <td class="muted"><?= e($u['created_at'] ?? '') ?></td>
                            <td>
                                <form class="form" method="post" action="/admin/credits">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="user_id" value="<?= e($u['id'] ?? '') ?>">
                                    <input class="input" type="number" name="amount" required step="1"
                                           placeholder="Amount" aria-label="Credit amount">
                                    <select class="select" name="mode" aria-label="Mode">
                                        <option value="add">Add / remove</option>
                                        <option value="set">Set balance</option>
                                    </select>
                                    <input class="input" type="text" name="reason"
                                           placeholder="Reason (optional)" aria-label="Reason">
                                    <button class="btn" type="submit">Apply</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p class="muted">Use a negative amount with “Add / remove” to deduct credits.
                “Set balance” replaces the balance with the amount entered.</p>
        <?php endif; ?>
    </div>
</section>

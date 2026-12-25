<?php /** Admin contact messages. Expects: $messages (rows from contact_messages) */ ?>
<section class="section">
    <div class="container">
        <h1>Contact messages</h1>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/users">Users</a>
            <a class="btn btn-ghost" href="/admin/projects">Projects</a>
            <a class="btn btn-ghost" href="/admin/messages">Messages</a>
            <a class="btn btn-ghost" href="/admin/plans">Plans</a>
        </p>

        <?php if (empty($messages)): ?>
            <p class="muted">No contact messages yet.</p>
        <?php else: ?>
            <div class="grid">
                <?php foreach ($messages as $m): ?>
                    <article class="card">
                        <h2><?= e($m['subject'] ?? 'No subject') ?></h2>
                        <p class="muted">
                            From <?= e($m['name'] ?? 'Unknown') ?>
                            <?php if (!empty($m['email'])): ?>
                                · <a href="mailto:<?= e($m['email']) ?>"><?= e($m['email']) ?></a>
                            <?php endif; ?>
                            · <?= e($m['created_at'] ?? '') ?>
                        </p>
                        <p><?= nl2br(e($m['message'] ?? '')) ?></p>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

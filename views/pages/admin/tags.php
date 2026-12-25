<?php
/**
 * Admin: tag CRUD. Expects: $tags (all_tags_with_counts()).
 * POSTs to /admin/tags with action=create|update|delete.
 */
$tags = $tags ?? [];
?>
<section class="section">
    <div class="container">
        <p class="eyebrow">Admin</p>
        <h1>Tags</h1>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/users">Users</a>
            <a class="btn btn-ghost" href="/admin/projects">Projects</a>
            <a class="btn btn-ghost" href="/admin/messages">Messages</a>
            <a class="btn btn-ghost" href="/admin/plans">Plans</a>
            <a class="btn btn-ghost" href="/admin/tags" aria-current="page">Tags</a>
            <a class="btn btn-ghost" href="/admin/content">Content</a>
        </p>
        <p class="muted">Tags group projects, docs and blog posts. Deleting a tag also removes all of its assignments — the tagged content itself is untouched.</p>

        <div class="card">
            <h2>Create tag</h2>
            <form class="form" method="post" action="/admin/tags">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create">
                <div class="grid grid-2">
                    <div class="field">
                        <label for="tag-name">Name</label>
                        <input id="tag-name" name="name" type="text" maxlength="80" required placeholder="e.g. Paper Plugin">
                    </div>
                    <div class="field">
                        <label for="tag-slug">Slug (optional)</label>
                        <input id="tag-slug" name="slug" type="text" maxlength="64" placeholder="auto from name">
                        <span class="hint">Used in /tags/{slug}. Lowercase letters, numbers and dashes.</span>
                    </div>
                </div>
                <p><button class="btn" type="submit">Create tag</button></p>
            </form>
        </div>

        <div class="card">
            <h2>All tags (<?= e((string) count($tags)) ?>)</h2>
            <?php if ($tags): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th>Name</th><th>Slug</th><th>Projects</th><th>Docs</th><th>Posts</th><th>Total</th><th>Rename</th><th>Delete</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($tags as $tag): ?>
                        <tr>
                            <td><a href="/tags/<?= e($tag['slug']) ?>"><?= e($tag['name']) ?></a></td>
                            <td class="muted">/tags/<?= e($tag['slug']) ?></td>
                            <td><?= e((string) (int) $tag['project_count']) ?></td>
                            <td><?= e((string) (int) $tag['doc_count']) ?></td>
                            <td><?= e((string) (int) $tag['blog_count']) ?></td>
                            <td><span class="badge"><?= e((string) (int) $tag['total_count']) ?></span></td>
                            <td>
                                <form method="post" action="/admin/tags" style="display:flex;gap:8px">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="update">
                                    <input type="hidden" name="id" value="<?= e((string) (int) $tag['id']) ?>">
                                    <input name="name" type="text" maxlength="80" required value="<?= e($tag['name']) ?>" aria-label="New name for <?= e($tag['name']) ?>">
                                    <button class="btn btn-ghost" type="submit">Save</button>
                                </form>
                            </td>
                            <td>
                                <form method="post" action="/admin/tags" onsubmit="return confirm('Delete tag <?= e(addslashes((string) $tag['name'])) ?> and all its assignments?')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= e((string) (int) $tag['id']) ?>">
                                    <button class="btn btn-danger" type="submit">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <h3>No tags yet</h3>
                <p class="muted">Create the first tag above — the defaults (minecraft, discord-bot, ai, byok…) are seeded automatically when the database is reachable.</p>
            </div>
            <?php endif; ?>
        </div>
    </div>
</section>

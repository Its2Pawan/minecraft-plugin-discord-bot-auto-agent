<?php
/**
 * Admin: assign tags to docs + blog posts.
 * Expects: $docs (with tags), $posts (blog_posts()), $tags (all tags).
 * POSTs to /admin/content with action=assign, type=doc|blog,
 * key={slug}, tags="ai, byok" (empty clears the assignment).
 */
$docs = $docs ?? [];
$posts = $posts ?? [];
$tags = $tags ?? [];
$tagNames = static fn (array $list): string =>
    implode(', ', array_map(static fn (array $t): string => (string) $t['name'], $list));
?>
<section class="section">
    <div class="container">
        <p class="eyebrow">Admin</p>
        <h1>Content tags</h1>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/users">Users</a>
            <a class="btn btn-ghost" href="/admin/projects">Projects</a>
            <a class="btn btn-ghost" href="/admin/messages">Messages</a>
            <a class="btn btn-ghost" href="/admin/plans">Plans</a>
            <a class="btn btn-ghost" href="/admin/tags">Tags</a>
            <a class="btn btn-ghost" href="/admin/content" aria-current="page">Content</a>
        </p>
        <p class="muted">Type tags comma-separated and save — new tag names are created automatically. Saving an empty box clears the assignment; blog posts then fall back to their front-matter tags.</p>

        <datalist id="known-tags">
            <?php foreach ($tags as $tag): ?>
            <option value="<?= e($tag['name']) ?>"></option>
            <?php endforeach; ?>
        </datalist>

        <div class="card">
            <h2>Documentation (<?= e((string) count($docs)) ?>)</h2>
            <?php if ($docs): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th>Doc</th><th>Current tags</th><th>Assign tags</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($docs as $doc): ?>
                        <tr>
                            <td>
                                <a href="/docs/<?= e($doc['slug']) ?>"><?= e($doc['title']) ?></a>
                                <div class="muted">/docs/<?= e($doc['slug']) ?></div>
                            </td>
                            <td>
                                <?php if (!empty($doc['tags'])): ?>
                                    <?php foreach ($doc['tags'] as $tag): ?>
                                    <a class="badge" href="/tags/<?= e($tag['slug']) ?>"><?= e($tag['name']) ?></a>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <span class="muted">No tags</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <form method="post" action="/admin/content" style="display:flex;gap:8px">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="assign">
                                    <input type="hidden" name="type" value="doc">
                                    <input type="hidden" name="key" value="<?= e($doc['slug']) ?>">
                                    <input name="tags" type="text" list="known-tags" maxlength="500"
                                           value="<?= e($tagNames($doc['tags'] ?? [])) ?>"
                                           placeholder="ai, paper-plugin"
                                           aria-label="Tags for <?= e($doc['title']) ?>">
                                    <button class="btn btn-ghost" type="submit">Save</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <h3>No docs found</h3>
                <p class="muted">Add Markdown files to content/docs/ and they will appear here for tagging.</p>
            </div>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>Blog posts (<?= e((string) count($posts)) ?>)</h2>
            <?php if ($posts): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr><th>Post</th><th>Current tags</th><th>Assign tags</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($posts as $post): ?>
                        <tr>
                            <td>
                                <a href="/blog/<?= e($post['slug']) ?>"><?= e($post['title']) ?></a>
                                <div class="muted">/blog/<?= e($post['slug']) ?> · <?= e($post['date_label']) ?></div>
                            </td>
                            <td>
                                <?php if (!empty($post['tags'])): ?>
                                    <?php foreach ($post['tags'] as $tag): ?>
                                    <a class="badge" href="/tags/<?= e($tag['slug']) ?>"><?= e($tag['name']) ?></a>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <span class="muted">No tags</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <form method="post" action="/admin/content" style="display:flex;gap:8px">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="assign">
                                    <input type="hidden" name="type" value="blog">
                                    <input type="hidden" name="key" value="<?= e($post['slug']) ?>">
                                    <input name="tags" type="text" list="known-tags" maxlength="500"
                                           value="<?= e($tagNames($post['tags'] ?? [])) ?>"
                                           placeholder="ai, byok"
                                           aria-label="Tags for <?= e($post['title']) ?>">
                                    <button class="btn btn-ghost" type="submit">Save</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <h3>No blog posts found</h3>
                <p class="muted">Add Markdown files with front-matter to content/blog/ and they will appear here for tagging.</p>
            </div>
            <?php endif; ?>
        </div>
    </div>
</section>

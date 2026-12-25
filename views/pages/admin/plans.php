<?php /** Admin plan editor. Expects: $plans */ ?>
<section class="section">
    <div class="container">
        <h1>Plans</h1>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/users">Users</a>
            <a class="btn btn-ghost" href="/admin/projects">Projects</a>
            <a class="btn btn-ghost" href="/admin/messages">Messages</a>
            <a class="btn btn-ghost" href="/admin/plans">Plans</a>
        </p>
        <p class="muted">Edit price, credits and features for each plan, then save.
            Features: one per line (or a JSON array).</p>

        <?php if (empty($plans)): ?>
            <p class="muted">No plans found. Seed the plans table first.</p>
        <?php else: ?>
            <div class="grid grid-3">
                <?php foreach ($plans as $plan): ?>
                    <div class="card">
                        <h2><?= e($plan['name'] ?? 'Plan') ?></h2>
                        <p class="muted">Slug: <span class="badge"><?= e($plan['slug'] ?? '') ?></span></p>

                        <form class="form" method="post" action="/admin/plans">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= e($plan['id'] ?? '') ?>">

                            <label for="name-<?= e($plan['id'] ?? '') ?>">Name</label>
                            <input class="input" type="text" id="name-<?= e($plan['id'] ?? '') ?>"
                                   name="name" required value="<?= e($plan['name'] ?? '') ?>">

                            <label for="price-<?= e($plan['id'] ?? '') ?>">Price (₹)</label>
                            <input class="input" type="number" id="price-<?= e($plan['id'] ?? '') ?>"
                                   name="price" required min="0" step="0.01"
                                   value="<?= e($plan['price'] ?? 0) ?>">

                            <label for="credits-<?= e($plan['id'] ?? '') ?>">Credits</label>
                            <input class="input" type="number" id="credits-<?= e($plan['id'] ?? '') ?>"
                                   name="credits" required min="0" step="1"
                                   value="<?= e($plan['credits'] ?? 0) ?>">

                            <label for="features-<?= e($plan['id'] ?? '') ?>">Features (one per line)</label>
                            <textarea class="textarea" id="features-<?= e($plan['id'] ?? '') ?>"
                                      name="features" rows="6"><?= e($plan['features'] ?? '') ?></textarea>

                            <label for="sort-<?= e($plan['id'] ?? '') ?>">Sort order</label>
                            <input class="input" type="number" id="sort-<?= e($plan['id'] ?? '') ?>"
                                   name="sort" step="1" value="<?= e($plan['sort'] ?? 0) ?>">

                            <button class="btn" type="submit">Save plan</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

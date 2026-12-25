<?php
/**
 * Credits page.
 * Expects: $user, $balance, $transactions, $plans
 * Plan features may be a JSON array or newline-separated text.
 */
$credits_plan_features = static function ($features): array {
    $features = trim((string) $features);
    if ($features === '') {
        return [];
    }
    $decoded = json_decode($features, true);
    if (is_array($decoded)) {
        return array_values(array_filter(array_map('strval', $decoded)));
    }
    return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n|,/', $features))));
};
?>
<section class="section">
    <div class="container">
        <h1>Credits</h1>

        <div class="stats grid grid-3">
            <div class="card">
                <p class="muted">Current balance</p>
                <h2><?= e(number_format((int) ($balance ?? 0))) ?> credits</h2>
                <a class="btn" href="/builder">Build something</a>
            </div>
            <div class="card">
                <p class="muted">Account</p>
                <h2><?= e($user['username'] ?? '') ?></h2>
                <span class="badge"><?= e($user['role'] ?? 'user') ?></span>
            </div>
            <div class="card">
                <p class="muted">How credits work</p>
                <p>Every build spends credits. Signup credits are free;
                    top up with a plan below when you run low.</p>
            </div>
        </div>

        <div class="card">
            <h2>Plans</h2>
            <p class="muted">Online checkout is coming soon. Until then, credits are
                added manually by the admin after payment — contact us to top up.</p>

            <?php if (empty($plans)): ?>
                <p class="muted">No plans available yet.</p>
            <?php else: ?>
                <div class="grid grid-3">
                    <?php foreach ($plans as $plan): ?>
                        <div class="card">
                            <h3><?= e($plan['name'] ?? 'Plan') ?></h3>
                            <p>
                                <strong>₹<?= e(number_format((float) ($plan['price'] ?? 0), 2)) ?></strong>
                                · <?= e(number_format((int) ($plan['credits'] ?? 0))) ?> credits
                            </p>
                            <?php $features = $credits_plan_features($plan['features'] ?? ''); ?>
                            <?php if ($features): ?>
                                <ul>
                                    <?php foreach ($features as $feature): ?>
                                        <li><?= e($feature) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>Credit history</h2>
            <?php if (empty($transactions)): ?>
                <p class="muted">No credit activity yet.</p>
            <?php else: ?>
                <table class="table">
                    <thead>
                        <tr>
                            <th>Amount</th>
                            <th>Reason</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($transactions as $tx): ?>
                            <tr>
                                <td><?= e(((int) ($tx['amount'] ?? 0) > 0 ? '+' : '') . number_format((int) ($tx['amount'] ?? 0))) ?></td>
                                <td><?= e($tx['reason'] ?? '') ?></td>
                                <td class="muted"><?= e($tx['created_at'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>
</section>

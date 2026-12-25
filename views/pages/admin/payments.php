<?php
/**
 * Admin payments page.
 * Expects: $currency (active), $currencies (all), $gateways (masked
 * config), $payments (latest rows + username/email), $stats, $base_url.
 * API keys are shown masked only and are never editable here — they live
 * in .env. This form saves currency, symbols, rates and gateway toggles.
 */
$currency = $currency ?? ['code' => 'INR', 'symbol' => '₹', 'rate' => 1.0];
$currencies = $currencies ?? [];
$gateways = $gateways ?? [];
$payments = $payments ?? [];
$stats = $stats ?? ['total' => 0, 'paid' => 0, 'pending' => 0, 'failed' => 0];
$base_url = $base_url ?? '';
?>
<section class="section">
    <div class="container">
        <h1>Payments</h1>
        <p>
            <a class="btn btn-ghost" href="/admin">Overview</a>
            <a class="btn btn-ghost" href="/admin/users">Users</a>
            <a class="btn btn-ghost" href="/admin/projects">Projects</a>
            <a class="btn btn-ghost" href="/admin/messages">Messages</a>
            <a class="btn btn-ghost" href="/admin/plans">Plans</a>
            <a class="btn btn-ghost" href="/admin/payments">Payments</a>
        </p>

        <div class="stats grid grid-3">
            <div class="card">
                <p class="muted">Payments</p>
                <h2><?= e(number_format((int) $stats['total'])) ?></h2>
                <span class="badge"><?= e(number_format((int) $stats['paid'])) ?> paid</span>
                <span class="badge"><?= e(number_format((int) $stats['pending'])) ?> pending</span>
                <span class="badge"><?= e(number_format((int) $stats['failed'])) ?> failed</span>
            </div>
            <div class="card">
                <p class="muted">Active currency</p>
                <h2><?= e($currency['symbol']) ?> <?= e($currency['code']) ?></h2>
                <p class="muted">Rate: <?= e(rtrim(rtrim(number_format((float) $currency['rate'], 6), '0'), '.')) ?>
                    per 1 INR. Plan prices are stored in INR and converted.</p>
            </div>
            <div class="card">
                <p class="muted">Checkout gateways live</p>
                <?php $live = array_filter($gateways, static fn ($g) => !empty($g['enabled']) && !empty($g['configured'])); ?>
                <?php if ($live): ?>
                    <h2><?= e(implode(', ', array_column($live, 'label'))) ?></h2>
                <?php else: ?>
                    <h2>Manual only</h2>
                    <p class="muted">No gateway is enabled with keys — buyers get manual
                        payment instructions.</p>
                <?php endif; ?>
            </div>
        </div>

        <form class="form card" method="post" action="/admin/payments">
            <?= csrf_field() ?>
            <h2>Currency</h2>
            <p class="muted">Plan prices stay in INR in the database. The active currency is
                what buyers see and pay in; the rate is units of that currency per 1 INR
                (for example USD 0.012 means ₹499 ≈ $5.99).</p>

            <label for="currency">Active currency</label>
            <select class="select" id="currency" name="currency">
                <?php foreach ($currencies as $code => $c): ?>
                    <option value="<?= e($code) ?>"<?= $code === $currency['code'] ? ' selected' : '' ?>>
                        <?= e($c['symbol']) ?> <?= e($code) ?> — <?= e($c['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <div class="grid grid-2">
                <?php foreach ($currencies as $code => $c): ?>
                    <?php $lower = strtolower($code); ?>
                    <div class="card">
                        <h3><?= e($c['symbol']) ?> <?= e($code) ?> <span class="muted"><?= e($c['name']) ?></span></h3>
                        <label for="symbol-<?= e($lower) ?>">Symbol</label>
                        <input class="input" type="text" id="symbol-<?= e($lower) ?>"
                               name="symbol_<?= e($lower) ?>" maxlength="4"
                               value="<?= e($c['symbol']) ?>">
                        <label for="rate-<?= e($lower) ?>">Rate (per 1 INR)</label>
                        <?php if ($code === 'INR'): ?>
                            <input class="input" type="text" id="rate-<?= e($lower) ?>"
                                   value="1 (base currency)" disabled>
                        <?php else: ?>
                            <input class="input" type="number" id="rate-<?= e($lower) ?>"
                                   name="rate_<?= e($lower) ?>" min="0" step="0.000001"
                                   value="<?= e(rtrim(rtrim(number_format((float) $c['rate'], 6), '0'), '.')) ?>">
                        <?php endif; ?>
                        <p class="muted">Preview: ₹499 → <?= e(format_price(499, $c)) ?></p>
                    </div>
                <?php endforeach; ?>
            </div>

            <h2>Gateways</h2>
            <div class="alert alert-info">
                API keys come from the server <strong>.env</strong> file only and are shown
                masked below. They cannot be viewed or changed from this page — edit
                <strong>.env</strong> on the server, then use the toggles here.
            </div>

            <div class="grid grid-2">
                <?php foreach ($gateways as $gateway): ?>
                    <div class="card">
                        <h3><?= e($gateway['label']) ?>
                            <?php if (!empty($gateway['configured'])): ?>
                                <span class="badge">keys set</span>
                            <?php else: ?>
                                <span class="badge">missing: <?= e(implode(', ', $gateway['missing'])) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($gateway['enabled']) && !empty($gateway['configured'])): ?>
                                <span class="badge">live at checkout</span>
                            <?php endif; ?>
                        </h3>

                        <label>
                            <input type="checkbox" name="gateway_<?= e($gateway['name']) ?>" value="1"
                                <?= !empty($gateway['enabled']) ? 'checked' : '' ?>>
                            Enabled at checkout
                        </label>

                        <div class="table-wrap">
                            <table class="table">
                                <thead><tr><th>.env key</th><th>Value</th></tr></thead>
                                <tbody>
                                    <?php foreach ($gateway['keys'] as $envName => $masked): ?>
                                        <tr>
                                            <td class="mono"><?= e($envName) ?></td>
                                            <td class="mono"><?= e($masked) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="muted">Webhook URL:
                            <span class="mono"><?= e($base_url) ?>/webhooks/<?= e($gateway['name']) ?></span></p>
                    </div>
                <?php endforeach; ?>
            </div>

            <button class="btn" type="submit">Save payment settings</button>
        </form>

        <div class="card">
            <h2>Latest payments</h2>
            <?php if (empty($payments)): ?>
                <div class="empty-state">
                    <p class="muted">No payments yet. Buyers' manual requests and gateway
                        checkouts will appear here.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr><th>#</th><th>User</th><th>Plan</th><th>Amount</th>
                                <th>Gateway</th><th>Provider order</th><th>Credits</th>
                                <th>Status</th><th>Created</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($payments as $payment): ?>
                                <tr>
                                    <td><?= e((string) $payment['id']) ?></td>
                                    <td><?= e($payment['username'] ?? ('#' . (string) $payment['user_id'])) ?>
                                        <span class="muted"><?= e($payment['email'] ?? '') ?></span></td>
                                    <td><?= e($payment['plan_slug'] ?? '') ?></td>
                                    <td><?= e(format_money((int) $payment['amount_minor'], (string) $payment['currency'])) ?>
                                        <span class="muted"><?= e($payment['currency'] ?? '') ?></span></td>
                                    <td><?= e(gateway_label((string) ($payment['gateway'] ?? 'manual'))) ?></td>
                                    <td class="mono"><?= e($payment['provider_order_id'] ?? '') ?></td>
                                    <td><?= e(number_format((int) ($payment['credits'] ?? 0))) ?></td>
                                    <td><span class="badge"><?= e($payment['status'] ?? 'pending') ?></span></td>
                                    <td class="muted"><?= e($payment['created_at'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="muted">Manual payments stay “pending” here — after confirming the
                    money arrived, grant the credits from
                    <a href="/admin/users">Admin → Users</a>.</p>
            <?php endif; ?>
        </div>
    </div>
</section>

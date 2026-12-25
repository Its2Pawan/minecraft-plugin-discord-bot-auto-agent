<?php
/**
 * Buy credits page.
 * Expects: $user, $plans, $currency, $gateways (enabled+configured),
 *          $manual_only, $recent_payments, $razorpay_checkout (nullable)
 * Prices are INR in the DB (plans.price) and shown converted via
 * format_price() into the active currency.
 */
$plans = $plans ?? [];
$gateways = $gateways ?? [];
$currency = $currency ?? ['code' => 'INR', 'symbol' => '₹', 'rate' => 1.0];
$recent_payments = $recent_payments ?? [];
$razorpay_checkout = $razorpay_checkout ?? null;
$supportEmail = function_exists('env') ? (string) env('SUPPORT_EMAIL', 'support@rozhost.in') : 'support@rozhost.in';

$buy_plan_features = static function ($features): array {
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
        <p class="eyebrow">Credits</p>
        <h1>Buy credits</h1>
        <p class="muted">One-time credit packs — no subscription, no auto-renewal, no card
            stored on this site. Prices are shown in <?= e($currency['code']) ?>
            (<?= e($currency['symbol']) ?>)<?php if ($currency['code'] !== 'INR'): ?>, converted
            from INR at the current rate<?php endif; ?>. Your balance:
            <strong><?= e(number_format((int) ($user['credits'] ?? 0))) ?> credits</strong>.</p>

        <?php if (empty($gateways)): ?>
            <div class="alert alert-info">
                <strong>Manual payment:</strong> online checkout is not enabled right now.
                Pick a pack below and submit a request, or email
                <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a> /
                use the <a href="/contact">contact form</a> with the pack name and your
                account email. Credits are added by an admin once payment is confirmed —
                nothing is charged automatically.
            </div>
        <?php else: ?>
            <div class="alert alert-info">
                Pay securely with
                <?= e(implode(', ', array_column($gateways, 'label'))) ?>.
                Credits are added automatically as soon as the payment is confirmed.
                Prefer manual payment? Choose “Manual payment” in the gateway list.
            </div>
        <?php endif; ?>

        <?php if (empty($plans)): ?>
            <div class="empty-state card">
                <h2>No plans published yet</h2>
                <p class="muted">Credit packs are being configured. Email
                    <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a>
                    and we will tell you the current packs and prices.</p>
                <p><a class="btn" href="/contact">Ask about credits</a></p>
            </div>
        <?php else: ?>
            <div class="grid grid-3">
                <?php foreach ($plans as $plan): ?>
                    <?php $isFree = (float) ($plan['price'] ?? 0) <= 0; ?>
                    <article class="card">
                        <h2><?= e($plan['name'] ?? 'Plan') ?></h2>
                        <p>
                            <strong><?= e(format_price((float) ($plan['price'] ?? 0), $currency)) ?></strong>
                            <?php if ($currency['code'] !== 'INR' && !$isFree): ?>
                                <span class="muted">(₹<?= e(number_format((float) $plan['price'], 0)) ?> INR)</span>
                            <?php endif; ?>
                        </p>
                        <p class="mono"><?= e(number_format((int) ($plan['credits'] ?? 0))) ?> credits</p>
                        <?php $features = $buy_plan_features($plan['features'] ?? ''); ?>
                        <?php if ($features): ?>
                            <ul>
                                <?php foreach ($features as $feature): ?>
                                    <li><?= e($feature) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>

                        <?php if ($isFree): ?>
                            <span class="badge">Free plan</span>
                            <p class="muted">Starter credits are already on your account.</p>
                        <?php else: ?>
                            <form class="form" method="post" action="/buy-credits">
                                <?= csrf_field() ?>
                                <input type="hidden" name="plan_slug" value="<?= e($plan['slug'] ?? '') ?>">
                                <label for="gateway-<?= e($plan['slug'] ?? '') ?>">Payment method</label>
                                <select class="select" id="gateway-<?= e($plan['slug'] ?? '') ?>" name="gateway">
                                    <?php foreach ($gateways as $gateway): ?>
                                        <option value="<?= e($gateway['name']) ?>"><?= e($gateway['label']) ?></option>
                                    <?php endforeach; ?>
                                    <option value="manual">Manual payment (via support)</option>
                                </select>
                                <button class="btn" type="submit">
                                    <?= empty($gateways) ? 'Request manual top-up' : 'Buy ' . e($plan['name'] ?? 'plan') ?>
                                </button>
                            </form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2>Your recent payments</h2>
            <?php if (empty($recent_payments)): ?>
                <div class="empty-state">
                    <p class="muted">No payments yet. When you buy a pack it will show up here.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr><th>#</th><th>Plan</th><th>Amount</th><th>Gateway</th>
                                <th>Credits</th><th>Status</th><th>Date</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recent_payments as $payment): ?>
                                <tr>
                                    <td><?= e((string) $payment['id']) ?></td>
                                    <td><?= e($payment['plan_slug'] ?? '') ?></td>
                                    <td><?= e(format_money((int) $payment['amount_minor'], (string) $payment['currency'])) ?>
                                        <span class="muted"><?= e($payment['currency'] ?? '') ?></span></td>
                                    <td><?= e(gateway_label((string) ($payment['gateway'] ?? 'manual'))) ?></td>
                                    <td><?= e(number_format((int) ($payment['credits'] ?? 0))) ?></td>
                                    <td><span class="badge"><?= e($payment['status'] ?? 'pending') ?></span></td>
                                    <td class="muted"><?= e($payment['created_at'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <p class="muted">Payment confirmed but credits missing? Email
                <a href="mailto:<?= e($supportEmail) ?>"><?= e($supportEmail) ?></a>
                with the payment number above. Refunds follow the
                <a href="/legal/refund">Refund Policy</a>.</p>
        </div>
    </div>
</section>

<?php if (!empty($razorpay_checkout)): ?>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
(function () {
    var payload = <?= json_encode($razorpay_checkout, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    if (typeof Razorpay === 'undefined') { return; }
    var rzp = new Razorpay({
        key: payload.key,
        order_id: payload.order_id,
        amount: payload.amount,
        currency: payload.currency,
        name: payload.name,
        description: payload.description,
        prefill: payload.prefill || {},
        theme: { color: '#000000' },
        modal: {
            ondismiss: function () { window.location.href = '/buy-credits?cancelled=1'; }
        },
        handler: function (response) {
            var q = new URLSearchParams({
                gateway: 'razorpay',
                payment_id: String(payload.payment_id),
                razorpay_payment_id: response.razorpay_payment_id || '',
                razorpay_order_id: response.razorpay_order_id || '',
                razorpay_signature: response.razorpay_signature || ''
            });
            window.location.href = '/payments/return?' + q.toString();
        }
    });
    rzp.open();
})();
</script>
<?php endif; ?>

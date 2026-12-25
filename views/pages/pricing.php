<?php $plans = $plans ?? []; ?>
<section class="hero"><div class="container">
<p class="eyebrow">Pricing</p>
<h1>Credits, not subscriptions</h1>
<p class="muted">Buy a credit pack, spend credits per build or major iteration. No auto-renewal, no hidden charges, no card stored anywhere.</p>
<div class="alert alert-info"><strong>How payment works:</strong> credits are added manually by an admin after your payment is confirmed. There is no automatic payment gateway on this site — contact <a href="mailto:support@rozhost.in">support@rozhost.in</a> or use the <a href="/contact">contact form</a> to buy a pack, and your balance is topped up once payment is verified.</div>
</div><div class="container"><div class="card"><h2>Bring Your Own Key</h2><p>Free plan: 1 successful build per day. Bring your own API key (BYOK) — Groq, Gemini, OpenRouter and 30+ free providers — and builds are unlimited with no paid plan needed. Prices in INR ₹ by default.</p><p><a class="btn" href="/settings/api-keys">Add API key</a> <a class="btn btn-ghost" href="/docs/byok-api-keys">BYOK guide</a></p></div></div></section>

<section class="section"><div class="container">
<h2>Plans</h2>
<?php if ($plans): ?>
<div class="grid grid-3">
<?php foreach ($plans as $plan): ?>
<article class="card">
<?php if (!empty($plan['is_popular'])): ?><span class="badge">Popular</span><?php endif; ?>
<h3><?= e($plan['name']) ?></h3>
<?php if ($plan['description'] !== ''): ?><p class="muted"><?= e($plan['description']) ?></p><?php endif; ?>
<?php if ($plan['price_inr'] !== null): ?><p><strong>&#8377;<?= e(number_format($plan['price_inr'], 0)) ?></strong><?php if ($plan['billing_period'] !== ''): ?> <span class="muted">/ <?= e($plan['billing_period']) ?></span><?php endif; ?></p><?php endif; ?>
<?php if ($plan['credits'] !== null): ?><p class="mono"><?= e((string) $plan['credits']) ?> credits</p><?php endif; ?>
<?php if ($plan['features']): ?><ul><?php foreach ($plan['features'] as $feature): ?><li><?= e($feature) ?></li><?php endforeach; ?></ul><?php endif; ?>
<p><a class="btn" href="/contact">Buy via support</a></p>
</article>
<?php endforeach; ?>
</div>

<h2>Compare plans</h2>
<div class="table">
<table>
<thead><tr><th>Plan</th><th>Price</th><th>Credits</th><th>What is included</th></tr></thead>
<tbody>
<?php foreach ($plans as $plan): ?>
<tr>
<td><?= e($plan['name']) ?><?php if (!empty($plan['is_popular'])): ?> <span class="badge">Popular</span><?php endif; ?></td>
<td><?php if ($plan['price_inr'] !== null): ?>&#8377;<?= e(number_format($plan['price_inr'], 0)) ?><?php if ($plan['billing_period'] !== ''): ?> / <?= e($plan['billing_period']) ?><?php endif; ?><?php else: ?><span class="muted">Ask support</span><?php endif; ?></td>
<td><?= $plan['credits'] !== null ? e((string) $plan['credits']) : '<span class="muted">—</span>' ?></td>
<td><?= $plan['features'] ? e(implode(', ', $plan['features'])) : e($plan['description']) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php else: ?>
<div class="card">
<h3>No plans published yet</h3>
<p class="muted">Credit packs are being configured. Email <a href="mailto:support@rozhost.in">support@rozhost.in</a> and we will tell you the current packs and prices — nothing is charged automatically, ever.</p>
<p><a class="btn" href="/contact">Ask about credits</a></p>
</div>
<?php endif; ?>
</div></section>

<section class="section"><div class="container">
<h2>Billing FAQ</h2>
<div class="faq">
<details><summary>Is there an automatic payment gateway?</summary><p class="muted">No. Credits are added manually by an admin after payment confirmation. This keeps things simple and means no card details are ever collected or stored by this site.</p></details>
<details><summary>Do credits expire?</summary><p class="muted">Credits stay on your account while it is active, unless a specific pack states otherwise at purchase time. If anything changes, it will be announced before it affects your balance.</p></details>
<details><summary>What does one build cost?</summary><p class="muted">Cost depends on project size and complexity and is shown before you confirm generation, so you can approve the plan checkpoint before credits are spent.</p></details>
<details><summary>Can I transfer credits to another account?</summary><p class="muted">No. Credits are non-transferable and tied to the account that bought them, as stated in the <a href="/legal/terms">Terms of Service</a>.</p></details>
<details><summary>What about refunds?</summary><p class="muted">Refund requests are reviewed manually — see the <a href="/legal/refund">Refund Policy</a> for what qualifies and how to ask.</p></details>
<details><summary>Will I be charged automatically next month?</summary><p class="muted">Never. There is no subscription and no auto-renewal. You only pay when you choose to buy another credit pack.</p></details>
</div>
</div></section>

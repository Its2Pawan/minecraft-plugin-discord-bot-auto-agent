<?php
/**
 * Its2Pawan AI Builder — payment controllers.
 *
 * Routes needed in src/app.php (router owner adds these):
 *   GET  /buy-credits            page_buy_credits()
 *   POST /buy-credits            buy_credits_submit()
 *   GET  /payments/return        payment_return()
 *   POST /webhooks/razorpay      webhook_razorpay()
 *   POST /webhooks/stripe        webhook_stripe()
 *   POST /webhooks/adyen         webhook_adyen()
 *   POST /webhooks/famgateway    webhook_famgateway()
 *   GET  /admin/payments         admin_payments()
 *   POST /admin/payments         admin_payments_save()
 *
 * IMPORTANT: the router must exempt /webhooks/* from its blanket POST
 * CSRF check — providers cannot send a CSRF token; each webhook handler
 * verifies the provider signature instead.
 *
 * Credits are granted exactly once via mark_payment_paid(), whether the
 * return page or a webhook gets there first.
 */

declare(strict_types=1);

require_once __DIR__ . '/payments.php';

/* ------------------------------------------------------------------ helpers */

function payments_input(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

/** Paid plans a user can buy (free plan is not purchasable). */
function payments_plans(): array
{
    try {
        $rows = db()->query('SELECT * FROM plans ORDER BY sort ASC, price ASC')
            ->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        return [];
    }
    return is_array($rows) ? $rows : [];
}

function payments_plan_by_slug(string $slug): ?array
{
    try {
        $stmt = db()->prepare('SELECT * FROM plans WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    } catch (Throwable) {
        return null;
    }
}

function payments_manual_instructions(array $plan, array $currency): string
{
    $support = (string) env('SUPPORT_EMAIL', 'support@rozhost.in');
    return 'Manual payment: email ' . $support . ' (or use the contact form) with the plan name "'
        . (string) ($plan['name'] ?? '') . '" (' . format_price((float) ($plan['price'] ?? 0), $currency)
        . ') and your account email. Credits are added by an admin once payment is confirmed — '
        . 'nothing is charged automatically.';
}

function payments_json(array $data, int $status = 200): void
{
    if (function_exists('json_response')) {
        json_response($data, $status); // exits
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function payments_raw_body(): string
{
    $raw = file_get_contents('php://input');
    return is_string($raw) ? $raw : '';
}

/**
 * Find our payment row from webhook identifiers: metadata payment_id
 * first, then provider order id / our reference.
 */
function payments_find(mixed $paymentId, string $providerOrderId): ?array
{
    $id = (int) $paymentId;
    if ($id > 0) {
        $payment = payment_by_id($id);
        if ($payment !== null) {
            return $payment;
        }
    }
    return $providerOrderId !== '' ? payment_by_provider_order($providerOrderId) : null;
}

/* -------------------------------------------------------------- buy credits */

/** GET /buy-credits */
function page_buy_credits(): void
{
    $user = require_login();
    payments_ensure_schema();

    $currency = currency_config();
    $gateways = enabled_gateways();

    $recent = [];
    try {
        $stmt = db()->prepare(
            'SELECT * FROM payments WHERE user_id = ? ORDER BY id DESC LIMIT 10'
        );
        $stmt->execute([(int) $user['id']]);
        $recent = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable) {
        $recent = [];
    }

    // Razorpay Checkout.js payload stashed by buy_credits_submit().
    $razorpayCheckout = null;
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['_razorpay_checkout'])) {
        $razorpayCheckout = $_SESSION['_razorpay_checkout'];
        unset($_SESSION['_razorpay_checkout']);
    }
    if (isset($_GET['cancelled'])) {
        flash('Checkout cancelled — no payment was taken.', 'info');
    }

    view('pages/buy-credits', [
        'title'             => 'Buy credits — Its2Pawan AI Builder',
        'meta_description'  => 'Buy a credit pack for Its2Pawan AI Builder. No subscription, no auto-renewal.',
        'breadcrumbs'       => [
            ['label' => 'Home', 'url' => '/'],
            ['label' => 'Credits', 'url' => '/credits'],
            ['label' => 'Buy credits', 'url' => ''],
        ],
        'user'              => $user,
        'plans'             => payments_plans(),
        'currency'          => $currency,
        'gateways'          => $gateways,
        'manual_only'       => $gateways === [],
        'recent_payments'   => $recent,
        'razorpay_checkout' => $razorpayCheckout,
    ]);
}

/** POST /buy-credits — plan_slug + gateway */
function buy_credits_submit(): void
{
    $user = require_login();
    csrf_check();
    payments_ensure_schema();

    $plan = payments_plan_by_slug(payments_input('plan_slug'));
    if ($plan === null) {
        flash('That plan does not exist.', 'error');
        redirect('/buy-credits');
    }
    if ((float) ($plan['price'] ?? 0) <= 0) {
        flash('The ' . (string) $plan['name'] . ' plan is free — no payment needed.', 'info');
        redirect('/credits');
    }

    $currency = currency_config();
    $amountMinor = plan_amount_minor($plan, $currency);
    $gateway = strtolower(payments_input('gateway', 'manual'));
    $enabledNames = array_column(enabled_gateways(), 'name');

    // Manual fallback: no gateway chosen/enabled. Record the intent so an
    // admin can see and fulfil it, then show instructions. No fake success.
    if ($gateway === 'manual' || !in_array($gateway, $enabledNames, true)) {
        $payment = payment_create($user, $plan, 'manual', $currency, $amountMinor);
        flash(payments_manual_instructions($plan, $currency)
            . ($payment !== null ? ' Your request reference is #' . (int) $payment['id'] . '.' : ''), 'info');
        redirect('/buy-credits');
    }

    $payment = payment_create($user, $plan, $gateway, $currency, $amountMinor);
    if ($payment === null) {
        flash('Could not start the payment. Please try again or use manual payment.', 'error');
        redirect('/buy-credits');
    }

    $order = create_gateway_order($gateway, $user, $plan, $payment);
    if (!$order['ok']) {
        mark_payment_failed((int) $payment['id']);
        flash(($order['error'] ?? 'Payment could not be started.') . ' '
            . payments_manual_instructions($plan, $currency), 'error');
        redirect('/buy-credits');
    }

    if (!empty($order['provider_order_id'])) {
        payment_update_provider_order((int) $payment['id'], (string) $order['provider_order_id']);
    }

    if (!empty($order['checkout_url'])) {
        redirect((string) $order['checkout_url']);
    }

    // Razorpay: no hosted URL — stash the Checkout.js payload and let the
    // buy page open the modal.
    if (!empty($order['checkout']) && session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['_razorpay_checkout'] = $order['checkout'];
        flash('Complete your payment in the Razorpay window.', 'info');
        redirect('/buy-credits');
    }

    mark_payment_failed((int) $payment['id']);
    flash('Payment could not be started. ' . payments_manual_instructions($plan, $currency), 'error');
    redirect('/buy-credits');
}

/* ------------------------------------------------------------ return page */

/**
 * GET /payments/return?gateway=...&payment_id=... (+ provider params)
 * Verifies with the provider server-side; credits land exactly once.
 */
function payment_return(): void
{
    $user = require_login();
    payments_ensure_schema();

    $paymentId = (int) payments_input('payment_id', '0');
    $payment = $paymentId > 0 ? payment_by_id($paymentId) : null;
    if ($payment === null) {
        // Fall back to provider identifiers when payment_id was dropped.
        $providerOrderId = payments_input('session_id')
            ?: payments_input('razorpay_order_id')
            ?: payments_input('sessionId')
            ?: payments_input('order_id');
        $payment = $providerOrderId !== '' ? payment_by_provider_order($providerOrderId) : null;
    }
    if ($payment === null || (int) $payment['user_id'] !== (int) $user['id']) {
        flash('We could not find that payment on your account.', 'error');
        redirect('/buy-credits');
    }

    if (($payment['status'] ?? '') === 'paid') {
        flash('Payment already confirmed — your credits are on your account.', 'success');
        redirect('/credits');
    }

    $result = verify_gateway_payment($payment, $_GET);
    if ($result['status'] === 'paid') {
        $marked = mark_payment_paid((int) $payment['id']);
        if ($marked['credited'] || $marked['already_paid']) {
            flash('Payment successful — ' . number_format((int) $payment['credits'])
                . ' credits added to your account.', 'success');
            redirect('/credits');
        }
        flash('Payment received but credits could not be added automatically. '
            . 'Contact support with payment #' . (int) $payment['id'] . '.', 'error');
        redirect('/credits');
    }
    if ($result['status'] === 'failed') {
        mark_payment_failed((int) $payment['id']);
        flash(($result['error'] ?? 'Payment failed.') . ' No credits were added and '
            . 'you can try again or use manual payment.', 'error');
        redirect('/buy-credits');
    }

    flash('Payment is still being confirmed by ' . gateway_label((string) $payment['gateway'])
        . '. Credits are added automatically once it clears — check back in a minute.', 'info');
    redirect('/credits');
}

/* ----------------------------------------------------------------- webhooks */

/** POST /webhooks/razorpay */
function webhook_razorpay(): void
{
    payments_ensure_schema();
    $raw = payments_raw_body();
    $signature = (string) ($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '');
    if (!verify_razorpay_webhook($raw, $signature)) {
        payments_json(['ok' => false, 'error' => 'invalid signature'], 401);
    }
    $event = json_decode($raw, true);
    $eventName = (string) ($event['event'] ?? '');
    $entity = $event['payload']['payment']['entity']
        ?? $event['payload']['order']['entity']
        ?? [];
    if (!is_array($entity)) {
        $entity = [];
    }
    $notes = is_array($entity['notes'] ?? null) ? $entity['notes'] : [];
    $payment = payments_find(
        $notes['payment_id'] ?? 0,
        (string) ($entity['order_id'] ?? $entity['id'] ?? '')
    );
    if ($payment === null) {
        payments_json(['ok' => true, 'ignored' => 'unknown payment']);
    }

    if (in_array($eventName, ['payment.captured', 'order.paid'], true)) {
        // order.paid entity amount is amount_paid; payment entity is amount.
        $amount = $entity['amount'] ?? $entity['amount_paid'] ?? null;
        if (!payments_amount_matches($payment, $amount, $entity['currency'] ?? null)) {
            error_log('[payments] razorpay webhook amount mismatch for payment #' . $payment['id']);
            payments_json(['ok' => false, 'error' => 'amount mismatch'], 422);
        }
        $marked = mark_payment_paid((int) $payment['id']);
        payments_json(['ok' => true, 'credited' => $marked['credited'],
                       'already_paid' => $marked['already_paid']]);
    }
    if ($eventName === 'payment.failed') {
        mark_payment_failed((int) $payment['id']);
    }
    payments_json(['ok' => true, 'ignored' => $eventName]);
}

/** POST /webhooks/stripe */
function webhook_stripe(): void
{
    payments_ensure_schema();
    $raw = payments_raw_body();
    $signature = (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '');
    if (!verify_stripe_webhook($raw, $signature)) {
        payments_json(['ok' => false, 'error' => 'invalid signature'], 401);
    }
    $event = json_decode($raw, true);
    $eventName = (string) ($event['type'] ?? '');
    $object = $event['data']['object'] ?? [];
    if (!is_array($object)) {
        $object = [];
    }
    $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : [];
    $payment = payments_find(
        $metadata['payment_id'] ?? $object['client_reference_id'] ?? 0,
        (string) ($object['id'] ?? '')
    );
    if ($payment === null) {
        payments_json(['ok' => true, 'ignored' => 'unknown payment']);
    }

    $isPaid = ($eventName === 'checkout.session.completed'
            && ($object['payment_status'] ?? '') === 'paid')
        || $eventName === 'payment_intent.succeeded';
    if ($isPaid) {
        $amount = $object['amount_total'] ?? $object['amount_received'] ?? $object['amount'] ?? null;
        if (!payments_amount_matches($payment, $amount, $object['currency'] ?? null)) {
            error_log('[payments] stripe webhook amount mismatch for payment #' . $payment['id']);
            payments_json(['ok' => false, 'error' => 'amount mismatch'], 422);
        }
        $marked = mark_payment_paid((int) $payment['id']);
        payments_json(['ok' => true, 'credited' => $marked['credited'],
                       'already_paid' => $marked['already_paid']]);
    }
    if (in_array($eventName, ['checkout.session.expired', 'payment_intent.payment_failed'], true)) {
        mark_payment_failed((int) $payment['id']);
    }
    payments_json(['ok' => true, 'ignored' => $eventName]);
}

/**
 * POST /webhooks/adyen
 * Adyen expects the literal body "[accepted]" on success (anything else
 * makes it retry), so this handler answers plain text, not JSON.
 */
function webhook_adyen(): void
{
    payments_ensure_schema();
    $payload = json_decode(payments_raw_body(), true);
    $items = $payload['notificationItems'] ?? [];
    if (!is_array($items) || $items === []) {
        http_response_code(400);
        echo 'invalid payload';
        exit;
    }

    foreach ($items as $entry) {
        $item = $entry['NotificationRequestItem'] ?? null;
        if (!is_array($item)) {
            continue;
        }
        $verified = verify_adyen_webhook($item);
        if ($verified !== true) {
            // false = bad HMAC, null = ADYEN_HMAC_KEY not set. Either way
            // an unverifiable notification never credits anyone.
            error_log('[payments] adyen webhook rejected (hmac '
                . ($verified === null ? 'key not configured' : 'mismatch') . ')');
            http_response_code(401);
            echo 'invalid signature';
            exit;
        }

        $reference = (string) ($item['merchantReference'] ?? '');
        $payment = payment_by_provider_order($reference);
        if ($payment === null && preg_match('/^pay_(\d+)_/', $reference, $m)) {
            $payment = payment_by_id((int) $m[1]);
        }
        if ($payment === null) {
            continue;
        }

        $success = ($item['success'] ?? null) === true
            || (string) ($item['success'] ?? '') === 'true';
        if (($item['eventCode'] ?? '') === 'AUTHORISATION' && $success) {
            $amount = is_array($item['amount'] ?? null) ? $item['amount'] : [];
            if (!payments_amount_matches($payment, $amount['value'] ?? null, $amount['currency'] ?? null)) {
                error_log('[payments] adyen webhook amount mismatch for payment #' . $payment['id']);
                continue;
            }
            mark_payment_paid((int) $payment['id']);
        } elseif (($item['eventCode'] ?? '') === 'AUTHORISATION' && !$success) {
            mark_payment_failed((int) $payment['id']);
        }
    }

    http_response_code(200);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '[accepted]';
    exit;
}

/** POST /webhooks/famgateway — payload status is re-verified via the API. */
function webhook_famgateway(): void
{
    payments_ensure_schema();
    $payload = json_decode(payments_raw_body(), true);
    if (!is_array($payload)) {
        // Some providers post form-encoded webhooks.
        $payload = $_POST;
    }
    $result = verify_famgateway_webhook(is_array($payload) ? $payload : []);
    if ($result === null) {
        payments_json(['ok' => true, 'ignored' => 'unknown payment']);
    }
    $payment = $result['payment'];
    if ($result['status'] === 'paid') {
        $marked = mark_payment_paid((int) $payment['id']);
        payments_json(['ok' => true, 'credited' => $marked['credited'],
                       'already_paid' => $marked['already_paid']]);
    }
    if ($result['status'] === 'failed') {
        mark_payment_failed((int) $payment['id']);
        payments_json(['ok' => true, 'status' => 'failed']);
    }
    // Still pending (or the verify API is unreachable): 200 so the provider
    // does not hammer retries; the return page / a later webhook settles it.
    payments_json(['ok' => true, 'status' => 'pending']);
}

/* -------------------------------------------------------------------- admin */

/** GET /admin/payments */
function admin_payments(): void
{
    $admin = require_admin();
    payments_ensure_schema();

    $payments = [];
    $stats = ['total' => 0, 'paid' => 0, 'pending' => 0, 'failed' => 0];
    try {
        $payments = db()->query(
            'SELECT p.*, u.username, u.email
             FROM payments p LEFT JOIN users u ON u.id = p.user_id
             ORDER BY p.id DESC LIMIT 100'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach (db()->query('SELECT status, COUNT(*) AS c FROM payments GROUP BY status')
                     ->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stats['total'] += (int) $row['c'];
            if (isset($stats[(string) $row['status']])) {
                $stats[(string) $row['status']] = (int) $row['c'];
            }
        }
    } catch (Throwable) {
        $payments = [];
    }

    $gateways = [];
    foreach (gateway_names() as $name) {
        $gateways[] = gateway_config($name);
    }

    view('pages/admin/payments', [
        'title'       => 'Payments — Its2Pawan AI Builder',
        'breadcrumbs' => [
            ['label' => 'Home', 'url' => '/'],
            ['label' => 'Admin', 'url' => '/admin'],
            ['label' => 'Payments', 'url' => ''],
        ],
        'user'        => $admin,
        'currency'    => currency_config(),
        'currencies'  => currencies(),
        'gateways'    => $gateways,
        'payments'    => $payments,
        'stats'       => $stats,
        'base_url'    => payments_base_url(),
    ]);
}

/**
 * POST /admin/payments
 * Saves ONLY non-secret settings: active currency, symbols, rates and
 * gateway on/off toggles. API keys live in .env and are never accepted
 * from (or written by) this form.
 */
function admin_payments_save(): void
{
    require_admin();
    csrf_check();
    payments_ensure_schema();

    $all = currencies();
    $code = strtoupper(payments_input('currency', 'INR'));
    if (!isset($all[$code])) {
        flash('Unknown currency.', 'error');
        redirect('/admin/payments');
    }
    setting_set('currency', $code);

    foreach ($all as $currencyCode => $currency) {
        $lower = strtolower($currencyCode);
        if ($currencyCode !== 'INR') {
            $rate = payments_input('rate_' . $lower);
            if ($rate !== '') {
                if (!is_numeric($rate) || (float) $rate <= 0) {
                    flash('Rate for ' . $currencyCode . ' must be a positive number '
                        . '(units of ' . $currencyCode . ' per 1 INR).', 'error');
                    redirect('/admin/payments');
                }
                setting_set('currency_rate_' . $lower, (string) (float) $rate);
            }
        }
        $symbol = payments_input('symbol_' . $lower);
        if ($symbol !== '' && mb_strlen($symbol) <= 4) {
            setting_set('currency_symbol_' . $lower, $symbol);
        }
    }

    foreach (gateway_names() as $name) {
        $enabled = isset($_POST['gateway_' . $name]) && $_POST['gateway_' . $name] === '1';
        setting_set('gateway_' . $name . '_enabled', $enabled ? '1' : '0');
    }

    flash('Payment settings saved. API keys are read from .env and were not changed.', 'success');
    redirect('/admin/payments');
}

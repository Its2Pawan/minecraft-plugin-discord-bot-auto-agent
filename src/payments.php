<?php
/**
 * Its2Pawan AI Builder — payments + currency.
 *
 * Money model (read this before touching amounts):
 *   plans.price          REAL, price in INR rupees (e.g. 499 = ₹499).
 *   payments.amount_minor INTEGER, minor units of payments.currency
 *                         (paise for INR, cents for USD/EUR/GBP).
 *   currency rate        units of that currency per 1 INR
 *                         (INR rate is always 1; USD ~0.012, ...).
 *   amount_minor = round(plans.price * rate * 100)
 *
 * Gateways: razorpay | stripe | adyen | famgateway. Keys come from the
 * environment ONLY (never the DB, never the admin form). A gateway with no
 * keys, or toggled off, returns a manual-payment error from
 * create_gateway_order() — this file never fakes a successful order.
 *
 * Tables (also added to the core schema; created defensively here so this
 * module works even before the schema file is updated):
 *   settings(key PRIMARY KEY, value)
 *   payments(id, user_id, plan_slug, amount_minor, currency, gateway,
 *            provider_order_id, status, credits, created_at, updated_at)
 *   status: pending | paid | failed | cancelled
 */

declare(strict_types=1);

/* ------------------------------------------------------------- schema guard */

/** Create settings/payments if the core schema has not caught up yet. */
function payments_ensure_schema(): bool
{
    static $done = null;
    if ($done !== null) {
        return $done;
    }
    try {
        $pdo = db();
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS settings (
                key   TEXT PRIMARY KEY,
                value TEXT NOT NULL DEFAULT ''
            )"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS payments (
                id                INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id           INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                plan_slug         TEXT    NOT NULL DEFAULT '',
                amount_minor      INTEGER NOT NULL DEFAULT 0,
                currency          TEXT    NOT NULL DEFAULT 'INR',
                gateway           TEXT    NOT NULL DEFAULT 'manual',
                provider_order_id TEXT    NOT NULL DEFAULT '',
                status            TEXT    NOT NULL DEFAULT 'pending',
                credits           INTEGER NOT NULL DEFAULT 0,
                created_at        TEXT    NOT NULL DEFAULT (datetime('now')),
                updated_at        TEXT    NOT NULL DEFAULT (datetime('now'))
            )"
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_payments_user_id ON payments (user_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_payments_status ON payments (status)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_payments_provider_order_id ON payments (provider_order_id)');
        $done = true;
    } catch (Throwable $ex) {
        error_log('[payments] schema guard failed: ' . $ex->getMessage());
        $done = false;
    }
    return $done;
}

/* ----------------------------------------------------------------- settings */

function setting_get(string $key, ?string $default = null): ?string
{
    if (!payments_ensure_schema()) {
        return $default;
    }
    try {
        $stmt = db()->prepare('SELECT value FROM settings WHERE key = ? LIMIT 1');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? $default : (string) $value;
    } catch (Throwable) {
        return $default;
    }
}

function setting_set(string $key, string $value): bool
{
    if (!payments_ensure_schema()) {
        return false;
    }
    try {
        $stmt = db()->prepare(
            'INSERT INTO settings (key, value) VALUES (?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        );
        return $stmt->execute([$key, $value]);
    } catch (Throwable $ex) {
        error_log('[payments] setting_set failed: ' . $ex->getMessage());
        return false;
    }
}

/* ----------------------------------------------------------------- currency */

/**
 * Supported currencies with symbol + rate (units per 1 INR).
 * Rate/symbol resolution order: settings table -> env -> built-in default.
 *   settings: currency_rate_usd, currency_symbol_usd, ...
 *   env:      CURRENCY_RATE_USD, CURRENCY_SYMBOL_USD, ...
 *
 * @return array<string, array{code:string,name:string,symbol:string,rate:float}>
 */
function currencies(): array
{
    $defaults = [
        'INR' => ['name' => 'Indian Rupee', 'symbol' => '₹', 'rate' => 1.0],
        'USD' => ['name' => 'US Dollar',    'symbol' => '$', 'rate' => 0.012],
        'EUR' => ['name' => 'Euro',         'symbol' => '€', 'rate' => 0.011],
        'GBP' => ['name' => 'British Pound','symbol' => '£', 'rate' => 0.0095],
    ];

    $out = [];
    foreach ($defaults as $code => $def) {
        $lower = strtolower($code);
        $rate = setting_get('currency_rate_' . $lower);
        if ($rate === null || $rate === '') {
            $rate = env('CURRENCY_RATE_' . $code);
        }
        $rate = is_numeric($rate) && (float) $rate > 0 ? (float) $rate : $def['rate'];
        if ($code === 'INR') {
            $rate = 1.0; // INR is the base currency; its rate never moves.
        }

        $symbol = setting_get('currency_symbol_' . $lower);
        if ($symbol === null || $symbol === '') {
            $symbol = env('CURRENCY_SYMBOL_' . $code);
        }
        $symbol = is_string($symbol) && trim($symbol) !== '' ? trim($symbol) : $def['symbol'];

        $out[$code] = [
            'code'   => $code,
            'name'   => $def['name'],
            'symbol' => $symbol,
            'rate'   => $rate,
        ];
    }
    return $out;
}

/**
 * The active display/charge currency.
 * Resolution: settings 'currency' -> env APP_CURRENCY -> INR (₹, rate 1).
 *
 * @return array{code:string,name:string,symbol:string,rate:float,
 *               supported:array<string,array>}
 */
function currency_config(): array
{
    $all = currencies();
    $code = strtoupper(trim((string) (setting_get('currency') ?? '')));
    if (!isset($all[$code])) {
        $code = strtoupper(trim((string) env('APP_CURRENCY', 'INR')));
    }
    if (!isset($all[$code])) {
        $code = 'INR';
    }
    $active = $all[$code];
    $active['supported'] = $all;
    return $active;
}

/**
 * Format a plan price. $inr is INR rupees (plans.price); it is converted
 * into the active currency with that currency's rate.
 *   format_price(499)  -> "₹499" (INR active) or "$5.99" (USD, rate 0.012)
 */
function format_price(float $inr, ?array $currency = null): string
{
    $currency ??= currency_config();
    $converted = $inr * (float) $currency['rate'];
    $decimals = abs($converted - round($converted)) < 0.005 ? 0 : 2;
    return $currency['symbol'] . number_format($converted, $decimals);
}

/**
 * Format an amount already stored in minor units (payments.amount_minor).
 * $currencyCode defaults to the active currency.
 *   format_money(49900, 'INR') -> "₹499" ; format_money(599, 'USD') -> "$5.99"
 */
function format_money(int $amountMinor, ?string $currencyCode = null): string
{
    $all = currencies();
    $code = strtoupper(trim((string) ($currencyCode ?? '')));
    $currency = $all[$code] ?? currency_config();
    $major = $amountMinor / 100;
    $decimals = $amountMinor % 100 === 0 ? 0 : 2;
    return $currency['symbol'] . number_format($major, $decimals);
}

/** Minor units to charge for a plan in the given (or active) currency. */
function plan_amount_minor(array $plan, ?array $currency = null): int
{
    $currency ??= currency_config();
    return (int) round(((float) ($plan['price'] ?? 0)) * (float) $currency['rate'] * 100);
}

/* ------------------------------------------------------------------ secrets */

/** Mask a key for display: "rzp_live_••••a1b2". Empty keys read "not set". */
function mask_key(?string $key): string
{
    $key = trim((string) $key);
    if ($key === '') {
        return 'not set';
    }
    if (strlen($key) <= 8) {
        return '••••••••';
    }
    return substr($key, 0, 4) . '••••' . substr($key, -4);
}

/** @return string[] */
function gateway_names(): array
{
    return ['razorpay', 'stripe', 'adyen', 'famgateway'];
}

function gateway_label(string $name): string
{
    return [
        'razorpay'   => 'Razorpay',
        'stripe'     => 'Stripe',
        'adyen'      => 'Adyen',
        'famgateway' => 'FamGateway',
        'manual'     => 'Manual payment',
    ][strtolower($name)] ?? ucfirst($name);
}

/**
 * Raw gateway secrets from env. Internal use only — never render these;
 * gateway_config() exposes masked values for the admin page.
 *
 * @return array<string,string> env-name => value ('' when unset)
 */
function gateway_secrets(string $name): array
{
    $get = static fn (string $key): string => trim((string) env($key, ''));
    switch (strtolower($name)) {
        case 'razorpay':
            return [
                'RAZORPAY_KEY_ID'         => $get('RAZORPAY_KEY_ID'),
                'RAZORPAY_KEY_SECRET'     => $get('RAZORPAY_KEY_SECRET'),
                'RAZORPAY_WEBHOOK_SECRET' => $get('RAZORPAY_WEBHOOK_SECRET'),
            ];
        case 'stripe':
            return [
                'STRIPE_SECRET_KEY'      => $get('STRIPE_SECRET_KEY'),
                'STRIPE_PUBLISHABLE_KEY' => $get('STRIPE_PUBLISHABLE_KEY'),
                'STRIPE_WEBHOOK_SECRET'  => $get('STRIPE_WEBHOOK_SECRET'),
            ];
        case 'adyen':
            $merchant = $get('ADYEN_MERCHANT_ACCOUNT');
            if ($merchant === '') {
                $merchant = $get('ADYEN_MERCHANT');
            }
            return [
                'ADYEN_API_KEY'          => $get('ADYEN_API_KEY'),
                'ADYEN_MERCHANT_ACCOUNT' => $merchant,
                'ADYEN_CLIENT_KEY'       => $get('ADYEN_CLIENT_KEY'),
                'ADYEN_HMAC_KEY'         => $get('ADYEN_HMAC_KEY'),
                'ADYEN_ENVIRONMENT'      => $get('ADYEN_ENVIRONMENT') !== '' ? $get('ADYEN_ENVIRONMENT') : 'test',
                'ADYEN_LIVE_URL_PREFIX'  => $get('ADYEN_LIVE_URL_PREFIX'),
            ];
        case 'famgateway':
            return [
                'FAMGATEWAY_API_KEY'        => $get('FAMGATEWAY_API_KEY'),
                'FAMGATEWAY_WEBHOOK_SECRET' => $get('FAMGATEWAY_WEBHOOK_SECRET'),
            ];
        default:
            return [];
    }
}

/** Env keys that must be present before a gateway can take money. */
function gateway_required_keys(string $name): array
{
    return [
        'razorpay'   => ['RAZORPAY_KEY_ID', 'RAZORPAY_KEY_SECRET'],
        'stripe'     => ['STRIPE_SECRET_KEY'],
        'adyen'      => ['ADYEN_API_KEY', 'ADYEN_MERCHANT_ACCOUNT'],
        'famgateway' => ['FAMGATEWAY_API_KEY'],
    ][strtolower($name)] ?? [];
}

/**
 * Public (masked) gateway configuration for controllers/views.
 *
 * enabled resolution: settings toggle gateway_{name}_enabled ('1'/'0')
 * -> env {NAME}_ENABLED -> "keys are configured".
 *
 * @return array{name:string,label:string,enabled:bool,configured:bool,
 *               missing:string[],keys:array<string,string>}
 *         keys maps env-name => masked value (safe to render).
 */
function gateway_config(string $name): array
{
    $name = strtolower(trim($name));
    $secrets = gateway_secrets($name);
    $missing = [];
    foreach (gateway_required_keys($name) as $required) {
        if (($secrets[$required] ?? '') === '') {
            $missing[] = $required;
        }
    }
    $configured = $missing === [] && gateway_required_keys($name) !== [];

    $toggle = setting_get('gateway_' . $name . '_enabled');
    if ($toggle !== null && $toggle !== '') {
        $enabled = $toggle === '1';
    } elseif (env(strtoupper($name) . '_ENABLED') !== null) {
        $enabled = env_bool(strtoupper($name) . '_ENABLED', false);
    } else {
        $enabled = $configured;
    }

    $masked = [];
    foreach ($secrets as $envName => $value) {
        // Environment/prefix are not secrets; show them as-is.
        $masked[$envName] = in_array($envName, ['ADYEN_ENVIRONMENT', 'ADYEN_LIVE_URL_PREFIX'], true)
            ? ($value !== '' ? $value : 'not set')
            : mask_key($value);
    }

    return [
        'name'       => $name,
        'label'      => gateway_label($name),
        'enabled'    => $enabled,
        'configured' => $configured,
        'missing'    => $missing,
        'keys'       => $masked,
    ];
}

/** Gateways that can actually be offered at checkout right now. */
function enabled_gateways(): array
{
    $out = [];
    foreach (gateway_names() as $name) {
        $config = gateway_config($name);
        if ($config['enabled'] && $config['configured']) {
            $out[] = $config;
        }
    }
    return $out;
}

/** Absolute site base URL for return/webhook URLs. */
function payments_base_url(): string
{
    $base = rtrim(trim((string) env('APP_URL', '')), '/');
    if ($base !== '') {
        return $base;
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
}

/* -------------------------------------------------------------- HTTP client */

/**
 * Minimal HTTP call for gateway APIs (cURL, stream fallback).
 *
 * @param string[] $headers "Name: value" lines
 * @return array{status:int,body:string,json:?array,error:?string}
 */
function payments_http(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $method = strtoupper($method);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
        ]);
        if ($body !== null && $method !== 'GET') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        if ($raw === false) {
            $error = curl_error($ch);
            curl_close($ch);
            return ['status' => 0, 'body' => '', 'json' => null, 'error' => $error !== '' ? $error : 'request failed'];
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
    } else {
        $context = stream_context_create(['http' => [
            'method'        => $method,
            'header'        => implode("\r\n", $headers),
            'content'       => $body ?? '',
            'timeout'       => 30,
            'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            return ['status' => 0, 'body' => '', 'json' => null, 'error' => 'request failed'];
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }
    }

    $json = json_decode((string) $raw, true);
    return [
        'status' => $status,
        'body'   => (string) $raw,
        'json'   => is_array($json) ? $json : null,
        'error'  => null,
    ];
}

/** Human-readable provider error from a payments_http() result. */
function payments_provider_error(array $response, string $gateway): string
{
    $json = $response['json'] ?? null;
    $message = '';
    if (is_array($json)) {
        $message = (string) (
            $json['error']['description']      // Razorpay
            ?? $json['error']['message']       // Stripe
            ?? $json['message']                // Adyen / FamGateway
            ?? $json['error']                  // plain string error
            ?? ''
        );
        if (!is_string($message)) {
            $message = '';
        }
    }
    if ($message === '') {
        $message = (string) ($response['error'] ?? '');
    }
    if ($message === '') {
        $message = 'HTTP ' . (int) ($response['status'] ?? 0);
    }
    return gateway_label($gateway) . ' error: ' . $message;
}

/* ------------------------------------------------------------ payment rows */

/** Our own order reference, e.g. "pay_42_9f3ac21b". Sent to every gateway. */
function payment_reference(int $paymentId): string
{
    return 'pay_' . $paymentId . '_' . bin2hex(random_bytes(4));
}

/**
 * Insert a pending payment row and return it. provider_order_id starts as
 * our reference and is replaced with the provider's id once known.
 */
function payment_create(array $user, array $plan, string $gateway, array $currency, int $amountMinor): ?array
{
    if (!payments_ensure_schema()) {
        return null;
    }
    try {
        $stmt = db()->prepare(
            'INSERT INTO payments
                (user_id, plan_slug, amount_minor, currency, gateway,
                 provider_order_id, status, credits, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int) $user['id'],
            (string) ($plan['slug'] ?? ''),
            $amountMinor,
            (string) $currency['code'],
            strtolower($gateway),
            '',
            'pending',
            (int) ($plan['credits'] ?? 0),
            now(),
            now(),
        ]);
        $id = (int) db()->lastInsertId();
        $reference = payment_reference($id);
        db()->prepare('UPDATE payments SET provider_order_id = ? WHERE id = ?')
            ->execute([$reference, $id]);
        return payment_by_id($id);
    } catch (Throwable $ex) {
        error_log('[payments] payment_create failed: ' . $ex->getMessage());
        return null;
    }
}

function payment_by_id(int $id): ?array
{
    if (!payments_ensure_schema()) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM payments WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function payment_by_provider_order(string $providerOrderId): ?array
{
    if ($providerOrderId === '' || !payments_ensure_schema()) {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT * FROM payments WHERE provider_order_id = ? ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$providerOrderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function payment_update_provider_order(int $paymentId, string $providerOrderId): void
{
    if ($providerOrderId === '' || !payments_ensure_schema()) {
        return;
    }
    db()->prepare('UPDATE payments SET provider_order_id = ?, updated_at = ? WHERE id = ?')
        ->execute([$providerOrderId, now(), $paymentId]);
}

/**
 * Mark a payment paid and grant its credits exactly once.
 *
 * The status flip is a conditional UPDATE inside a transaction, so a
 * webhook and the return page racing each other can only credit once:
 * whoever flips pending/failed -> paid grants the credits (add_credits
 * joins this transaction), the loser sees 'already_paid'.
 *
 * Note: the transaction is opened with PDO::beginTransaction(), not
 * exec('BEGIN IMMEDIATE') — pdo_sqlite does not report manually begun
 * transactions through inTransaction(), which would make add_credits()
 * try to nest a second BEGIN and fail.
 *
 * @return array{credited:bool,already_paid:bool,error:?string}
 */
function mark_payment_paid(int $paymentId): array
{
    if (!payments_ensure_schema()) {
        return ['credited' => false, 'already_paid' => false, 'error' => 'payments table unavailable'];
    }
    $pdo = db();
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->beginTransaction();
    }
    try {
        // Flip first, read after: the UPDATE takes the write lock without
        // a stale read snapshot, so a racing confirmation simply waits
        // (busy_timeout) and then matches zero rows.
        $flip = $pdo->prepare(
            "UPDATE payments SET status = 'paid', updated_at = ?
             WHERE id = ? AND status IN ('pending', 'failed')"
        );
        $flip->execute([now(), $paymentId]);
        if ($flip->rowCount() !== 1) {
            $stmt = $pdo->prepare('SELECT status FROM payments WHERE id = ? LIMIT 1');
            $stmt->execute([$paymentId]);
            $status = $stmt->fetchColumn();
            if ($ownTransaction) {
                $pdo->commit();
            }
            if ($status === false) {
                return ['credited' => false, 'already_paid' => false, 'error' => 'payment not found'];
            }
            return [
                'credited'     => false,
                'already_paid' => $status === 'paid',
                'error'        => null,
            ];
        }

        $stmt = $pdo->prepare('SELECT * FROM payments WHERE id = ? LIMIT 1');
        $stmt->execute([$paymentId]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($payment)) {
            if ($ownTransaction) {
                $pdo->rollBack();
            }
            return ['credited' => false, 'already_paid' => false, 'error' => 'payment not found'];
        }

        $credits = (int) $payment['credits'];
        if ($credits > 0) {
            $balance = add_credits(
                (int) $payment['user_id'],
                $credits,
                'Payment #' . $paymentId . ' (' . gateway_label((string) $payment['gateway'])
                    . ', plan ' . (string) $payment['plan_slug'] . ')'
            );
            if ($balance === false) {
                if ($ownTransaction) {
                    $pdo->rollBack();
                }
                return ['credited' => false, 'already_paid' => false, 'error' => 'could not grant credits'];
            }
        }

        if ($ownTransaction) {
            $pdo->commit();
        }
        return ['credited' => true, 'already_paid' => false, 'error' => null];
    } catch (Throwable $ex) {
        if ($ownTransaction) {
            try {
                $pdo->rollBack();
            } catch (Throwable) {
            }
        }
        error_log('[payments] mark_payment_paid failed: ' . $ex->getMessage());
        return ['credited' => false, 'already_paid' => false, 'error' => 'could not mark payment paid'];
    }
}

/** Mark pending -> failed (never touches an already-paid payment). */
function mark_payment_failed(int $paymentId): void
{
    if (!payments_ensure_schema()) {
        return;
    }
    db()->prepare(
        "UPDATE payments SET status = 'failed', updated_at = ?
         WHERE id = ? AND status = 'pending'"
    )->execute([now(), $paymentId]);
}

/* ----------------------------------------------------------- order creation */

/**
 * Create a checkout order/session with a gateway.
 *
 * $payment is the pending payments row (its id/reference tie the provider
 * order back to us). When omitted, a throwaway reference is generated —
 * real purchases must always pass the row.
 *
 * @return array{ok:bool,manual:bool,checkout_url:?string,
 *               provider_order_id:?string,checkout:?array,error:?string}
 *         checkout is set for Razorpay (Checkout.js payload, no hosted URL).
 *         manual=true means "fall back to manual payment instructions".
 */
function create_gateway_order(string $gateway, array $user, array $plan, ?array $payment = null): array
{
    $gateway = strtolower(trim($gateway));
    $fail = static fn (string $error, bool $manual = false): array => [
        'ok' => false, 'manual' => $manual, 'checkout_url' => null,
        'provider_order_id' => null, 'checkout' => null, 'error' => $error,
    ];

    if (!in_array($gateway, gateway_names(), true)) {
        return $fail('Unknown payment gateway.', true);
    }
    $config = gateway_config($gateway);
    if (!$config['configured']) {
        return $fail(
            gateway_label($gateway) . ' is not configured (missing '
            . implode(', ', $config['missing']) . '). Please use manual payment.',
            true
        );
    }
    if (!$config['enabled']) {
        return $fail(gateway_label($gateway) . ' is disabled. Please use manual payment.', true);
    }

    $currency = currency_config();
    $amountMinor = $payment !== null
        ? (int) $payment['amount_minor']
        : plan_amount_minor($plan, $currency);
    $currencyCode = $payment !== null ? (string) $payment['currency'] : (string) $currency['code'];
    if ($amountMinor <= 0) {
        return $fail('This plan has no payable amount.', true);
    }

    $paymentId = $payment !== null ? (int) $payment['id'] : 0;
    $reference = $payment !== null && (string) ($payment['provider_order_id'] ?? '') !== ''
        ? (string) $payment['provider_order_id']
        : payment_reference($paymentId);
    $returnUrl = payments_base_url() . '/payments/return?gateway=' . $gateway
        . ($paymentId > 0 ? '&payment_id=' . $paymentId : '');

    return match ($gateway) {
        'razorpay'   => razorpay_create_order($user, $plan, $amountMinor, $currencyCode, $reference, $paymentId),
        'stripe'     => stripe_create_session($user, $plan, $amountMinor, $currencyCode, $reference, $paymentId, $returnUrl),
        'adyen'      => adyen_create_session($user, $plan, $amountMinor, $currencyCode, $reference, $paymentId, $returnUrl),
        'famgateway' => famgateway_create_order($user, $plan, $amountMinor, $currencyCode, $reference, $paymentId, $returnUrl),
    };
}

function razorpay_create_order(array $user, array $plan, int $amountMinor, string $currency, string $reference, int $paymentId): array
{
    $secrets = gateway_secrets('razorpay');
    $response = payments_http(
        'POST',
        'https://api.razorpay.com/v1/orders',
        [
            'Content-Type: application/json',
            'Authorization: Basic ' . base64_encode($secrets['RAZORPAY_KEY_ID'] . ':' . $secrets['RAZORPAY_KEY_SECRET']),
        ],
        (string) json_encode([
            'amount'          => $amountMinor,
            'currency'        => $currency,
            'receipt'         => substr($reference, 0, 40),
            'payment_capture' => 1,
            'notes'           => [
                'payment_id' => (string) $paymentId,
                'user_id'    => (string) ($user['id'] ?? ''),
                'plan_slug'  => (string) ($plan['slug'] ?? ''),
                'reference'  => $reference,
            ],
        ])
    );
    $orderId = (string) ($response['json']['id'] ?? '');
    if ($response['status'] < 200 || $response['status'] >= 300 || $orderId === '') {
        return ['ok' => false, 'manual' => false, 'checkout_url' => null,
                'provider_order_id' => null, 'checkout' => null,
                'error' => payments_provider_error($response, 'razorpay')];
    }
    // Razorpay Orders have no hosted checkout URL; the buy page opens
    // Checkout.js with this payload (key_id is the public key, safe to send).
    return [
        'ok' => true, 'manual' => false, 'checkout_url' => null,
        'provider_order_id' => $orderId,
        'checkout' => [
            'gateway'     => 'razorpay',
            'key'         => $secrets['RAZORPAY_KEY_ID'],
            'order_id'    => $orderId,
            'amount'      => $amountMinor,
            'currency'    => $currency,
            'payment_id'  => $paymentId,
            'name'        => (string) env('APP_NAME', 'Its2Pawan AI Builder'),
            'description' => (string) ($plan['name'] ?? 'Credits') . ' plan',
            'prefill'     => [
                'name'  => (string) ($user['username'] ?? ''),
                'email' => (string) ($user['email'] ?? ''),
            ],
        ],
        'error' => null,
    ];
}

function stripe_create_session(array $user, array $plan, int $amountMinor, string $currency, string $reference, int $paymentId, string $returnUrl): array
{
    $secrets = gateway_secrets('stripe');
    $form = [
        'mode'                 => 'payment',
        'success_url'          => $returnUrl . '&session_id={CHECKOUT_SESSION_ID}',
        'cancel_url'           => payments_base_url() . '/buy-credits?cancelled=1',
        'client_reference_id'  => (string) $paymentId,
        'customer_email'       => (string) ($user['email'] ?? ''),
        'line_items[0][quantity]' => '1',
        'line_items[0][price_data][currency]' => strtolower($currency),
        'line_items[0][price_data][unit_amount]' => (string) $amountMinor,
        'line_items[0][price_data][product_data][name]' =>
            (string) env('APP_NAME', 'Its2Pawan AI Builder') . ' — ' . (string) ($plan['name'] ?? 'Credits') . ' plan',
        'metadata[payment_id]' => (string) $paymentId,
        'metadata[user_id]'    => (string) ($user['id'] ?? ''),
        'metadata[plan_slug]'  => (string) ($plan['slug'] ?? ''),
        'metadata[reference]'  => $reference,
    ];
    $response = payments_http(
        'POST',
        'https://api.stripe.com/v1/checkout/sessions',
        [
            'Content-Type: application/x-www-form-urlencoded',
            'Authorization: Bearer ' . $secrets['STRIPE_SECRET_KEY'],
        ],
        http_build_query($form)
    );
    $url = (string) ($response['json']['url'] ?? '');
    $sessionId = (string) ($response['json']['id'] ?? '');
    if ($response['status'] < 200 || $response['status'] >= 300 || $url === '') {
        return ['ok' => false, 'manual' => false, 'checkout_url' => null,
                'provider_order_id' => null, 'checkout' => null,
                'error' => payments_provider_error($response, 'stripe')];
    }
    return ['ok' => true, 'manual' => false, 'checkout_url' => $url,
            'provider_order_id' => $sessionId !== '' ? $sessionId : null,
            'checkout' => null, 'error' => null];
}

function adyen_checkout_base(): string
{
    $secrets = gateway_secrets('adyen');
    if (strtolower($secrets['ADYEN_ENVIRONMENT']) === 'live') {
        $prefix = trim($secrets['ADYEN_LIVE_URL_PREFIX'], '-');
        return $prefix !== ''
            ? 'https://' . $prefix . '-checkout-live.adyenpayments.com/checkout/v71'
            : 'https://checkout-live.adyen.com/v71';
    }
    return 'https://checkout-test.adyen.com/v71';
}

function adyen_create_session(array $user, array $plan, int $amountMinor, string $currency, string $reference, int $paymentId, string $returnUrl): array
{
    $secrets = gateway_secrets('adyen');
    $response = payments_http(
        'POST',
        adyen_checkout_base() . '/sessions',
        [
            'Content-Type: application/json',
            'X-API-Key: ' . $secrets['ADYEN_API_KEY'],
        ],
        (string) json_encode([
            'merchantAccount' => $secrets['ADYEN_MERCHANT_ACCOUNT'],
            'amount'          => ['currency' => $currency, 'value' => $amountMinor],
            'reference'       => $reference,
            'returnUrl'       => $returnUrl,
            'shopperEmail'    => (string) ($user['email'] ?? ''),
            'shopperReference' => (string) ($user['id'] ?? ''),
            'metadata'        => [
                'payment_id' => (string) $paymentId,
                'plan_slug'  => (string) ($plan['slug'] ?? ''),
            ],
        ])
    );
    $url = (string) ($response['json']['url'] ?? '');
    $sessionId = (string) ($response['json']['id'] ?? '');
    if ($response['status'] < 200 || $response['status'] >= 300 || $url === '') {
        return ['ok' => false, 'manual' => false, 'checkout_url' => null,
                'provider_order_id' => null, 'checkout' => null,
                'error' => payments_provider_error($response, 'adyen')];
    }
    return ['ok' => true, 'manual' => false, 'checkout_url' => $url,
            'provider_order_id' => $sessionId !== '' ? $sessionId : $reference,
            'checkout' => null, 'error' => null];
}

function famgateway_create_order(array $user, array $plan, int $amountMinor, string $currency, string $reference, int $paymentId, string $returnUrl): array
{
    $secrets = gateway_secrets('famgateway');
    $response = payments_http(
        'POST',
        'https://famgateway.in/api/create-order',
        [
            'Content-Type: application/json',
            'X-Api-Key: ' . $secrets['FAMGATEWAY_API_KEY'],
        ],
        (string) json_encode([
            'amount'       => $amountMinor / 100,
            'amount_minor' => $amountMinor,
            'currency'     => $currency,
            'order_id'     => $reference,
            'customer'     => [
                'name'  => (string) ($user['username'] ?? ''),
                'email' => (string) ($user['email'] ?? ''),
            ],
            'description'  => (string) ($plan['name'] ?? 'Credits') . ' plan',
            'return_url'   => $returnUrl,
            'callback_url' => $returnUrl,
            'webhook_url'  => payments_base_url() . '/webhooks/famgateway',
            'metadata'     => [
                'payment_id' => (string) $paymentId,
                'user_id'    => (string) ($user['id'] ?? ''),
                'plan_slug'  => (string) ($plan['slug'] ?? ''),
            ],
        ])
    );
    $json = $response['json'] ?? [];
    // Providers name the hosted-checkout field differently; accept the
    // common spellings, nested under data/ when present. No URL = failure,
    // never an invented success.
    $data = is_array($json['data'] ?? null) ? $json['data'] : $json;
    $url = '';
    foreach (['payment_url', 'checkout_url', 'redirect_url', 'url', 'link'] as $field) {
        if (!empty($data[$field]) && is_string($data[$field])) {
            $url = $data[$field];
            break;
        }
    }
    $providerOrderId = (string) ($data['order_id'] ?? $data['id'] ?? $reference);
    $statusText = strtolower((string) ($json['status'] ?? $data['status'] ?? ''));
    if ($response['status'] < 200 || $response['status'] >= 300 || $url === ''
        || in_array($statusText, ['error', 'failed', 'failure'], true)
        || ($json['success'] ?? null) === false) {
        $error = $url === '' && $response['status'] >= 200 && $response['status'] < 300
            ? 'FamGateway did not return a checkout URL.'
            : payments_provider_error($response, 'famgateway');
        return ['ok' => false, 'manual' => false, 'checkout_url' => null,
                'provider_order_id' => null, 'checkout' => null, 'error' => $error];
    }
    return ['ok' => true, 'manual' => false, 'checkout_url' => $url,
            'provider_order_id' => $providerOrderId,
            'checkout' => null, 'error' => null];
}

/* ------------------------------------------------------- payment verification */

/**
 * Ask the provider whether this payment actually succeeded. Used by the
 * return page; webhooks use the signature helpers below. Amount and
 * currency are cross-checked against our row whenever the provider
 * reports them — a mismatch is never credited.
 *
 * @param array $params return-URL query params (gateway specific)
 * @return array{status:string,error:?string} status: paid|failed|pending
 */
function verify_gateway_payment(array $payment, array $params): array
{
    $gateway = strtolower((string) ($payment['gateway'] ?? ''));
    return match ($gateway) {
        'razorpay'   => razorpay_verify_payment($payment, $params),
        'stripe'     => stripe_verify_payment($payment, $params),
        'adyen'      => adyen_verify_payment($payment, $params),
        'famgateway' => famgateway_verify_payment($payment),
        default      => ['status' => 'pending', 'error' => 'Manual payment — an admin confirms it.'],
    };
}

/** True when provider amount/currency match our row (when reported). */
function payments_amount_matches(array $payment, mixed $amountMinor, mixed $currency): bool
{
    if ($amountMinor !== null && $amountMinor !== '' && (int) $amountMinor !== (int) $payment['amount_minor']) {
        return false;
    }
    if ($currency !== null && $currency !== ''
        && strtoupper((string) $currency) !== strtoupper((string) $payment['currency'])) {
        return false;
    }
    return true;
}

function razorpay_verify_payment(array $payment, array $params): array
{
    $secrets = gateway_secrets('razorpay');
    $razorpayPaymentId = trim((string) ($params['razorpay_payment_id'] ?? ''));
    $razorpayOrderId = trim((string) ($params['razorpay_order_id'] ?? ''));
    $signature = trim((string) ($params['razorpay_signature'] ?? ''));

    if ($razorpayPaymentId === '') {
        return ['status' => 'pending', 'error' => null];
    }
    // Checkout.js signature: HMAC_SHA256(order_id|payment_id, key_secret).
    if ($signature !== '' && $razorpayOrderId !== '') {
        $expected = hash_hmac('sha256', $razorpayOrderId . '|' . $razorpayPaymentId, $secrets['RAZORPAY_KEY_SECRET']);
        if (!hash_equals($expected, $signature)) {
            return ['status' => 'failed', 'error' => 'Razorpay signature mismatch.'];
        }
    }
    $response = payments_http(
        'GET',
        'https://api.razorpay.com/v1/payments/' . rawurlencode($razorpayPaymentId),
        ['Authorization: Basic ' . base64_encode($secrets['RAZORPAY_KEY_ID'] . ':' . $secrets['RAZORPAY_KEY_SECRET'])]
    );
    $entity = $response['json'] ?? null;
    if (!is_array($entity) || $response['status'] !== 200) {
        return ['status' => 'pending', 'error' => payments_provider_error($response, 'razorpay')];
    }
    if ((string) ($entity['order_id'] ?? '') !== (string) $payment['provider_order_id']) {
        return ['status' => 'failed', 'error' => 'Razorpay order does not match this payment.'];
    }
    if (!payments_amount_matches($payment, $entity['amount'] ?? null, $entity['currency'] ?? null)) {
        return ['status' => 'failed', 'error' => 'Paid amount does not match the plan price.'];
    }
    $status = strtolower((string) ($entity['status'] ?? ''));
    if (in_array($status, ['captured', 'authorized'], true)) {
        return ['status' => 'paid', 'error' => null];
    }
    if ($status === 'failed') {
        return ['status' => 'failed', 'error' => 'Razorpay reported the payment as failed.'];
    }
    return ['status' => 'pending', 'error' => null];
}

function stripe_verify_payment(array $payment, array $params): array
{
    $secrets = gateway_secrets('stripe');
    $sessionId = trim((string) ($params['session_id'] ?? $payment['provider_order_id'] ?? ''));
    if ($sessionId === '') {
        return ['status' => 'pending', 'error' => null];
    }
    $response = payments_http(
        'GET',
        'https://api.stripe.com/v1/checkout/sessions/' . rawurlencode($sessionId),
        ['Authorization: Bearer ' . $secrets['STRIPE_SECRET_KEY']]
    );
    $session = $response['json'] ?? null;
    if (!is_array($session) || $response['status'] !== 200) {
        return ['status' => 'pending', 'error' => payments_provider_error($response, 'stripe')];
    }
    $metaPaymentId = (string) ($session['metadata']['payment_id'] ?? $session['client_reference_id'] ?? '');
    if ($metaPaymentId !== '' && (int) $metaPaymentId !== (int) $payment['id']) {
        return ['status' => 'failed', 'error' => 'Stripe session does not match this payment.'];
    }
    if (($session['payment_status'] ?? '') === 'paid') {
        if (!payments_amount_matches($payment, $session['amount_total'] ?? null, $session['currency'] ?? null)) {
            return ['status' => 'failed', 'error' => 'Paid amount does not match the plan price.'];
        }
        return ['status' => 'paid', 'error' => null];
    }
    if (($session['status'] ?? '') === 'expired') {
        return ['status' => 'failed', 'error' => 'Stripe checkout session expired.'];
    }
    return ['status' => 'pending', 'error' => null];
}

function adyen_verify_payment(array $payment, array $params): array
{
    $secrets = gateway_secrets('adyen');
    $sessionId = trim((string) ($params['sessionId'] ?? $payment['provider_order_id'] ?? ''));
    $redirectResult = trim((string) ($params['redirectResult'] ?? ''));
    if ($sessionId === '' || $redirectResult === '') {
        // No redirect result to check; the AUTHORISATION webhook decides.
        return ['status' => 'pending', 'error' => null];
    }
    $response = payments_http(
        'POST',
        adyen_checkout_base() . '/sessions/' . rawurlencode($sessionId) . '/payments/details',
        [
            'Content-Type: application/json',
            'X-API-Key: ' . $secrets['ADYEN_API_KEY'],
        ],
        (string) json_encode(['details' => ['redirectResult' => $redirectResult]])
    );
    $result = $response['json'] ?? null;
    if (!is_array($result) || $response['status'] < 200 || $response['status'] >= 300) {
        return ['status' => 'pending', 'error' => payments_provider_error($response, 'adyen')];
    }
    $amount = is_array($result['amount'] ?? null) ? $result['amount'] : [];
    if (!payments_amount_matches($payment, $amount['value'] ?? null, $amount['currency'] ?? null)) {
        return ['status' => 'failed', 'error' => 'Paid amount does not match the plan price.'];
    }
    $resultCode = (string) ($result['resultCode'] ?? '');
    if (in_array($resultCode, ['Authorised', 'Received', 'Pending'], true)) {
        // Received/Pending still need the webhook for final settlement,
        // but Authorised is final enough to credit.
        return ['status' => $resultCode === 'Authorised' ? 'paid' : 'pending', 'error' => null];
    }
    if (in_array($resultCode, ['Refused', 'Cancelled', 'Error'], true)) {
        return ['status' => 'failed', 'error' => 'Adyen result: ' . $resultCode . '.'];
    }
    return ['status' => 'pending', 'error' => null];
}

/**
 * Re-verify a FamGateway order server-to-server. Tries POST JSON first,
 * then GET with order_id, per the verify-order.php endpoint shape.
 */
function famgateway_verify_payment(array $payment): array
{
    $secrets = gateway_secrets('famgateway');
    $orderId = (string) ($payment['provider_order_id'] ?? '');
    if ($orderId === '' || $secrets['FAMGATEWAY_API_KEY'] === '') {
        return ['status' => 'pending', 'error' => 'FamGateway is not configured.'];
    }
    $headers = [
        'Content-Type: application/json',
        'X-Api-Key: ' . $secrets['FAMGATEWAY_API_KEY'],
    ];
    $response = payments_http(
        'POST',
        'https://famgateway.in/api/verify-order.php',
        $headers,
        (string) json_encode(['order_id' => $orderId])
    );
    if ($response['status'] === 0 || $response['status'] === 404 || $response['status'] === 405) {
        $response = payments_http(
            'GET',
            'https://famgateway.in/api/verify-order.php?order_id=' . rawurlencode($orderId),
            $headers
        );
    }
    $json = $response['json'] ?? null;
    if (!is_array($json) || $response['status'] < 200 || $response['status'] >= 300) {
        return ['status' => 'pending', 'error' => payments_provider_error($response, 'famgateway')];
    }
    $data = is_array($json['data'] ?? null) ? $json['data'] : $json;
    $statusText = strtolower(trim((string) (
        $data['payment_status'] ?? $data['status'] ?? $json['status'] ?? ''
    )));
    if (in_array($statusText, ['paid', 'success', 'successful', 'completed', 'captured'], true)
        || ($json['success'] ?? null) === true && $statusText === '') {
        $amount = $data['amount_minor'] ?? null;
        if ($amount === null && isset($data['amount']) && is_numeric($data['amount'])) {
            $amount = (int) round(((float) $data['amount']) * 100);
        }
        if (!payments_amount_matches($payment, $amount, $data['currency'] ?? null)) {
            return ['status' => 'failed', 'error' => 'Paid amount does not match the plan price.'];
        }
        return ['status' => 'paid', 'error' => null];
    }
    if (in_array($statusText, ['failed', 'failure', 'cancelled', 'canceled', 'expired'], true)) {
        return ['status' => 'failed', 'error' => 'FamGateway reported the payment as ' . $statusText . '.'];
    }
    return ['status' => 'pending', 'error' => null];
}

/* --------------------------------------------------------- webhook signatures */

/** Razorpay webhook: HMAC_SHA256(raw body, webhook secret), hex. */
function verify_razorpay_webhook(string $rawBody, string $signature): bool
{
    $secret = gateway_secrets('razorpay')['RAZORPAY_WEBHOOK_SECRET'];
    if ($secret === '' || $signature === '') {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $rawBody, $secret), trim($signature));
}

/** Stripe webhook: "t=...,v1=..." header, HMAC_SHA256("t.body", secret). */
function verify_stripe_webhook(string $rawBody, string $signatureHeader, int $toleranceSec = 300): bool
{
    $secret = gateway_secrets('stripe')['STRIPE_WEBHOOK_SECRET'];
    if ($secret === '' || $signatureHeader === '') {
        return false;
    }
    $timestamp = null;
    $signatures = [];
    foreach (explode(',', $signatureHeader) as $part) {
        $kv = explode('=', trim($part), 2);
        if (count($kv) !== 2) {
            continue;
        }
        if ($kv[0] === 't') {
            $timestamp = (int) $kv[1];
        } elseif ($kv[0] === 'v1') {
            $signatures[] = $kv[1];
        }
    }
    if ($timestamp === null || $signatures === []) {
        return false;
    }
    if ($toleranceSec > 0 && abs(time() - $timestamp) > $toleranceSec) {
        return false;
    }
    $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    foreach ($signatures as $signature) {
        if (hash_equals($expected, $signature)) {
            return true;
        }
    }
    return false;
}

/**
 * Adyen notification HMAC. Returns null when no ADYEN_HMAC_KEY is set
 * (caller must then reject — unverifiable webhooks never credit).
 * $item is one NotificationRequestItem array.
 */
function verify_adyen_webhook(array $item): ?bool
{
    $hmacKey = gateway_secrets('adyen')['ADYEN_HMAC_KEY'];
    if ($hmacKey === '') {
        return null;
    }
    $signature = (string) ($item['additionalData']['hmacSignature'] ?? '');
    if ($signature === '') {
        return false;
    }
    $amount = is_array($item['amount'] ?? null) ? $item['amount'] : [];
    $signed = implode(':', [
        (string) ($item['pspReference'] ?? ''),
        (string) ($item['originalReference'] ?? ''),
        (string) ($item['merchantAccountCode'] ?? ''),
        (string) ($item['merchantReference'] ?? ''),
        (string) ($amount['value'] ?? ''),
        (string) ($amount['currency'] ?? ''),
        (string) ($item['eventCode'] ?? ''),
        isset($item['success']) ? ((string) $item['success'] === 'true' || $item['success'] === true ? 'true' : 'false') : '',
    ]);
    $key = hex2bin($hmacKey);
    if ($key === false) {
        return false;
    }
    $expected = base64_encode(hash_hmac('sha256', $signed, $key, true));
    return hash_equals($expected, $signature);
}

/**
 * FamGateway webhook trust model: never trust the payload status alone —
 * re-verify the order with the API key. Returns the verify result array
 * (status paid|failed|pending) for the payment the payload refers to,
 * or null when the payload names no known payment.
 */
function verify_famgateway_webhook(array $payload): ?array
{
    $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
    $orderId = (string) ($data['order_id'] ?? $data['id'] ?? '');
    $payment = $orderId !== '' ? payment_by_provider_order($orderId) : null;
    if ($payment === null) {
        $paymentId = (int) ($data['metadata']['payment_id'] ?? $payload['metadata']['payment_id'] ?? 0);
        $payment = $paymentId > 0 ? payment_by_id($paymentId) : null;
    }
    if ($payment === null) {
        return null;
    }
    $result = famgateway_verify_payment($payment);
    $result['payment'] = $payment;
    return $result;
}

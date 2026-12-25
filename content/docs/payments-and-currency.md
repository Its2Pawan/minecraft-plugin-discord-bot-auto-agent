# Payments and Currency

How credit packs are paid for on Its2Pawan AI Builder, how the display
currency works, and how an admin enables a real payment gateway.

## The short version

- Plan prices are stored in **INR rupees** (`plans.price`, for example `499`).
- The site charges in one **active currency**: INR, USD, EUR or GBP.
  Non-INR amounts are converted with an admin-set rate.
- Supported gateways: **Razorpay, Stripe, Adyen and FamGateway**.
- If no gateway is enabled, checkout falls back to **manual payment**:
  the buyer submits a request, pays via support, and an admin adds the
  credits. Nothing is ever charged automatically and there is no
  subscription or auto-renewal.
- Credits are added **exactly once** per payment, whether the buyer's
  return page or the gateway webhook confirms first.

## Buying credits

1. Log in and open **Buy credits** (`/buy-credits`).
2. Pick a pack and a payment method, then submit.
3. You are sent to the gateway's hosted checkout (Razorpay opens its
   secure Checkout window on the page instead).
4. After payment you return to the site, the payment is verified with
   the gateway server-side, and the credits land on your balance.
   The gateway webhook is a second, independent confirmation path, so
   credits still arrive if you close the tab mid-redirect.
5. Your payments and their status are listed on the Buy credits page.

If payment fails or you cancel, no credits are added and you can retry
or choose manual payment instead.

## Currency and conversion

The active currency and rates are set by an admin at
**Admin → Payments** (`/admin/payments`).

- **Rate** means *units of that currency per 1 INR*. INR is the base
  currency and its rate is always `1`.
- Example: USD rate `0.012` turns a ₹499 pack into `$5.99`
  (`499 × 0.012 = 5.988`, rounded to cents).
- Defaults before an admin changes anything: INR `₹` rate `1`,
  USD `$` rate `0.012`, EUR `€` rate `0.011`, GBP `£` rate `0.0095`.
  Rates are indicative — set them to match what your gateway actually
  settles, and review them when exchange rates move.
- Amounts are stored in minor units (paise/cents) on each payment row,
  so historical payments always show the currency and amount actually
  charged, even after the active currency changes.

Environment fallbacks (the admin page settings win over these):

```dotenv
APP_CURRENCY=INR
CURRENCY_RATE_USD=0.012
CURRENCY_SYMBOL_USD=$
CURRENCY_RATE_EUR=0.011
CURRENCY_SYMBOL_EUR=€
CURRENCY_RATE_GBP=0.0095
CURRENCY_SYMBOL_GBP=£
```

## Enabling a gateway (admin)

API keys live **only** in the server `.env` file. They are never stored
in the database and cannot be viewed or edited from the admin page —
the admin page shows them masked (for example `rzp_••••a1b2`) and only
controls the on/off toggles, currency, symbols and rates.

Set `APP_URL` to the public site URL first, so return and webhook URLs
are correct:

```dotenv
APP_URL=https://your-domain.example
```

### Razorpay

```dotenv
RAZORPAY_KEY_ID=rzp_live_xxxxxxxxxxxxxx
RAZORPAY_KEY_SECRET=xxxxxxxxxxxxxxxxxxxxxxxx
RAZORPAY_WEBHOOK_SECRET=xxxxxxxxxxxxxxxx
```

- Orders are created with the Razorpay Orders API and paid through
  Razorpay Checkout on the buy page.
- In the Razorpay dashboard, add a webhook pointing to
  `https://your-domain.example/webhooks/razorpay`, enable the
  `payment.captured`, `order.paid` and `payment.failed` events, and put
  the webhook secret in `RAZORPAY_WEBHOOK_SECRET`.

### Stripe

```dotenv
STRIPE_SECRET_KEY=your_stripe_secret_key_here
STRIPE_PUBLISHABLE_KEY=pk_live_xxxxxxxxxxxxxxxxxxxxxxxx
STRIPE_WEBHOOK_SECRET=whsec_xxxxxxxxxxxxxxxxxxxxxxxx
```

- Checkout uses Stripe Checkout Sessions (hosted page).
- In the Stripe dashboard, add a webhook endpoint
  `https://your-domain.example/webhooks/stripe` with the
  `checkout.session.completed`, `checkout.session.expired` and
  `payment_intent.succeeded` events, and put its signing secret in
  `STRIPE_WEBHOOK_SECRET`.

### Adyen

```dotenv
ADYEN_API_KEY=xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
ADYEN_MERCHANT_ACCOUNT=YourMerchantAccount
ADYEN_CLIENT_KEY=live_xxxxxxxxxxxxxxxxxxxxxxxx
ADYEN_HMAC_KEY=xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
ADYEN_ENVIRONMENT=test
# Live only, if Adyen gave you a URL prefix:
# ADYEN_ENVIRONMENT=live
# ADYEN_LIVE_URL_PREFIX=yourprefix
```

- Checkout uses Adyen Checkout Sessions (hosted page).
  `ADYEN_MERCHANT` is accepted as an alias for
  `ADYEN_MERCHANT_ACCOUNT`.
- In the Adyen Customer Area, add a standard notification webhook
  pointing to `https://your-domain.example/webhooks/adyen`, generate
  an HMAC key for it and put that key in `ADYEN_HMAC_KEY`. Notifications
  without a valid HMAC signature are rejected, so this key is required
  for webhooks to credit anyone.

### FamGateway

```dotenv
FAMGATEWAY_API_KEY=xxxxxxxxxxxxxxxxxxxxxxxx
```

- Orders are created with `POST https://famgateway.in/api/create-order`
  (header `X-Api-Key`, JSON body with `amount`, `currency`, `order_id`
  and `customer`), and the buyer is redirected to the checkout URL the
  API returns.
- Payment status is always re-verified server-side through
  `https://famgateway.in/api/verify-order.php` — both on the return
  page and when a webhook arrives at
  `https://your-domain.example/webhooks/famgateway`. The webhook
  payload alone is never trusted.
- Field names can differ between FamGateway accounts/plans; if orders
  fail, check the exact request/response fields in your FamGateway
  dashboard against `src/payments.php` (`famgateway_create_order()` and
  `famgateway_verify_payment()`).

### Turning a gateway on or off

A gateway appears at checkout only when **both** are true:

1. Its required keys are present in `.env`, and
2. It is enabled — the toggle at Admin → Payments, or
   `RAZORPAY_ENABLED=true` / `STRIPE_ENABLED=true` /
   `ADYEN_ENABLED=true` / `FAMGATEWAY_ENABLED=true` in `.env`.
   With no toggle set anywhere, a gateway with keys is enabled.

Disabling a gateway hides it at checkout immediately; payments already
in flight still settle through their webhook/return verification.

## Webhook URLs

| Gateway    | Webhook URL                              |
|------------|------------------------------------------|
| Razorpay   | `https://your-domain.example/webhooks/razorpay`   |
| Stripe     | `https://your-domain.example/webhooks/stripe`     |
| Adyen      | `https://your-domain.example/webhooks/adyen`      |
| FamGateway | `https://your-domain.example/webhooks/famgateway` |

Buyers return to `https://your-domain.example/payments/return` after
checkout. Webhooks must be reachable over HTTPS from the internet —
they will not fire against `localhost`; use the gateway's test mode
plus a tunnel, or rely on return-page verification while developing.

Every webhook is authenticated before it can credit anyone: Razorpay
and Stripe by HMAC signature, Adyen by notification HMAC, FamGateway by
re-verifying the order with the API key. The paid amount and currency
are also checked against the order, and duplicate webhooks are safe —
credits are granted once.

## Manual payment fallback

Manual payment is always available, even with gateways live:

1. The buyer picks **Manual payment** (or no gateway is enabled) and
   submits. A `pending` payment request is recorded.
2. The buyer emails support (or uses the contact form) with the pack
   name and account email, and receives payment details by reply.
3. Once the money is confirmed, an admin grants the credits from
   **Admin → Users**. The request stays visible under
   **Admin → Payments**.

No card details are ever collected or stored by this site.

## Troubleshooting

- **Gateway missing at checkout:** check Admin → Payments — it shows
  which `.env` keys are missing and whether the toggle is on.
- **Paid but no credits:** check the payment status at
  Admin → Payments. `pending` usually means the webhook has not arrived
  or its secret is wrong; the buyer's return page also verifies, so ask
  them to revisit Buy credits. Grant credits manually from
  Admin → Users if the gateway dashboard shows the money captured.
- **Wrong converted price:** update the rate at Admin → Payments; only
  new payments use the new rate.
- **Adyen webhook rejected:** `ADYEN_HMAC_KEY` must match the HMAC key
  generated for that exact webhook in the Customer Area.

## Refunds

Refund requests are reviewed manually under the Refund Policy. Email
support with your account email and the payment number from the
Buy credits page.

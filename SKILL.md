---
name: nylonpay-php
description: Use when integrating Nylon Pay into a server-side PHP app, collecting payments, sending payouts, checking transaction status, verifying phone numbers, creating hosted invoices, reading balances and totals, or verifying webhook signatures via the nile-squad/nylonpay-php SDK.
---

# Nylon Pay PHP SDK

Server-side SDK for Nylon Pay. PHP 8.3.36+, 8.4.27+ or 8.5.12+ (the releases
that fix the two critical October 2026 PHP flaws) with `ext-curl`, `ext-json`,
`ext-openssl`, `ext-mbstring`. Published as `nile-squad/nylonpay-php`.

Integration flows (language-agnostic):
[Nylon Pay integration skill](https://docs.nylonpay.com/docs/skills).
This file covers PHP setup and syntax. Method names and array keys match TypeScript
camelCase. Hub: [nylonpay-overview](https://github.com/nile-squad/nylonpay-overview).

## Setup

```bash
composer require nile-squad/nylonpay-php
```

```php
<?php

require 'vendor/autoload.php';

use function NileSquad\NylonPay\createNylonPay;
use function NileSquad\NylonPay\parseError;
use NileSquad\NylonPay\SdkError;

$nylon = createNylonPay([
    'apiKey' => getenv('NYLONPAY_API_KEY'), // must start with "npk_"
    'apiSecret' => getenv('NYLONPAY_API_SECRET'), // must start with "nps_"
    'onError' => function (SdkError $error): void {
        if ($error->reason === 'SERVICES_DOWN') {
            pausePaymentAttempts($error->message);
        }
    },
]);
```

- Server-side only. Never ship `apiSecret` to a browser or mobile client.
- Test vs live mode comes from the **key**. Use your sandbox key for test
  transactions and your live key for real money.
- With a sandbox key, pass `'testOutcome' => 'success'` or
  `'testOutcome' => 'fail'` on `collectPayment`, `collectPaymentAndResolve`,
  `makePayout` or `makePayoutAndResolve` to force the result. Omit it and the
  sandbox decides at random, so a test expecting one outcome becomes flaky.
  Any other value throws a `validation` error, and so does using it with a live
  key.
- With a sandbox key, pass `'prompt' => 'pin'` to hold a test payment until the
  merchant types the customer's 5-digit PIN, shown on the dashboard phone
  simulator. The PIN is one per merchant and works with every sandbox key of that
  merchant. The wait is up to about 2 minutes with 3 tries. `testOutcome` wins if
  both are set. The `AndResolve` variants can wait about 2 minutes with `prompt`, so
  raise `maxPollDurationMs` above that if you cap polling.
- Amounts are integers in the currency's smallest tracked unit (for example `10000`).
- Supported currencies: `USD`, `EUR`, `GBP`, `KES`, `UGX`, `TZS`, `RWF`, `CDF`, `XAF`.
- Operations take one associative array.

## Result type, read before writing any call

Sync operations return `Result`. **Always branch on `isOk()` before `value()`.**

```php
$result = $nylon->getStatus([
    'reference' => '550e8400-e29b-41d4-a716-446655440000',
]);

if (!$result->isOk()) {
    $error = parseError($result->error()); // reason, message, retryable
    if ($error->retryable) {
        // safe to retry
    }
    return;
}

$status = $result->value();
```

Misconfiguration and client validation throw `SdkException`. Sync API failures
return `Result` errors as strings, use `parseError()`.

## Choosing an operation

| Goal | Use | Shape |
|---|---|---|
| Take money, react to live updates | `collectPayment` | `PaymentInstance` (events) |
| Take money, await final state | `collectPaymentAndResolve` | `Result` |
| Send money, react to live updates | `makePayout` | `PaymentInstance` (`destination.phone` required) |
| Send money, await final state | `makePayoutAndResolve` | `Result` (`destination.phone` required) |
| One-shot status | `getStatus` | `Result` |
| Full transaction record | `getTransaction` | `Result` |
| Pre-validate phone / get name | `verifyPhone` | `Result` |
| Hosted payment link (cards, Level 2 KYC) | `createInvoice` | `Result` with `paymentLink` |
| Authenticate webhook | `verifyWebhookSignature` | `bool` |
| Read balances and totals | `getMetrics` on the metrics client | `Result` with `wallets` |

Prefer `*AndResolve` for simple request/response flows.

## Event-driven flow

```php
$payment = $nylon->collectPayment([
    'amount' => 10000,
    'currency' => 'UGX',
    'customer' => [
        'name' => 'Jane',
        'phoneNumber' => '+256700000000',
    ],
    'description' => 'Order #1234',
    'method' => 'mobileMoney',
]);

$payment->on('success', function (array $data): void {
    // $data['transaction']
});

$payment->on('failed', function (array $data): void {
    // $data['error']
});

$tx = $payment->wait(); // transaction or null, does not throw on failure
```

Events: `processing`, `success`, `failed`, `cancelled`, `error`.
Also: `once`, `off`, `wait`.

Use `onError` in `createNylonPay` for one handler across all operations. A
`NETWORK` error means this machine is offline. `SERVICES_DOWN` means Nylon Pay did
not complete the request. `TIMEOUT` means the answer took longer than `timeoutMs`.

## Webhooks

Verify on the **raw request body**:

```php
use function NileSquad\NylonPay\verifyWebhookSignature;

$rawBody = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_NYLON_SIGNATURE_V2'] ?? '';

$valid = verifyWebhookSignature([
    'payload' => $rawBody,
    'signature' => $signature,
    'secret' => getenv('NYLONPAY_WEBHOOK_SECRET'),
]);

if (!$valid) {
    http_response_code(401);
    exit;
}
```

The signature is the value of the `x-nylon-signature-v2` header, or of
`x-nylon-signature`. Verification never throws, it returns `false` on any failure.

## Metrics

Balances and totals come from a separate client with its own kind of key, type
**Metrics (read only)** under API Settings on the dashboard:

```php
use function NileSquad\NylonPay\createNylonMetrics;

$metrics = createNylonMetrics([
    'apiKey' => getenv('NYLONPAY_METRICS_KEY'),
    'apiSecret' => getenv('NYLONPAY_METRICS_SECRET'),
]);
$result = $metrics->getMetrics();
if ($result->isOk()) {
    ['wallets' => $wallets, 'readAt' => $readAt] = $result->value();
}
```

- Live only. A payment key or a sandbox key on this client returns `AUTH`, and so
  does a metrics key on `createNylonPay`.
- One read every 5 minutes for each business. Sooner returns `RATE_LIMIT`. Read on
  a schedule, save the answer, and show the saved copy.
- Amounts are decimal strings such as `"18.75"`. Keep them as strings or use
  `bcmath`; a `(float)` cast can lose cents.
- An account `status` is `"active"` or `"suspended"` today. Treat any other value
  as not active.

## Gotchas

- Use the raw, unparsed body for `verifyWebhookSignature`.
- Card payments only via hosted `createInvoice` (read `paymentLink`).
- `'sms' => ['message' => ...]` on `collectPayment` or `collectPaymentAndResolve`
  sends your own text to the payer when the payment succeeds. The text is 1 to 160
  characters after trimming, else a validation error. Each SMS costs 50 UGX from
  the main UGX wallet; with a short wallet the SMS is skipped and nothing is
  charged. Sandbox payments never send.
- Idempotency: pass a stable UUID `reference` you own, or omit it for an
  auto-generated UUID v4. Non-UUID values throw a validation error.
- Array keys use camelCase (`phoneNumber`, `apiKey`, `paymentLink`), same as
  TypeScript, not Python snake_case.
- Spec: [Nylon Pay SDK Spec](https://github.com/nile-squad/specs/blob/main/nylonpay-sdk-spec/spec.md).

## Other language SDKs

| Language | Package | SDK skill |
|---|---|---|
| TypeScript | [`@nile-squad/nylonpay-ts`](https://github.com/nile-squad/nylonpay-ts) | [SKILL.md](https://github.com/nile-squad/nylonpay-ts/blob/main/SKILL.md) |
| Python | [`nylonpay-py`](https://github.com/nile-squad/nylonpay-py) | [SKILL.md](https://github.com/nile-squad/nylonpay-py/blob/main/SKILL.md) |

Integration skill: [docs](https://docs.nylonpay.com/docs/skills).
Example prompts: [docs](https://docs.nylonpay.com/docs/skills/example-prompts).
Hub: [nylonpay-overview](https://github.com/nile-squad/nylonpay-overview).

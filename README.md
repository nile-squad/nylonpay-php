# nylonpay-php

Server-side PHP SDK for integrating Nylon Pay payment operations into your application.

[Full documentation](https://docs.nylonpay.com/docs)

## Install

```bash
composer require nile-squad/nylonpay-php
```

Requires PHP 8.3.36+, 8.4.27+ or 8.5.12+ with `ext-curl`, `ext-json`, `ext-openssl`, and `ext-mbstring`.

## Quick Start

```php
<?php

require 'vendor/autoload.php';

use NileSquad\NylonPay\SdkError;
use function NileSquad\NylonPay\createNylonPay;

$nylon = createNylonPay([
    'apiKey' => 'npk_...',
    'apiSecret' => 'nps_...',
    'onError' => function (SdkError $error): void {
        if ($error->reason === 'SERVICES_DOWN') {
            error_log('Pause payment attempts: ' . $error->message);
        }
    },
]);

$payment = $nylon->collectPayment([
    'amount' => 10000,
    'currency' => 'UGX',
    'customer' => [
        'name' => 'Jane',
        'phoneNumber' => '+256700000000',
    ],
    'description' => 'Order #1234',
]);

$payment->on('success', function (array $data): void {
    echo 'Paid: ' . ($data['transaction']['reference'] ?? '') . PHP_EOL;
});

$payment->on('failed', function (array $data): void {
    echo 'Failed: ' . ($data['error'] ?? '') . PHP_EOL;
});

$tx = $payment->wait();
```

## Configuration

| Field | Required | Default | Description |
|---|---|---|---|
| `apiKey` | Yes | | Must start with `npk_` |
| `apiSecret` | Yes | | Must start with `nps_` |
| `baseUrl` | No | `https://api.nylonpay.com/api/services` | Override endpoint. `Config::LEGACY_BASE_URL` is the original address, still served |
| `timeoutMs` | No | `90000` | Request timeout in milliseconds |
| `maxRetries` | No | `3` | Retry count for failed requests |
| `maxPollIntervalMs` | No | `2000` | Interval between status checks |
| `maxPollDurationMs` | No | *(none)* | Optional cap on total wait time |
| `maxPollAttempts` | No | *(none)* | Optional cap on status checks |
| `onDelayed` | No | `"wait"` | `"return"` or `"wait"` when delayed |
| `force` | No | `false` | Bypass instance cache |
| `hooks` | No | `null` | Lifecycle hooks |
| `httpClient` | No | `null` | Injectable HTTP client for tests |
| `onError` | No | `null` | Global handler for structured operation errors on this SDK instance |

The factory caches instances by `apiKey + baseUrl + sha256(apiSecret)`. Rotating the secret yields a fresh instance.

## Operations

All operations take a single associative array. Method names match the cross-language SDK spec.

- `collectPayment`: returns `PaymentInstance`
- `collectPaymentAndResolve`: blocks until terminal, returns `Result`
- `makePayout`: returns `PaymentInstance` (`destination` requires `accountHolderName`, `accountNumber`, and `phone`)
- `makePayoutAndResolve`: blocks until terminal, returns `Result` (`destination` requires `phone`)
- `getStatus`: one-shot status check
- `getTransaction`: full transaction lookup
- `listTransactions`: paginated list with optional filters
- `getTransactionsByTag`: shorthand tag filter
- `verifyPhone`: pre-validate a phone number. International numbers keep their
  calling code (`+254…` stays Kenya). A local `0…` number is treated as Uganda.
- `createInvoice`: hosted invoice link (requires an approved Level 2 account)
- `verifyWebhookSignature`: verify an incoming webhook before you trust it

### Sync result example

```php
use function NileSquad\NylonPay\parseError;

$result = $nylon->getStatus(['reference' => $payment->reference]);

if ($result->isOk()) {
    $status = $result->value();
} else {
    $error = parseError($result->error());
    // $error->reason, $error->message, $error->retryable
}
```

### Send your own text to the payer

Add `sms` to `collectPayment` or `collectPaymentAndResolve` to send the payer your own SMS when the payment succeeds.

```php
$payment = $nylon->collectPayment([
    'amount' => 10000,
    'currency' => 'UGX',
    'customer' => ['name' => 'Jane', 'phoneNumber' => '+256700000000'],
    'description' => 'Loan repayment',
    'sms' => ['message' => 'Thanks. Your loan balance is UGX 40,000.'],
]);
```

- `sms['message']` is 1 to 160 characters after trimming, so it fits one SMS. An empty or longer text throws `SdkException` with category `validation` before anything is sent.
- The SMS goes out when the payment succeeds. A failed payment sends nothing.
- Each SMS costs 50 UGX, taken from your main UGX wallet before it is sent. If the wallet is short, or SMS is unavailable for your account, the SMS is skipped and nothing is charged. The payment is never affected.
- With **SMS Notifications** on, your text replaces the standard success SMS, so the payer gets one SMS per payment.
- Sandbox payments never send or charge an SMS.

### Sandbox options

With a sandbox key, `collectPayment`, `collectPaymentAndResolve`, `makePayout` and `makePayoutAndResolve` accept two test-only options:

- `'testOutcome' => 'success'` or `'fail'` (or a failure code) forces the result.
- `'prompt' => 'pin'` holds the payment until the merchant types the customer's 5-digit PIN, shown on the dashboard phone simulator. The wait is up to about 2 minutes with 3 tries. The PIN is one per merchant and works with every sandbox key of that merchant.

If both are set, `testOutcome` wins. With neither, the sandbox decides on its own. A live key rejects both. The `AndResolve` variants can wait about 2 minutes with `prompt`, so raise `maxPollDurationMs` above that if you cap polling.

## Metrics

Read your balances and totals from your own system: the same figures as the
balance card on your dashboard. Metrics have their own client and their own kind
of key. Create the key under **API Settings** on your dashboard, with the type
**Metrics (read only)**. Owners and admins can create one, and it is a live key.

```php
use function NileSquad\NylonPay\createNylonMetrics;

$metrics = createNylonMetrics([
    'apiKey' => getenv('NYLONPAY_METRICS_KEY'),
    'apiSecret' => getenv('NYLONPAY_METRICS_SECRET'),
]);

$result = $metrics->getMetrics();

if ($result->isOk()) {
    foreach ($result->value()['wallets'] as $wallet) {
        echo $wallet['currency'], ' ', $wallet['balance'], PHP_EOL;
    }
}
```

**Read once every 5 minutes.** The limit is shared by every metrics key of your
business. A request inside that time fails with the reason `RATE_LIMIT`, and the
message says how long to wait. Save the answer and show it from your own system
in between.

Each wallet carries:

| Field | Description |
|---|---|
| `country`, `currency` | Which wallet this is |
| `balance` | The balance your dashboard shows for the wallet |
| `netCollected` | What came in, less the fees you paid on it |
| `netPaidOut` | What went out in payouts, with their fees |
| `netWithdrawn` | What you withdrew, with its fees |
| `feesPaid` | Every Nylon Pay fee on the wallet |
| `averageProcessingTimeMs` | `all`, `successful` and `failed`, in milliseconds. `null` while no payment has finished that way |
| `monthlyLimit` | `limit`, `used`, `reached` and `resetsAt`. `null` on a wallet with no monthly limit |
| `accounts` | The accounts under the wallet: `id`, `name`, `status`, `currency`, `balance` |

Amounts are decimal text in the wallet's own currency, for example `"1250000"` or
`"18.75"`; use `bcadd()` and its siblings to add them up. The totals cover the
life of the wallet. `readAt` on the answer is when the figures were read.

`createNylonMetrics` takes `apiKey`, `apiSecret`, `baseUrl`, `timeoutMs`,
`httpClient` and `onError`, with the same defaults as `createNylonPay`.
`getMetrics` sends one request and reports the outcome.

## PaymentInstance lifecycle

Events: `processing`, `success`, `failed`, `cancelled`, `error`.

```php
$payment->on('success', fn (array $data) => /* ... */);
$payment->once('failed', fn (array $data) => /* ... */);
$payment->off('success', $handler);
$tx = $payment->wait();
```

Polling runs inside `wait()`. If initiation fails at the server, the instance emits `"error"` when `wait()` is called.

## Webhooks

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
`x-nylon-signature`. Verification never throws. It returns `false` on any failure.

## Errors

- Misconfiguration and client validation throw `SdkException` with `reason`.
- Sync operations return `Result` errors as JSON-serialized strings, use `parseError()`.
- Branch on `reason`, never message text.

Categories: `auth`, `validation`, `limit`, `rate_limit`, `account`, `provider`, `duplicate`, `not_found`, `internal`, `network`, `timeout`.

## Development

Requires PHP 8.3.36+, 8.4.27+ or 8.5.12+ with `curl`, `json`, `mbstring`, `openssl`, and Composer.

```bash
composer install
composer test              # unit + security
composer test:integration  # I1–I19 against sandbox (.env)
composer check             # cs-check + phpstan + tests
```

Integration tests load credentials from a `.env` file in the package root:

```bash
NYLONPAY_API_KEY=npk_...
NYLONPAY_API_SECRET=nps_...
NYLONPAY_BASE_URL=http://localhost:8000/api/services
```

**Publish gate:** run `composer check` and the full integration suite against sandbox before any Packagist release.

## Related SDKs

- [PHP SDK](https://github.com/nile-squad/nylonpay-php) (this package)
- [TypeScript SDK](https://github.com/nile-squad/nylonpay-ts)
- [Python SDK](https://github.com/nile-squad/nylonpay-py)
- [SDK Spec](https://github.com/nile-squad/specs)

## License

MIT

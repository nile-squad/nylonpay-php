# Changelog

## 0.5.0

Upgrading from 0.4.0.

### Added

- `createNylonMetrics(['apiKey' => ..., 'apiSecret' => ...])` returns a client with one operation, `getMetrics()`: every wallet in your business with its balance, totals, average processing times, monthly limit and accounts, the same figures as the balance card on your dashboard. It takes a key of the type **Metrics (read only)**, created under API Settings. Nylon Pay answers once every 5 minutes for each business; sooner returns `RATE_LIMIT`. Amounts are decimal strings.
- `verifyWebhookSignature` accepts the longer HMAC-SHA-512 signature (128 lowercase hex characters) that every webhook carries in `x-nylon-signature-v2`, beside the one in `x-nylon-signature`.

### Fixed

- A request that runs past `timeoutMs` now returns `TIMEOUT`, as in every other Nylon Pay SDK. It returned `SERVICES_DOWN` before. If you branch on `SERVICES_DOWN` to catch slow answers, add `TIMEOUT`.
- `verifyWebhookSignature` returns `false` when `secret` is empty, so a webhook secret you forgot to set never accepts a webhook.

## 0.4.0

Upgrading from 0.3.0.

### Added

- `'sms' => ['message' => ...]` on `collectPayment` and `collectPaymentAndResolve` sends your own text to the payer when the payment succeeds. The text is 1 to 160 characters after trimming, else a `validation` error. Each SMS costs 50 UGX from your main UGX wallet. If the wallet is short or SMS is unavailable for your account, the SMS is skipped and nothing is charged. With SMS Notifications on, your text replaces the standard success SMS. Sandbox payments never send.
- `'currency' => 'XAF'` for the Republic of Congo, on MTN and Airtel. Amounts are whole francs. `XAF` has no Nylon minimum, the same as `KES`, `TZS`, `RWF` and `CDF`.

### Fixed

- `metadata` always goes out as a JSON object, exactly as you wrote it. An empty `metadata => []` used to be sent as `[]` and refused, and keys such as `"0"` and `"1"` turned into a list.
- Text containing the line separators U+2028 or U+2029 now signs correctly. PHP wrote them as `\u2028`, the server reads them as they are, so the signatures did not match and the request failed.
- `off()` now removes a handler added with `once()`. It was never found, so the handler still ran.
- A payment that is already finished when `wait()` starts fires its `success`, `failed` or `cancelled` event once, with the transaction. It fired twice, the first time without one.
- A response body over 10 MB is now an `INTERNAL` error after one try. It was reported as an unreachable server and sent again three times.
- A `reference` with a newline after the UUID is refused before anything is sent, as the server does.
- `testOutcome` accepts `pin_invalid` and `prompt_expired`, the two sandbox outcomes the server already accepted. `FAILURE_CODES` and `SANDBOX_TEST_OUTCOMES` list them, so a transaction that failed with either now has a code your types know.
- `collectPaymentAndResolve` with `sms` now sends the text. The server ignored it before (needs the matching Nylon Pay server release).

- `Phone::normalize` gives a local `XAF` number the Republic of Congo dial code `242` and keeps its leading `0`: `06 123 4567` becomes `242061234567`. `+242 06 123 4567` passes through as `242061234567`.
- `getTransaction` and other signed responses that contain an empty object, such as empty `metadata`, now verify instead of failing with "Could not verify the server response".

### Changed

- Requires PHP 8.3.36+, 8.4.27+ or 8.5.12+, the releases that fix the two critical October 2026 PHP flaws.

## 0.3.0

Upgrading from 0.2.1.

### Added

- Sandbox-only `'prompt' => 'pin'` on `collectPayment`, `collectPaymentAndResolve`, `makePayout` and `makePayoutAndResolve`. With a sandbox key the payment waits until the merchant types the customer's 5-digit PIN on the dashboard phone simulator (up to about 2 minutes, 3 tries). The PIN is one per merchant and works with every sandbox key of that merchant. Order when several sandbox options are set: `testOutcome` forces the result and `prompt` is ignored; `prompt` alone waits for the PIN; neither lets the sandbox decide on its own.

## 0.2.1

Upgrading from 0.2.0.

### Fixed

- Documentation only: removed em dashes from the README and the source docblocks, and reworded the few sentences that punctuation left awkward. No behavior change.

## 0.2.0

Upgrading from 0.1.1.

### Added

- `SdkError` uses ALL-CAPS `$reason` (`AUTH`, `NETWORK`, `SERVICES_DOWN`, …). `NETWORK` means this machine is offline. `SERVICES_DOWN` means Nylon Pay did not complete the request. `$category` and string `$code` remain deprecated aliases this release.
- `onError` in `createNylonPay` receives final structured operation errors for the SDK instance. A successful call skips further down-checks for about 5 minutes. If the last check is older than that, it checks again rather than treating Nylon as still down. After a failure, the next operation is checked before it is attempted.
- `on_hold` is a non-terminal / processing event, matching TypeScript and Python. `under_review` normalizes to `on_hold`.
- `parseError` reads an optional `-- error-code:` suffix onto `SdkError::$code`. `createSdkException` forwards it as `SdkException::$errorCode` (`Exception` already owns integer `$code`).
- Status and transaction payloads may include `id`, `operatorTid`, `failureReason`, `failureCategory`, `failureCode`, `statusText`, and `delayed`.
- Requests now send `x-nylon-features`, declaring what this client can parse. The backend withholds wire additions from clients that do not list them, so older releases keep receiving the message shape they were built against.
- `testOutcome` accepts Nylon failure-code literals, matching TypeScript and Python.

### Changed

- The default API address is now `https://api.nylonpay.com/api/services`. The original address, `https://api.nylonpay.nilesquad.com/api/services`, is still served; pass it as `baseUrl` to keep using it. Both are exported as `Config::DEFAULT_BASE_URL` and `Config::LEGACY_BASE_URL`. Earlier releases keep working unchanged.
- `Phone::normalize` gives a 9-digit local number typed without its leading `0` the dial code for the payment currency (`712345678` with `TZS` becomes `255712345678`).
- Webhook collections send `type: "collection"` plus `legacyType: "charge"` this window.

### Fixed

- Client-side `testOutcome` validation now accepts the same Nylon failure codes the backend does. It previously rejected anything except `"success"` and `"fail"`.

### Notes

- Invoices need Level 2 verification in every currency. Below Level 2, creating an invoice returns an `account` error that a retry cannot fix.

## 0.1.1

Upgrading from 0.1.0. **Upgrade if your metadata keys are not plain ASCII.**

### Fixed, critical

- **Requests with non-Latin metadata keys failed authentication.** The canonical
  payload sorted object keys by UTF-16 **little-endian** bytes, which is not
  UTF-16 code-unit order: little-endian compares the low byte first, so `"Ā"`
  (U+0100) sorted before `"Z"` (U+005A) where the correct order is the reverse.
  Any sibling key set containing a character whose low byte is below `0x20`, Cyrillic, CJK, Latin Extended, emoji, was canonicalized differently from the
  server, so a correctly-formed request was rejected as an authentication
  failure. Sorting is now by UTF-16 **big-endian** bytes, which is equivalent to
  code-unit order.

  Pure-ASCII payloads were never affected, so most integrations saw nothing.

### Fixed

- An empty JSON object in a payload now canonicalizes as `{}` instead of `[]`.
  PHP's `[]` is both an empty list and an empty map; pass an `stdClass` (or any
  object) where an empty JSON object is meant and it now survives sorting and
  serialization intact. Nested objects passed as `stdClass` are sorted too.
- Numeric-string object keys such as `"0"`, which PHP silently converts to an
  int, no longer reach the key comparator as an int.

### Added

- The spec's canonical signing conformance vectors V1–V7 now ship as a unit test
  (spec requirement S19), pinning this SDK to the backend rather than only to
  itself. V7 covers the ordering bug above.
- `testOutcome` on `collectPayment`, `collectPaymentAndResolve`, `makePayout`
  and `makePayoutAndResolve`. Pass `"success"` or `"fail"` with a sandbox key to
  force the result instead of letting the sandbox pick one at random. Rejected
  on live keys.

### Changed

- The server fingerprint no longer includes the PHP version or SAPI. It is a
  stable identifier for the machine, and a runtime version changed it on every
  upgrade while being something the other SDKs cannot obtain the same way. OS
  type, platform, architecture, release and hostname still go into it.

  Nothing to do on upgrade. The server treats the fingerprint as opaque and
  signs with the value it receives, so a client on the older version keeps
  working alongside one on this.

## 0.1.0

Initial alpha release implementing Nylon Pay SDK Spec v2.0.0.

### Added

- Factory `createNylonPay()` with secret-aware singleton cache
- All 11 operations: collect, payout, resolve variants, status, transaction, list, verify phone, invoice, webhook verification
- `PaymentInstance` with `on` / `once` / `off` / `wait` lifecycle
- HMAC-SHA256 request signing with RFC 8785 JCS canonical payloads
- Response signature verification with `_requestNonce` binding (D21)
- Streamed 10 MiB response size cap enforced during read (S17)
- Webhook verification with replay protection and lowercase-hex enforcement
- Canonical security suite S1–S18 and integration suite I1–I19
- Zero runtime Composer dependencies (`ext-curl` transport)

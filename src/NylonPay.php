<?php

declare(strict_types=1);

namespace NileSquad\NylonPay;

/**
 * Merchant-facing SDK facade with all payment operations.
 *
 * @phpstan-import-type TransactionFetcher from PaymentInstance
 * @phpstan-import-type PaymentDeps from PaymentInstance
 * @phpstan-import-type InitialResponse from PaymentInstance
 */
final class NylonPay
{
    private const UUID_REGEX = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /** One SMS: the longest custom text we send for a collection. */
    private const SMS_MESSAGE_MAX_LENGTH = 160;

    private readonly Transport $transport;

    /** @var array<string, mixed> */
    private readonly array $config;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config)
    {
        $this->config = $config;
        $this->transport = new Transport([
            'apiKey' => $config['apiKey'],
            'apiSecret' => $config['apiSecret'],
            'baseUrl' => $config['baseUrl'] ?? Config::DEFAULT_BASE_URL,
            'timeoutMs' => $config['timeoutMs'] ?? Config::DEFAULT_TIMEOUT_MS,
            'maxRetries' => $config['maxRetries'] ?? Config::DEFAULT_MAX_RETRIES,
            'httpClient' => $config['httpClient'] ?? null,
            'onError' => $config['onError'] ?? null,
        ]);
    }

    /**
     * @param array<string, mixed> $input
     */
    public function collectPayment(array $input): PaymentInstance
    {
        $payload = $this->prepareCollectPayload($input);
        $payload = $this->applyBeforeHook('beforeCollect', $payload, $this->prepareCollectPayload(...));

        $result = $this->transport->send([
            'action' => Config::SDK_ACTIONS['collectPayment'],
            'payload' => Wire::toWire($payload),
        ]);

        $this->runAfterHook('afterCollect', $result, $payload, $input);

        if ($result->isErr()) {
            return new PaymentInstance(
                ['reference' => $payload['reference'], 'status' => 'pending'],
                array_merge($this->commonDeps(), ['initialError' => ParseError::parse($result->error())]),
            );
        }

        /** @var array<string, mixed> $value */
        $value = $result->value();

        return new PaymentInstance($value, $this->commonDeps());
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<array<string, mixed>, string>
     */
    public function collectPaymentAndResolve(array $input): Result
    {
        $payload = $this->prepareCollectPayload($input);
        $payload = $this->applyBeforeHook('beforeCollect', $payload, $this->prepareCollectPayload(...));

        $result = $this->transport->send([
            'action' => Config::SDK_ACTIONS['collectPaymentAndResolve'],
            'payload' => Wire::toWire($payload),
        ]);

        $this->runAfterHook('afterCollect', $result, $payload, $input);

        if ($result->isErr()) {
            return $result;
        }

        /** @var array<string, mixed> $transaction */
        $transaction = $result->value();

        return $this->continueResolveIfNeeded($transaction);
    }

    /**
     * @param array<string, mixed> $input
     */
    public function makePayout(array $input): PaymentInstance
    {
        $payload = $this->preparePayoutPayload($input);
        $payload = $this->applyBeforeHook('beforePayout', $payload, $this->preparePayoutPayload(...));

        $result = $this->transport->send([
            'action' => Config::SDK_ACTIONS['makePayout'],
            'payload' => Wire::toWire($payload),
        ]);

        $this->runAfterHook('afterPayout', $result, $payload, $input);

        if ($result->isErr()) {
            return new PaymentInstance(
                ['reference' => $payload['reference'], 'status' => 'pending'],
                array_merge($this->commonDeps(), ['initialError' => ParseError::parse($result->error())]),
            );
        }

        /** @var array<string, mixed> $value */
        $value = $result->value();

        return new PaymentInstance($value, $this->commonDeps());
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<array<string, mixed>, string>
     */
    public function makePayoutAndResolve(array $input): Result
    {
        $payload = $this->preparePayoutPayload($input);
        $payload = $this->applyBeforeHook('beforePayout', $payload, $this->preparePayoutPayload(...));

        $result = $this->transport->send([
            'action' => Config::SDK_ACTIONS['makePayoutAndResolve'],
            'payload' => Wire::toWire($payload),
        ]);

        $this->runAfterHook('afterPayout', $result, $payload, $input);

        if ($result->isErr()) {
            return $result;
        }

        /** @var array<string, mixed> $transaction */
        $transaction = $result->value();

        return $this->continueResolveIfNeeded($transaction);
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<array<string, mixed>, string>
     */
    public function payBill(array $input): Result
    {
        $phone = $input['phone'] ?? null;
        if (!is_string($phone) || trim($phone) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'phone is required'));
        }
        $meterNumber = $input['meterNumber'] ?? null;
        if (!is_string($meterNumber) || trim($meterNumber) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'meterNumber is required'));
        }
        $amount = $input['amount'] ?? null;
        if (!is_int($amount) || $amount <= 0) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'amount must be a positive integer'));
        }

        $normalizedPhone = Phone::normalize($phone, 'UGX');
        if (!Phone::isValidFormat($normalizedPhone)) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'phone must be a valid phone number'));
        }

        $rawReference = $input['reference'] ?? null;
        $reference = $this->resolveReference(is_string($rawReference) ? $rawReference : null);

        return $this->transport->send([
            'action' => Config::SDK_ACTIONS['payBill'],
            'payload' => Wire::toWire(array_merge($input, [
                'phone' => $normalizedPhone,
                'reference' => $reference,
            ])),
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<array<string, mixed>, string>
     */
    public function buyAirtime(array $input): Result
    {
        $phone = $input['phone'] ?? null;
        if (!is_string($phone) || trim($phone) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'phone is required'));
        }
        $purchaseType = $input['purchaseType'] ?? null;
        if ($purchaseType !== 'airtime' && $purchaseType !== 'bundle') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'purchaseType must be airtime or bundle'));
        }
        if ($purchaseType === 'airtime') {
            $amount = $input['amount'] ?? null;
            if (!is_int($amount) || $amount <= 0) {
                throw ParseError::createSdkException(new SdkError('VALIDATION', 'amount must be a positive integer'));
            }
        } else {
            $bundleId = $input['bundleId'] ?? null;
            if (!is_string($bundleId) || trim($bundleId) === '') {
                throw ParseError::createSdkException(new SdkError('VALIDATION', 'bundleId is required'));
            }
        }

        $normalizedPhone = Phone::normalize($phone, 'UGX');
        if (!Phone::isValidFormat($normalizedPhone)) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'phone must be a valid phone number'));
        }

        $rawReference = $input['reference'] ?? null;
        $reference = $this->resolveReference(is_string($rawReference) ? $rawReference : null);

        return $this->transport->send([
            'action' => Config::SDK_ACTIONS['buyAirtime'],
            'payload' => Wire::toWire(array_merge($input, [
                'phone' => $normalizedPhone,
                'reference' => $reference,
            ])),
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<array<string, mixed>, string>
     */
    public function getStatus(array $input): Result
    {
        $reference = $input['reference'] ?? null;
        if (!is_string($reference) || trim($reference) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'reference is required'));
        }

        return $this->transport->send([
            'action' => Config::SDK_ACTIONS['getStatus'],
            'payload' => Wire::toWire(['reference' => $reference]),
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<array<string, mixed>, string>
     */
    public function getTransaction(array $input): Result
    {
        $id = $input['id'] ?? null;
        $reference = $input['reference'] ?? null;

        if ((!is_string($id) || $id === '') && (!is_string($reference) || $reference === '')) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'id or reference is required'));
        }

        return $this->transport->send([
            'action' => Config::SDK_ACTIONS['getTransaction'],
            'payload' => Wire::toWire(array_filter([
                'id' => is_string($id) ? $id : null,
                'reference' => is_string($reference) ? $reference : null,
            ], static fn (mixed $value): bool => $value !== null)),
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<array<string, mixed>, string>
     */
    public function listTransactions(array $input = []): Result
    {
        $result = $this->transport->send([
            'action' => Config::SDK_ACTIONS['listTransactions'],
            'payload' => Wire::toWire($input),
        ]);

        if ($result->isErr()) {
            return $result;
        }

        /** @var array<string, mixed> $data */
        $data = $result->value();

        return Result::ok([
            'transactions' => $data['transactions'] ?? [],
            'count' => (int) ($data['count'] ?? 0),
            'limit' => (int) ($data['limit'] ?? 20),
            'offset' => (int) ($data['offset'] ?? 0),
            'tags' => $data['tags'] ?? [],
        ]);
    }

    /**
     * @param array<string, mixed> $options
     * @return Result<array<string, mixed>, string>
     */
    public function getTransactionsByTag(string $tag, array $options = []): Result
    {
        if (trim($tag) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'tag is required'));
        }

        return $this->listTransactions(array_merge($options, ['tags' => [$tag]]));
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<array<string, mixed>, string>
     */
    public function verifyPhone(array $input): Result
    {
        $phoneNumber = $input['phoneNumber'] ?? null;
        if (!is_string($phoneNumber) || trim($phoneNumber) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'phoneNumber is required'));
        }

        $normalized = Phone::normalize($phoneNumber);
        if (!Phone::isValidFormat($normalized)) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'phoneNumber must be a valid phone number'));
        }

        $payload = array_merge($input, ['phoneNumber' => $normalized]);

        return $this->transport->send([
            'action' => Config::SDK_ACTIONS['verifyPhone'],
            'payload' => Wire::toWire($payload),
        ]);
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<array<string, mixed>, string>
     */
    public function createInvoice(array $input): Result
    {
        $amount = $input['amount'] ?? null;
        $currency = is_string($input['currency'] ?? null) ? $input['currency'] : 'UGX';
        if (!is_int($amount) || $amount <= 0) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'amount must be a positive integer'));
        }

        if (!Config::hasNoNylonFloor($currency) && $amount < Config::MIN_COLLECTION_AMOUNT) {
            throw ParseError::createSdkException(new SdkError(
                'VALIDATION',
                'Collection amount must be at least ' . Config::MIN_COLLECTION_AMOUNT . ' UGX',
            ));
        }

        $customerEmail = $input['customerEmail'] ?? null;
        if (!is_string($customerEmail) || trim($customerEmail) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'customerEmail is required'));
        }

        $items = $input['items'] ?? null;
        if (is_array($items)) {
            if (count($items) > 50) {
                throw ParseError::createSdkException(new SdkError('VALIDATION', 'items must not exceed 50'));
            }

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $quantity = $item['quantity'] ?? null;
                $unitPrice = $item['unitPrice'] ?? null;

                if (!is_int($quantity) || $quantity <= 0) {
                    throw ParseError::createSdkException(new SdkError('VALIDATION', 'item quantity must be a positive integer'));
                }

                if (!is_int($unitPrice) || $unitPrice <= 0) {
                    throw ParseError::createSdkException(new SdkError('VALIDATION', 'item unitPrice must be a positive integer'));
                }
            }
        }

        return $this->transport->send([
            'action' => Config::SDK_ACTIONS['createInvoice'],
            'payload' => Wire::toWire($input),
        ]);
    }

    /**
     * @param array{
     *   payload: string|resource,
     *   signature: string|null,
     *   secret: string,
     *   toleranceSeconds?: int|null
     * } $input
     */
    public function verifyWebhookSignature(array $input): bool
    {
        return VerifyWebhook::verify($input);
    }

    /** @return PaymentDeps */
    private function commonDeps(): array
    {
        return [
            'fetchStatus' => fn (array $payload): Result => $this->getStatus($payload),
            'fetchTransaction' => fn (array $payload): Result => $this->getTransaction($payload),
            'pollIntervalMs' => $this->config['maxPollIntervalMs'] ?? Config::DEFAULT_MAX_POLL_INTERVAL_MS,
            'maxPollDurationMs' => $this->config['maxPollDurationMs'] ?? null,
            'maxPollAttempts' => $this->config['maxPollAttempts'] ?? null,
            'onDelayed' => $this->config['onDelayed'] ?? 'wait',
        ];
    }

    /**
     * @param array<string, mixed> $transaction
     *
     * @return Result<array<string, mixed>, string>
     */
    private function continueResolveIfNeeded(array $transaction): Result
    {
        $status = (string) ($transaction['status'] ?? '');
        if (PollInterval::isTerminal($status)) {
            return Result::ok($transaction);
        }

        return PollUntilTerminal::run(array_merge($this->pollDeps(), [
            'reference' => (string) ($transaction['reference'] ?? ''),
        ]));
    }

    /**
     * The polling dependencies minus `reference`, which each caller merges in
     * for the transaction it is waiting on.
     *
     * @return array{
     *   fetchStatus: TransactionFetcher,
     *   fetchTransaction: TransactionFetcher,
     *   pollIntervalMs: int,
     *   maxPollDurationMs: int|null,
     *   maxPollAttempts: int|null,
     *   onDelayed: 'wait'|'return'
     * }
     */
    private function pollDeps(): array
    {
        return [
            'fetchStatus' => fn (array $payload): Result => $this->getStatus($payload),
            'fetchTransaction' => fn (array $payload): Result => $this->getTransaction($payload),
            'pollIntervalMs' => $this->config['maxPollIntervalMs'] ?? Config::DEFAULT_MAX_POLL_INTERVAL_MS,
            'maxPollDurationMs' => $this->config['maxPollDurationMs'] ?? null,
            'maxPollAttempts' => $this->config['maxPollAttempts'] ?? null,
            'onDelayed' => $this->config['onDelayed'] ?? 'wait',
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function prepareCollectPayload(array $input): array
    {
        $reference = $this->resolveReference($input['reference'] ?? null);
        $amount = $input['amount'] ?? null;
        $currency = is_string($input['currency'] ?? null) ? $input['currency'] : 'UGX';

        if (!is_int($amount) || $amount <= 0) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'amount must be a positive integer'));
        }

        if (!Config::hasNoNylonFloor($currency) && $amount < Config::MIN_COLLECTION_AMOUNT) {
            throw ParseError::createSdkException(new SdkError(
                'VALIDATION',
                'Collection amount must be at least ' . Config::MIN_COLLECTION_AMOUNT . ' UGX',
            ));
        }

        $customer = $input['customer'] ?? null;
        if (!is_array($customer)) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'customer.name is required'));
        }

        $name = $customer['name'] ?? null;
        $phoneNumber = $customer['phoneNumber'] ?? null;

        if (!is_string($name) || trim($name) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'customer.name is required'));
        }

        if (!is_string($phoneNumber) || trim($phoneNumber) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'customer.phoneNumber is required'));
        }

        $normalizedPhone = Phone::normalize($phoneNumber, $currency);
        if (!Phone::isValidFormat($normalizedPhone)) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'customer.phoneNumber must be a valid phone number'));
        }

        $description = $input['description'] ?? null;
        if (!is_string($description) || trim($description) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'description is required'));
        }

        $this->validateTestOutcome($input['testOutcome'] ?? null);
        $this->validateSandboxPrompt($input['prompt'] ?? null);
        $sms = $this->normalizeSms($input['sms'] ?? null);

        $method = $input['method'] ?? 'mobileMoney';
        if ($method === 'bank' && !isset($input['bank'])) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'bank details are required when method is "bank"'));
        }

        $payload = $input;
        $payload['reference'] = $reference;
        $payload['customer'] = array_merge($customer, ['phoneNumber' => $normalizedPhone]);
        if ($sms !== null) {
            $payload['sms'] = $sms;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function preparePayoutPayload(array $input): array
    {
        $reference = $this->resolveReference($input['reference'] ?? null);
        $amount = $input['amount'] ?? null;
        $currency = is_string($input['currency'] ?? null) ? $input['currency'] : 'UGX';

        if (!is_int($amount) || $amount <= 0) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'amount must be a positive integer'));
        }

        if (!Config::hasNoNylonFloor($currency) && $amount < Config::MIN_DISBURSEMENT_AMOUNT) {
            throw ParseError::createSdkException(new SdkError(
                'VALIDATION',
                'Payout amount must be at least ' . Config::MIN_DISBURSEMENT_AMOUNT . ' UGX',
            ));
        }

        $customer = $input['customer'] ?? null;
        if (!is_array($customer)) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'customer.name is required'));
        }

        $name = $customer['name'] ?? null;
        $phoneNumber = $customer['phoneNumber'] ?? null;

        if (!is_string($name) || trim($name) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'customer.name is required'));
        }

        if (!is_string($phoneNumber) || trim($phoneNumber) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'customer.phoneNumber is required'));
        }

        $normalizedPhone = Phone::normalize($phoneNumber, $currency);
        if (!Phone::isValidFormat($normalizedPhone)) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'customer.phoneNumber must be a valid phone number'));
        }

        $description = $input['description'] ?? null;
        if (!is_string($description) || trim($description) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'description is required'));
        }

        $this->validateTestOutcome($input['testOutcome'] ?? null);
        $this->validateSandboxPrompt($input['prompt'] ?? null);

        $destination = $input['destination'] ?? null;
        if (!is_array($destination)) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'destination.accountHolderName is required'));
        }

        $accountHolderName = $destination['accountHolderName'] ?? null;
        $accountNumber = $destination['accountNumber'] ?? null;

        if (!is_string($accountHolderName) || trim($accountHolderName) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'destination.accountHolderName is required'));
        }

        if (!is_string($accountNumber) || trim($accountNumber) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'destination.accountNumber is required'));
        }

        $destinationPhone = $destination['phone'] ?? null;
        if (!is_string($destinationPhone) || trim($destinationPhone) === '') {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'destination.phone is required'));
        }
        $normalizedDestinationPhone = Phone::normalize($destinationPhone, is_string($input['currency'] ?? null) ? $input['currency'] : 'UGX');
        if (!Phone::isValidFormat($normalizedDestinationPhone)) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'destination.phone must be a valid phone number'));
        }

        $payload = $input;
        $payload['reference'] = $reference;
        $payload['customer'] = array_merge($customer, ['phoneNumber' => $normalizedDestinationPhone]);
        $payload['destination'] = array_merge($destination, ['phone' => $normalizedDestinationPhone]);

        return $payload;
    }

    /**
     * Validate the sandbox-only forced outcome. Runs inside both prepare
     * methods (which also re-run on `before*` hook output), so a hook can
     * never smuggle an invalid value past the checks.
     */
    private function validateTestOutcome(mixed $testOutcome): void
    {
        if ($testOutcome !== null && !in_array($testOutcome, Config::SANDBOX_TEST_OUTCOMES, true)) {
            throw ParseError::createSdkException(new SdkError(
                'VALIDATION',
                'testOutcome must be "success", "fail", or a Nylon failure code',
            ));
        }
    }

    /**
     * Validate the sandbox-only customer PIN gate. Same guarantees as
     * validateTestOutcome: runs on hook output too.
     */
    private function validateSandboxPrompt(mixed $prompt): void
    {
        if ($prompt !== null && !in_array($prompt, Config::SANDBOX_PROMPTS, true)) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'prompt must be "pin"'));
        }
    }

    /**
     * Validate the optional custom SMS and return it trimmed, or null when the
     * merchant did not ask for one. The length rule counts the trimmed text, so
     * the wire carries exactly what was counted. Runs on `before*` hook output
     * too, like validateTestOutcome.
     *
     * @return array{message: string}|null
     */
    private function normalizeSms(mixed $sms): ?array
    {
        if ($sms === null) {
            return null;
        }

        $message = is_array($sms) && is_string($sms['message'] ?? null) ? trim($sms['message']) : '';
        if ($message === '') {
            throw ParseError::createSdkException(new SdkError(
                'VALIDATION',
                'sms.message cannot be empty. Write the text to send, up to ' . self::SMS_MESSAGE_MAX_LENGTH . ' characters.',
            ));
        }

        if ($this->utf16Length($message) > self::SMS_MESSAGE_MAX_LENGTH) {
            throw ParseError::createSdkException(new SdkError(
                'VALIDATION',
                'sms.message is too long for one SMS. Use ' . self::SMS_MESSAGE_MAX_LENGTH . ' characters or fewer.',
            ));
        }

        return ['message' => $message];
    }

    /**
     * Length in UTF-16 code units, the way JavaScript's `String.length` counts.
     * The SMS length rule counts like the TypeScript SDK and the backend do, so
     * an emoji counts as two and every SDK accepts exactly the same texts.
     */
    private function utf16Length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    private function resolveReference(?string $reference): string
    {
        if ($reference === null) {
            return $this->generateReference();
        }

        if (preg_match(self::UUID_REGEX, $reference) !== 1) {
            throw ParseError::createSdkException(new SdkError('VALIDATION', 'reference must be a valid UUID'));
        }

        return $reference;
    }

    private function generateReference(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $prepare
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function applyBeforeHook(string $hookName, array $payload, callable $prepare): array
    {
        $hooks = $this->config['hooks'] ?? null;
        if (!is_array($hooks)) {
            return $payload;
        }

        $hook = $hooks[$hookName] ?? null;
        if (!is_array($hook) || ($hook['enabled'] ?? true) === false) {
            return $payload;
        }

        $mutated = $this->runHook($hook, $payload);
        if ($mutated === null) {
            return $payload;
        }

        if (!is_array($mutated)) {
            return $payload;
        }

        if (!isset($mutated['reference'])) {
            $mutated['reference'] = $payload['reference'];
        }

        return $prepare($mutated);
    }

    /**
     * @param array<string, mixed> $hook
     * @param array<string, mixed> $payload
     */
    private function runHook(array $hook, mixed $payload): mixed
    {
        $fn = $hook['fn'] ?? null;
        if (!is_callable($fn)) {
            return null;
        }

        $result = Result::try(static fn () => $fn($payload));
        if ($result->isErr()) {
            $onError = $hook['onError'] ?? null;
            if (is_callable($onError)) {
                Result::try(static fn () => $onError($result->error()));
            }

            return null;
        }

        return $result->value();
    }

    /**
     * @param Result<array<string, mixed>, string> $result
     * @param array<string, mixed>                  $wirePayload
     * @param array<string, mixed>                  $rawInput
     */
    private function runAfterHook(string $hookName, Result $result, array $wirePayload, array $rawInput): void
    {
        $hooks = $this->config['hooks'] ?? null;
        if (!is_array($hooks)) {
            return;
        }

        $hook = $hooks[$hookName] ?? null;
        if (!is_array($hook) || ($hook['enabled'] ?? true) === false) {
            return;
        }

        $hookResult = $result->isOk()
            ? Result::ok([
                'reference' => is_array($result->value()) ? ($result->value()['reference'] ?? null) : null,
                'status' => is_array($result->value()) ? ($result->value()['status'] ?? null) : null,
            ])
            : Result::err($result->error());

        $this->runHook($hook, [
            'result' => $hookResult,
            'wire' => $wirePayload,
            'raw' => $rawInput,
        ]);
    }
}

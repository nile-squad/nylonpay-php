<?php

declare(strict_types=1);

namespace NileSquad\NylonPay\Tests\Unit;

use NileSquad\NylonPay\CreateNylonPay;
use NileSquad\NylonPay\NylonPay;
use NileSquad\NylonPay\SdkException;
use NileSquad\NylonPay\Signature;
use NileSquad\NylonPay\Tests\Support\MockHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * Sandbox-only `testOutcome` prop: forces a sandbox transaction to succeed
 * or fail so merchants can walk both paths on demand. Omitted = random.
 */
final class TestOutcomeTest extends TestCase
{
    private const SECRET = 'nps_test_outcome_secret_xyz';

    /** @var array<int, array{url: string, body: string}> */
    private array $requests = [];

    private function sdkWithCapture(): NylonPay
    {
        $client = new MockHttpClient();
        $client->setHandler(
            function (string $url, string $body, array $headers): array {
                $this->requests[] = ['url' => $url, 'body' => $body];
                $decoded = json_decode($body, true);
                $reference = is_array($decoded) ? ($decoded['payload']['reference'] ?? 'ref-fallback') : 'ref-fallback';
                $nonce = $headers['x-nylon-nonce'] ?? '';
                $bound = ['reference' => $reference, 'status' => 'pending', '_requestNonce' => $nonce];
                $sig = hash_hmac('sha256', Signature::createCanonicalPayload($bound), self::SECRET);

                return [
                    'statusCode' => 200,
                    'body' => json_encode([
                        'status' => true,
                        'message' => 'ok',
                        'data' => [...$bound, '_responseSignature' => $sig],
                    ], JSON_THROW_ON_ERROR),
                ];
            }
        );

        return CreateNylonPay::create([
            'apiKey' => 'npk_test_outcome',
            'apiSecret' => self::SECRET,
            'baseUrl' => 'https://api.test/services',
            'maxRetries' => 0,
            'httpClient' => $client,
            'force' => true,
        ]);
    }

    /** @return array<string, mixed> */
    private function lastWirePayload(): array
    {
        $decoded = json_decode($this->requests[count($this->requests) - 1]['body'], true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('payload', $decoded);

        /** @var array<string, mixed> $payload */
        $payload = $decoded['payload'];

        return $payload;
    }

    /** @return array<string, mixed> */
    private function collectBase(): array
    {
        return [
            'amount' => 1000,
            'currency' => 'UGX',
            'customer' => ['name' => 'Alice', 'phoneNumber' => '+256700000000'],
            'description' => 'Order #1',
        ];
    }

    /** @return array<string, mixed> */
    private function payoutBase(): array
    {
        return [
            'amount' => 5000,
            'currency' => 'UGX',
            'customer' => ['name' => 'Alice', 'phoneNumber' => '+256700000000'],
            'destination' => ['accountHolderName' => 'Alice', 'accountNumber' => '123456', 'phone' => '+256700000000'],
            'description' => 'Payout #1',
        ];
    }

    public function testCollectPaymentForwardsTestOutcome(): void
    {
        $sdk = $this->sdkWithCapture();
        $sdk->collectPayment([...$this->collectBase(), 'testOutcome' => 'fail']);

        self::assertSame('fail', $this->lastWirePayload()['testOutcome'] ?? null);
    }

    public function testMakePayoutForwardsTestOutcome(): void
    {
        $sdk = $this->sdkWithCapture();
        $sdk->makePayout([...$this->payoutBase(), 'testOutcome' => 'success']);

        self::assertSame('success', $this->lastWirePayload()['testOutcome'] ?? null);
    }

    public function testOmittedTestOutcomeIsAbsentFromWire(): void
    {
        $sdk = $this->sdkWithCapture();
        $sdk->collectPayment($this->collectBase());

        self::assertArrayNotHasKey('testOutcome', $this->lastWirePayload());
    }

    public function testCollectPaymentForwardsFailureCodeTestOutcome(): void
    {
        $sdk = $this->sdkWithCapture();
        $sdk->collectPayment([...$this->collectBase(), 'testOutcome' => 'insufficient_balance']);

        self::assertSame('insufficient_balance', $this->lastWirePayload()['testOutcome'] ?? null);
    }

    public function testInvalidTestOutcomeThrowsBeforeNetwork(): void
    {
        $sdk = $this->sdkWithCapture();

        try {
            $sdk->collectPayment([...$this->collectBase(), 'testOutcome' => 'sometimes']);
            self::fail('Expected SdkException for invalid testOutcome');
        } catch (SdkException $e) {
            self::assertSame('validation', $e->category);
            self::assertStringContainsString(
                'testOutcome must be "success", "fail", or a Nylon failure code',
                $e->getMessage()
            );
        }

        try {
            $sdk->makePayout([...$this->payoutBase(), 'testOutcome' => 'sometimes']);
            self::fail('Expected SdkException for invalid testOutcome');
        } catch (SdkException $e) {
            self::assertSame('validation', $e->category);
        }

        self::assertCount(0, $this->requests);
    }

    public function testCollectPaymentForwardsPromptPinOnWire(): void
    {
        $sdk = $this->sdkWithCapture();
        $sdk->collectPayment([...$this->collectBase(), 'prompt' => 'pin']);

        self::assertSame('pin', $this->lastWirePayload()['prompt'] ?? null);
    }

    public function testMakePayoutForwardsPromptPinOnWire(): void
    {
        $sdk = $this->sdkWithCapture();
        $sdk->makePayout([...$this->payoutBase(), 'prompt' => 'pin']);

        self::assertSame('pin', $this->lastWirePayload()['prompt'] ?? null);
    }

    public function testOmittedPromptIsAbsentFromWire(): void
    {
        $sdk = $this->sdkWithCapture();
        $sdk->collectPayment($this->collectBase());

        self::assertArrayNotHasKey('prompt', $this->lastWirePayload());
    }

    public function testInvalidPromptThrowsBeforeNetwork(): void
    {
        $sdk = $this->sdkWithCapture();

        try {
            $sdk->collectPayment([...$this->collectBase(), 'prompt' => 'later']);
            self::fail('Expected SdkException for invalid prompt');
        } catch (SdkException $e) {
            self::assertSame('validation', $e->category);
            self::assertStringContainsString('prompt must be "pin"', $e->getMessage());
        }

        try {
            $sdk->makePayout([...$this->payoutBase(), 'prompt' => 'later']);
            self::fail('Expected SdkException for invalid prompt');
        } catch (SdkException $e) {
            self::assertSame('validation', $e->category);
        }

        self::assertCount(0, $this->requests);
    }

    public function testCollectPaymentForwardsTrimmedSmsOnWire(): void
    {
        $sdk = $this->sdkWithCapture();
        $sdk->collectPayment([
            ...$this->collectBase(),
            'sms' => ['message' => '  Thanks. Your loan balance is UGX 40,000.  '],
        ]);

        self::assertSame(
            ['message' => 'Thanks. Your loan balance is UGX 40,000.'],
            $this->lastWirePayload()['sms'] ?? null
        );
    }

    public function testOmittedSmsIsAbsentFromWire(): void
    {
        $sdk = $this->sdkWithCapture();
        $sdk->collectPayment($this->collectBase());

        self::assertArrayNotHasKey('sms', $this->lastWirePayload());
    }

    public function testSmsMessageOf160CharactersIsAccepted(): void
    {
        $sdk = $this->sdkWithCapture();
        $sdk->collectPayment([...$this->collectBase(), 'sms' => ['message' => str_repeat('a', 160)]]);

        $sms = $this->lastWirePayload()['sms'] ?? null;
        self::assertIsArray($sms);
        self::assertSame(160, strlen((string) $sms['message']));
    }

    public function testSmsMessageLengthCountsEmojiAsTwo(): void
    {
        $sdk = $this->sdkWithCapture();
        $sdk->collectPayment([...$this->collectBase(), 'sms' => ['message' => str_repeat("\u{1F600}", 80)]]);
        self::assertCount(1, $this->requests);

        try {
            $sdk->collectPayment([...$this->collectBase(), 'sms' => ['message' => str_repeat("\u{1F600}", 81)]]);
            self::fail('Expected SdkException for an over-long sms.message');
        } catch (SdkException $e) {
            self::assertStringContainsString('sms.message is too long for one SMS', $e->getMessage());
        }

        self::assertCount(1, $this->requests);
    }

    public function testEmptySmsMessageThrowsBeforeNetwork(): void
    {
        $sdk = $this->sdkWithCapture();

        foreach (['', '   '] as $message) {
            try {
                $sdk->collectPayment([...$this->collectBase(), 'sms' => ['message' => $message]]);
                self::fail('Expected SdkException for an empty sms.message');
            } catch (SdkException $e) {
                self::assertSame('validation', $e->category);
                self::assertStringContainsString('sms.message cannot be empty', $e->getMessage());
            }
        }

        self::assertCount(0, $this->requests);
    }

    public function testSmsMessageOver160CharactersThrowsBeforeNetwork(): void
    {
        $sdk = $this->sdkWithCapture();

        try {
            $sdk->collectPayment([...$this->collectBase(), 'sms' => ['message' => str_repeat('a', 161)]]);
            self::fail('Expected SdkException for an over-long sms.message');
        } catch (SdkException $e) {
            self::assertSame('validation', $e->category);
            self::assertStringContainsString('sms.message is too long for one SMS', $e->getMessage());
        }

        self::assertCount(0, $this->requests);
    }
}

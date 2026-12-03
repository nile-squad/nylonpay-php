<?php

declare(strict_types=1);

namespace NileSquad\NylonPay\Tests\Unit;

use NileSquad\NylonPay\CreateNylonPay;
use NileSquad\NylonPay\SdkException;
use NileSquad\NylonPay\Tests\Support\MockHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * A reference is a UUID and nothing else. PCRE's `$` also matches just before
 * a final newline, so without the strict form "<uuid>\n" would pass here and
 * be refused by the server.
 */
final class ReferenceFormatTest extends TestCase
{
    private const UUID = 'd3b07384-d9a0-4b4a-8f7f-3f5b4f13a4f2';

    private function collectWith(string $reference): void
    {
        $sdk = CreateNylonPay::create([
            'apiKey' => 'npk_test_reference',
            'apiSecret' => 'nps_test_reference_secret',
            'baseUrl' => 'https://api.test/services',
            'maxRetries' => 0,
            'httpClient' => new MockHttpClient(),
            'force' => true,
        ]);

        $sdk->collectPayment([
            'amount' => 1000,
            'currency' => 'UGX',
            'customer' => ['name' => 'Ada', 'phoneNumber' => '256700000001'],
            'description' => 'Order',
            'reference' => $reference,
        ]);
    }

    public function testAReferenceWithATrailingNewlineIsRefusedBeforeAnythingIsSent(): void
    {
        $this->expectException(SdkException::class);
        $this->expectExceptionMessage('reference must be a valid UUID');

        $this->collectWith(self::UUID . "\n");
    }
}

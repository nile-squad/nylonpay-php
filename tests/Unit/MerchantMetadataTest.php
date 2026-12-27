<?php

declare(strict_types=1);

namespace NileSquad\NylonPay\Tests\Unit;

use NileSquad\NylonPay\Signature;
use NileSquad\NylonPay\Wire;
use PHPUnit\Framework\TestCase;

/**
 * The merchant's metadata is their own map: it reaches the server as a JSON
 * object, exactly as given, and is signed as the same bytes the server computes.
 */
final class MerchantMetadataTest extends TestCase
{
    /** @param array<string, mixed> $payload */
    private function signedBytes(array $payload): string
    {
        return Signature::createCanonicalPayload(Wire::toWire($payload));
    }

    public function testAnEmptyMetadataMapStaysAnObject(): void
    {
        self::assertSame('{"amount":1,"metadata":{}}', $this->signedBytes(['amount' => 1, 'metadata' => []]));
    }

    public function testMetadataKeysThatLookLikeAListStayAnObject(): void
    {
        self::assertSame(
            '{"metadata":{"0":"a","1":"b"}}',
            $this->signedBytes(['metadata' => ['0' => 'a', '1' => 'b']]),
        );
    }

    public function testMetadataKeysAreNeverRenamed(): void
    {
        $wire = Wire::toWire(['metadata' => ['order_id' => '42', 'customerName' => 'Ada']]);

        self::assertSame(['order_id' => '42', 'customerName' => 'Ada'], (array) $wire['metadata']);
    }

    public function testLineSeparatorsAreSignedAsTheyAreNotEscaped(): void
    {
        // JavaScript writes U+2028 and U+2029 literally. PHP escapes them unless
        // told not to, which would sign different bytes and fail the request.
        $bytes = Signature::createCanonicalPayload(['note' => "a\u{2028}b\u{2029}c"]);

        self::assertSame("{\"note\":\"a\u{2028}b\u{2029}c\"}", $bytes);
    }
}

<?php

declare(strict_types=1);

namespace NileSquad\NylonPay\Tests\Unit;

use function NileSquad\NylonPay\createNylonMetrics;

use NileSquad\NylonPay\CreateNylonPay;
use NileSquad\NylonPay\NylonMetrics;

use function NileSquad\NylonPay\parseError;

use NileSquad\NylonPay\SdkError;
use NileSquad\NylonPay\Signature;
use NileSquad\NylonPay\Tests\Support\MockHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type SentRequest array{url: string, body: string, headers: array<string, string>}
 * @phpstan-type Answer array{statusCode: int, body: string, reasonPhrase?: string}
 */
final class NylonMetricsTest extends TestCase
{
    private const API_KEY = 'npk_metrics';

    private const API_SECRET = 'nps_metrics';

    private const BASE_URL = 'https://unit.test/api/services';

    private const METRICS = [
        'readAt' => '2026-12-27T09:30:00.000Z',
        'wallets' => [
            [
                'country' => 'UG',
                'currency' => 'UGX',
                'balance' => '1250000.0001',
                'netCollected' => '5400000',
                'netPaidOut' => '3100000',
                'netWithdrawn' => '1050000',
                'feesPaid' => '162000.5',
                'averageProcessingTimeMs' => ['all' => 14200, 'successful' => 12100, 'failed' => 41000],
                'monthlyLimit' => [
                    'limit' => '10000000',
                    'used' => '4200000',
                    'reached' => false,
                    'resetsAt' => '2026-12-31T21:00:00.000Z',
                ],
                'accounts' => [
                    [
                        'id' => '7c9e6679-7425-40de-944b-e07fc1f90ae7',
                        'name' => 'Main',
                        'status' => 'active',
                        'currency' => 'UGX',
                        'balance' => '1250000',
                    ],
                    [
                        'id' => '16fd2706-8baf-433b-82eb-8c7fada847da',
                        'name' => 'Shop',
                        'status' => 'resting',
                        'currency' => 'UGX',
                        'balance' => '0.0001',
                    ],
                ],
            ],
            [
                'country' => 'UG',
                'currency' => 'USD',
                'balance' => '18.75',
                'netCollected' => '18.75',
                'netPaidOut' => '0',
                'netWithdrawn' => '0',
                'feesPaid' => '0.6',
                'averageProcessingTimeMs' => ['all' => null, 'successful' => null, 'failed' => null],
                'monthlyLimit' => null,
                'accounts' => [],
            ],
        ],
    ];

    /** @var list<SentRequest> */
    private array $sent = [];

    /**
     * A metrics client whose requests are answered here and kept in $this->sent.
     *
     * @param callable(array<string, string>): Answer $answer
     */
    private function createClient(callable $answer, ?callable $onError = null): NylonMetrics
    {
        $http = new MockHttpClient();
        $http->setHandler(function (string $url, string $body, array $headers) use ($answer): array {
            $this->sent[] = ['url' => $url, 'body' => $body, 'headers' => $headers];

            return $answer($headers);
        });

        return createNylonMetrics([
            'apiKey' => self::API_KEY,
            'apiSecret' => self::API_SECRET,
            'baseUrl' => self::BASE_URL,
            'httpClient' => $http,
            'onError' => $onError,
        ]);
    }

    /**
     * Answer the way the backend does: the nonce inside the data, all of it signed.
     *
     * @param array<string, string> $headers
     * @return Answer
     */
    private static function answerWithMetrics(array $headers): array
    {
        $bound = [...self::METRICS, '_requestNonce' => $headers['x-nylon-nonce']];
        $signature = hash_hmac('sha256', Signature::createCanonicalPayload($bound), self::API_SECRET);

        return [
            'statusCode' => 200,
            'body' => json_encode([
                'status' => true,
                'message' => 'OK',
                'data' => [...$bound, '_responseSignature' => $signature],
            ], JSON_THROW_ON_ERROR),
        ];
    }

    #[DataProvider('badCredentials')]
    public function testAsksForTheSameKeyPairAsCreateNylonPay(string $apiKey, string $apiSecret, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        createNylonMetrics(['apiKey' => $apiKey, 'apiSecret' => $apiSecret]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function badCredentials(): iterable
    {
        yield 'no key' => ['', self::API_SECRET, 'apiKey is required'];
        yield 'bad key' => ['bad', self::API_SECRET, 'apiKey must start with "npk_"'];
        yield 'no secret' => [self::API_KEY, '', 'apiSecret is required'];
        yield 'bad secret' => [self::API_KEY, 'bad', 'apiSecret must start with "nps_"'];
    }

    public function testReturnsANewClientOnEveryCall(): void
    {
        $config = ['apiKey' => self::API_KEY, 'apiSecret' => self::API_SECRET];

        self::assertNotSame(createNylonMetrics($config), createNylonMetrics($config));
    }

    public function testCarriesGetMetricsAloneAndThePaymentClientDoesNotCarryIt(): void
    {
        $operations = array_values(array_diff(get_class_methods(NylonMetrics::class), ['__construct']));
        self::assertSame(['getMetrics'], $operations);

        $nylonpay = CreateNylonPay::create([
            'apiKey' => 'npk_payments',
            'apiSecret' => 'nps_payments',
            'force' => true,
        ]);
        self::assertNotContains('getMetrics', get_class_methods($nylonpay));
    }

    public function testSendsASignedRequestThatNamesNothingButTheAction(): void
    {
        $this->createClient(self::answerWithMetrics(...))->getMetrics();

        self::assertCount(1, $this->sent);
        ['url' => $url, 'body' => $body, 'headers' => $headers] = $this->sent[0];
        $envelope = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $fingerprint = $envelope['payload']['_fingerprint'];

        self::assertSame(self::BASE_URL, $url);
        self::assertSame([
            'intent' => 'execute',
            'service' => 'sdk',
            'action' => 'sdk-get-metrics',
            'payload' => ['_fingerprint' => $fingerprint],
        ], $envelope);
        self::assertSame(self::API_KEY, $headers['x-nylon-key']);
        self::assertSame(Signature::createSignature([
            'fingerprint' => $fingerprint,
            'nonce' => $headers['x-nylon-nonce'],
            'timestamp' => $headers['x-nylon-timestamp'],
            'payload' => $envelope['payload'],
            'secret' => self::API_SECRET,
        ]), $headers['x-nylon-signature']);
    }

    public function testReturnsTheNumbersExactlyAsTheServerSentThem(): void
    {
        $result = $this->createClient(self::answerWithMetrics(...))->getMetrics();

        self::assertTrue($result->isOk());
        self::assertSame(self::METRICS, $result->value());
    }

    /** @param callable(array<string, string>): Answer $answer */
    #[DataProvider('failures')]
    public function testSendsOneRequestWhateverGoesWrong(callable $answer, string $reason): void
    {
        $result = $this->createClient($answer)->getMetrics();

        self::assertTrue($result->isErr());
        self::assertSame($reason, parseError($result->error())->reason);
        self::assertCount(1, $this->sent);
    }

    /** @return iterable<string, array{callable, string}> */
    public static function failures(): iterable
    {
        yield 'after a 5xx' => [
            static fn (): array => [
                'statusCode' => 500,
                'body' => '{"status":false,"message":"Something went wrong"}',
            ],
            'INTERNAL',
        ];
        yield 'after a dropped connection' => [
            static fn (): array => throw new \RuntimeException('Failed to connect', CURLE_COULDNT_CONNECT),
            'SERVICES_DOWN',
        ];
        yield 'after a timeout' => [
            static fn (): array => throw new \RuntimeException('Operation timed out', CURLE_OPERATION_TIMEDOUT),
            'TIMEOUT',
        ];
    }

    public function testHandsARateLimitAnswerToOnErrorOnceAndReturnsIt(): void
    {
        $message = 'Metrics can be read once every 5 minutes. Try again in about 3 minutes.';
        /** @var list<SdkError> $reported */
        $reported = [];

        $result = $this->createClient(
            static fn (): array => [
                'statusCode' => 400,
                'body' => json_encode([
                    'status' => false,
                    'message' => $message . ' -- error-type: rate_limit',
                    'data' => new \stdClass(),
                ], JSON_THROW_ON_ERROR),
            ],
            static function (SdkError $error) use (&$reported): void {
                $reported[] = $error;
            },
        )->getMetrics();

        self::assertTrue($result->isErr());
        $error = parseError($result->error());
        self::assertSame(['RATE_LIMIT', $message], [$error->reason, $error->message]);
        self::assertCount(1, $reported);
        self::assertSame(['RATE_LIMIT', $message], [$reported[0]->reason, $reported[0]->message]);
        self::assertCount(1, $this->sent);
    }
}

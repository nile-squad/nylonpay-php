<?php

declare(strict_types=1);

namespace NileSquad\NylonPay;

/**
 * Read-only client for balances and totals. Create one with createNylonMetrics().
 *
 * WHY a separate client: a metrics key reads balances and totals and does
 * nothing else, so the code that holds one gets no payment operation to call.
 *
 * Amounts are decimal strings in the wallet's own currency, because a balance
 * can carry decimals that a PHP float would lose. An account status is "active"
 * or "suspended" today; treat any other value as not active.
 *
 * @phpstan-type NylonMetricsConfig array{
 *   apiKey: string,
 *   apiSecret: string,
 *   baseUrl?: string,
 *   timeoutMs?: int,
 *   httpClient?: HttpClient|null,
 *   onError?: callable(SdkError): void|null
 * }
 * @phpstan-type AccountBalance array{
 *   id: string,
 *   name: string,
 *   status: string,
 *   currency: string,
 *   balance: string
 * }
 * @phpstan-type MonthlyLimit array{limit: string, used: string, reached: bool, resetsAt: string}
 * @phpstan-type AverageProcessingTime array{all: int|null, successful: int|null, failed: int|null}
 * @phpstan-type WalletMetrics array{
 *   country: string,
 *   currency: string,
 *   balance: string,
 *   netCollected: string,
 *   netPaidOut: string,
 *   netWithdrawn: string,
 *   feesPaid: string,
 *   averageProcessingTimeMs: AverageProcessingTime,
 *   monthlyLimit: MonthlyLimit|null,
 *   accounts: list<AccountBalance>
 * }
 * @phpstan-type MerchantMetrics array{readAt: string, wallets: list<WalletMetrics>}
 */
final class NylonMetrics
{
    /**
     * The server answers one metrics request every 5 minutes for each business,
     * so a repeat is refused and would hide the first error behind a RATE_LIMIT.
     */
    private const METRICS_RETRIES = 0;

    private readonly Transport $transport;

    /**
     * @param NylonMetricsConfig $config
     *
     * @throws \InvalidArgumentException when a key or its secret is missing or malformed
     */
    public function __construct(array $config)
    {
        CheckCredentials::check($config);

        $this->transport = new Transport([
            'apiKey' => $config['apiKey'],
            'apiSecret' => $config['apiSecret'],
            'baseUrl' => $config['baseUrl'] ?? Config::DEFAULT_BASE_URL,
            'timeoutMs' => $config['timeoutMs'] ?? Config::DEFAULT_TIMEOUT_MS,
            'maxRetries' => self::METRICS_RETRIES,
            'httpClient' => $config['httpClient'] ?? null,
            'onError' => $config['onError'] ?? null,
        ]);
    }

    /**
     * Read every wallet in the business: balances, totals and accounts.
     *
     * Nylon Pay answers once every 5 minutes for each business. A call inside
     * that time fails with the reason RATE_LIMIT, and the message says how long
     * to wait. Each call sends one request.
     *
     * @return Result<MerchantMetrics, string>
     */
    public function getMetrics(): Result
    {
        return $this->transport->send([
            'action' => Config::SDK_ACTIONS['getMetrics'],
            'payload' => [],
        ]);
    }
}

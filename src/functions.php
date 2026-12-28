<?php

declare(strict_types=1);

namespace NileSquad\NylonPay;

/**
 * Public entry points for merchants integrating the PHP SDK.
 *
 * @param array{
 *   apiKey: string,
 *   apiSecret: string,
 *   baseUrl?: string,
 *   timeoutMs?: int,
 *   maxRetries?: int,
 *   maxPollIntervalMs?: int,
 *   maxPollDurationMs?: int|null,
 *   maxPollAttempts?: int|null,
 *   onDelayed?: 'wait'|'return',
 *   force?: bool,
 *   httpClient?: HttpClient|null,
 *   hooks?: array<string, mixed>|null,
 *   onError?: callable(SdkError): void|null
 * } $config
 */
function createNylonPay(array $config): NylonPay
{
    return CreateNylonPay::create($config);
}

/**
 * Create a read-only metrics client. Returns a new client on every call.
 *
 * Make the key under API Settings on your dashboard, with the type
 * "Metrics (read only)".
 *
 * @param array{
 *   apiKey: string,
 *   apiSecret: string,
 *   baseUrl?: string,
 *   timeoutMs?: int,
 *   httpClient?: HttpClient|null,
 *   onError?: callable(SdkError): void|null
 * } $config
 */
function createNylonMetrics(array $config): NylonMetrics
{
    return new NylonMetrics($config);
}

function parseError(string $error): SdkError
{
    return ParseError::parse($error);
}

/**
 * @param array{
 *   payload: string|resource,
 *   signature: string|null,
 *   secret: string,
 *   toleranceSeconds?: int|null
 * } $input
 */
function verifyWebhookSignature(array $input): bool
{
    return VerifyWebhook::verify($input);
}

const DISABLE_FRESHNESS_CHECK = VerifyWebhook::DISABLE_FRESHNESS_CHECK;

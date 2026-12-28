<?php

declare(strict_types=1);

namespace NileSquad\NylonPay;

/**
 * The checks every client runs on its key pair before it sends anything.
 *
 * WHY shared: the payment client and the metrics client take keys that look
 * alike, so one set of checks keeps them from disagreeing about what a
 * well-formed key is. The server decides what a key may do.
 */
final class CheckCredentials
{
    /**
     * @param array{apiKey?: string, apiSecret?: string} $config
     *
     * @throws \InvalidArgumentException when a key or its secret is missing or malformed
     */
    public static function check(array $config): void
    {
        $apiKey = $config['apiKey'] ?? '';
        if ($apiKey === '') {
            throw new \InvalidArgumentException('apiKey is required');
        }

        if (!str_starts_with($apiKey, 'npk_')) {
            throw new \InvalidArgumentException('apiKey must start with "npk_"');
        }

        $apiSecret = $config['apiSecret'] ?? '';
        if ($apiSecret === '') {
            throw new \InvalidArgumentException('apiSecret is required');
        }

        if (!str_starts_with($apiSecret, 'nps_')) {
            throw new \InvalidArgumentException('apiSecret must start with "nps_"');
        }
    }
}

<?php

declare(strict_types=1);

namespace NileSquad\NylonPay\Tests\Unit;

use NileSquad\NylonPay\PubSub;
use PHPUnit\Framework\TestCase;

final class PubSubTest extends TestCase
{
    public function testOnceFiresOnlyOnce(): void
    {
        $pubsub = new PubSub();
        $fired = 0;
        $pubsub->once('done', function () use (&$fired): void {
            $fired++;
        });

        $pubsub->emit('done', null);
        $pubsub->emit('done', null);

        self::assertSame(1, $fired);
        self::assertSame(0, $pubsub->listenerCount('done'));
    }

    public function testOffBeforeTheEventStopsAOnceHandler(): void
    {
        $pubsub = new PubSub();
        $fired = 0;
        $handler = function () use (&$fired): void {
            $fired++;
        };
        $pubsub->once('done', $handler);

        self::assertTrue($pubsub->off('done', $handler));
        $pubsub->emit('done', null);

        self::assertSame(0, $fired);
    }

    public function testOffRemovesOnlyTheHandlerItWasGiven(): void
    {
        $pubsub = new PubSub();
        $kept = 0;
        $removed = 0;
        $pubsub->on('done', function () use (&$kept): void {
            $kept++;
        });
        $second = function () use (&$removed): void {
            $removed++;
        };
        $pubsub->on('done', $second);

        $pubsub->off('done', $second);
        $pubsub->emit('done', null);

        self::assertSame(1, $kept);
        self::assertSame(0, $removed);
    }

    public function testTheFunctionOnReturnsStopsThatHandler(): void
    {
        $pubsub = new PubSub();
        $fired = 0;
        $stop = $pubsub->on('done', function () use (&$fired): void {
            $fired++;
        });

        $stop();
        $pubsub->emit('done', null);

        self::assertSame(0, $fired);
    }
}

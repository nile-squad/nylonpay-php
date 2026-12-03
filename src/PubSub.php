<?php

declare(strict_types=1);

namespace NileSquad\NylonPay;

/**
 * Lightweight pub/sub emitter for payment lifecycle events.
 */
final class PubSub
{
    /**
     * `original` is the handler the caller passed. For a `once` handler it
     * differs from `handler` (the wrapper that removes itself), and `off` must
     * still find it by the handler the caller knows.
     *
     * @var array<string, array<int, array{handler: callable, original: callable}>>
     */
    private array $listeners = [];

    private const MAX_HANDLERS_PER_EVENT = 1000;

    public function on(string $event, callable $handler): callable
    {
        $this->register($event, $handler, $handler);

        return fn (): bool => $this->off($event, $handler);
    }

    public function once(string $event, callable $handler): void
    {
        $wrapper = function (mixed $data) use ($event, $handler, &$wrapper): void {
            $this->remove($event, static fn (array $entry): bool => $entry['handler'] === $wrapper);
            $handler($data);
        };

        $this->register($event, $wrapper, $handler);
    }

    public function off(string $event, callable $handler): bool
    {
        return $this->remove($event, static fn (array $entry): bool => $entry['original'] === $handler);
    }

    public function emit(string $event, mixed $data): void
    {
        if (!isset($this->listeners[$event])) {
            return;
        }

        foreach ($this->listeners[$event] as $entry) {
            $handler = $entry['handler'];
            Result::try(static fn () => $handler($data));
        }
    }

    public function listenerCount(string $event): int
    {
        return count($this->listeners[$event] ?? []);
    }

    private function register(string $event, callable $handler, callable $original): void
    {
        if (count($this->listeners[$event] ?? []) >= self::MAX_HANDLERS_PER_EVENT) {
            return;
        }

        $this->listeners[$event][] = ['handler' => $handler, 'original' => $original];
    }

    /**
     * @param callable(array{handler: callable, original: callable}): bool $matches
     */
    private function remove(string $event, callable $matches): bool
    {
        foreach ($this->listeners[$event] ?? [] as $index => $entry) {
            if ($matches($entry)) {
                unset($this->listeners[$event][$index]);

                return true;
            }
        }

        return false;
    }
}

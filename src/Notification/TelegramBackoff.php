<?php

declare(strict_types=1);

namespace App\Notification;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;

/**
 * The pause after a failed send, shared by all alerts. It is kept in the cache, so it survives a restart of the worker.
 */
final readonly class TelegramBackoff
{
    private const string KEY = 'telegram_backoff';
    private const int FIRST_DELAY_SECONDS = 60;
    private const int MAX_DELAY_SECONDS = 900;

    public function __construct(
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
    ) {
    }

    public function isActive(): bool
    {
        return $this->state()['until'] > $this->clock->now()->getTimestamp();
    }

    /**
     * Keeps the later end when a pause is already running.
     */
    public function start(?int $retryAfter): void
    {
        $state = $this->state();
        $now = $this->clock->now()->getTimestamp();
        ++$state['failures'];
        $delay = $retryAfter ?? min(self::MAX_DELAY_SECONDS, self::FIRST_DELAY_SECONDS * 2 ** min($state['failures'] - 1, 4));

        if ($now + $delay > $state['until']) {
            $state['since'] = $now;
            $state['until'] = $now + $delay;
        }

        $this->save($state);
    }

    /**
     * Forgets the failures, but does not cut short a pause that another send started meanwhile.
     */
    public function reset(): void
    {
        $state = $this->state();
        if ($state['until'] > $this->clock->now()->getTimestamp()) {
            $this->save(['failures' => 0] + $state);
        } else {
            $this->cache->deleteItem(self::KEY);
        }
    }

    /**
     * A pause that starts in the future means that the clock went back: it is moved to start now, with the same length.
     *
     * @return array{since: int, until: int, failures: int}
     */
    private function state(): array
    {
        $item = $this->cache->getItem(self::KEY);
        $state = $item->isHit() ? $item->get() : ['since' => 0, 'until' => 0, 'failures' => 0];
        $now = $this->clock->now()->getTimestamp();

        if ($state['since'] > $now) {
            $state['until'] -= $state['since'] - $now;
            $state['since'] = $now;
            $this->save($state);
        }

        return $state;
    }

    /**
     * @param array{since: int, until: int, failures: int} $state
     */
    private function save(array $state): void
    {
        $this->cache->save($this->cache->getItem(self::KEY)->set($state));
    }
}

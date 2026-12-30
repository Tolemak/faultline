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

    public function start(?int $retryAfter): void
    {
        $failures = $this->state()['failures'] + 1;
        $delay = $retryAfter ?? min(self::MAX_DELAY_SECONDS, self::FIRST_DELAY_SECONDS * 2 ** min($failures - 1, 4));

        $this->cache->save($this->cache->getItem(self::KEY)->set(['until' => $this->clock->now()->getTimestamp() + $delay, 'failures' => $failures]));
    }

    public function reset(): void
    {
        $this->cache->deleteItem(self::KEY);
    }

    /**
     * @return array{until: int, failures: int}
     */
    private function state(): array
    {
        $item = $this->cache->getItem(self::KEY);

        return $item->isHit() ? $item->get() : ['until' => 0, 'failures' => 0];
    }
}

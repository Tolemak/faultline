<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ingest;

use App\Ingest\IngestException;
use App\Ingest\IngestPreflightLimiter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class IngestPreflightLimiterTest extends TestCase
{
    public function testRejectsAnotherPreflightFromTheSameIpAfterTheWindowIsSpent(): void
    {
        $limiter = new IngestPreflightLimiter(new RateLimiterFactory([
            'id' => 'ingest_preflight',
            'policy' => 'sliding_window',
            'limit' => 2,
            'interval' => '1 minute',
        ], new InMemoryStorage()));

        $client = Request::create('/', 'OPTIONS', server: ['REMOTE_ADDR' => '192.0.2.40']);
        $limiter->consume($client);
        $limiter->consume($client);

        try {
            $limiter->consume($client);
            self::fail('The third preflight from the same IP was accepted.');
        } catch (IngestException $e) {
            self::assertSame(429, $e->statusCode);
            self::assertSame('Rate limit exceeded.', $e->getMessage());
            self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', $e->headers['Retry-After']);
            self::assertSame($e->headers['Retry-After'].'::organization', $e->headers['X-Sentry-Rate-Limits']);
        }

        $limiter->consume(Request::create('/', 'OPTIONS', server: ['REMOTE_ADDR' => '192.0.2.41']));
    }
}

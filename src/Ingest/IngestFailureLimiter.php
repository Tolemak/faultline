<?php

declare(strict_types=1);

namespace App\Ingest;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class IngestFailureLimiter
{
    public function __construct(
        #[Target('ingest_failure')]
        private RateLimiterFactoryInterface $ingestFailureLimiter,
    ) {
    }

    public function assertAllowed(Request $request): void
    {
        $limit = $this->ingestFailureLimiter->create($this->key($request))->consume(0);

        if (0 === $limit->getRemainingTokens()) {
            throw IngestException::rateLimited(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
    }

    public function hit(Request $request): void
    {
        $limit = $this->ingestFailureLimiter->create($this->key($request))->consume();

        if (!$limit->isAccepted()) {
            throw IngestException::rateLimited(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
    }

    private function key(Request $request): string
    {
        return 'ip-'.($request->getClientIp() ?? 'unknown');
    }
}

<?php

declare(strict_types=1);

namespace App\Ingest;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class IngestPreflightLimiter
{
    public function __construct(
        #[Target('ingest_preflight')]
        private RateLimiterFactoryInterface $ingestPreflightLimiter,
    ) {
    }

    public function consume(Request $request): void
    {
        $limit = $this->ingestPreflightLimiter->create('ip-'.($request->getClientIp() ?? 'unknown'))->consume();

        if (!$limit->isAccepted()) {
            throw IngestException::rateLimited(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
        }
    }
}

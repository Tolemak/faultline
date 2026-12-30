<?php

declare(strict_types=1);

namespace App\Ingest;

use App\Entity\Project;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class IngestRateLimiter
{
    public function __construct(
        #[Target('ingest')]
        private RateLimiterFactoryInterface $ingestLimiter,
    ) {
    }

    /**
     * A request that needs more tokens than the whole limit, with the ones it has already taken, can never pass: it is invalid, not rate limited.
     */
    public function consume(Project $project, int $tokens = 1, int $alreadyTaken = 0): void
    {
        $projectId = $project->getId() ?? throw new \LogicException('Project is not persisted.');

        try {
            $limit = $this->ingestLimiter->create('project-'.$projectId)->consume($tokens);
        } catch (\InvalidArgumentException) {
            throw IngestException::invalidPayload('Too many events in one request.');
        }

        if ($alreadyTaken + $tokens > $limit->getLimit()) {
            throw IngestException::invalidPayload('Too many events in one request.');
        }

        if (!$limit->isAccepted()) {
            $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());

            throw IngestException::rateLimited($retryAfter);
        }
    }
}

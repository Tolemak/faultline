<?php

declare(strict_types=1);

namespace App\Ingest\Envelope;

final readonly class EnvelopeItem
{
    public function __construct(
        public string $type,
        public string $payload,
    ) {
    }
}

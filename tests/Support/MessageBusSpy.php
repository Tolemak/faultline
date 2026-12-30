<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class MessageBusSpy implements MessageBusInterface
{
    /**
     * @var list<Envelope>
     */
    public array $envelopes = [];

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        return $this->envelopes[] = Envelope::wrap($message, $stamps);
    }

    /**
     * @phpstan-impure
     */
    public function dispatched(): int
    {
        return \count($this->envelopes);
    }
}

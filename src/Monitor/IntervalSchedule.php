<?php

declare(strict_types=1);

namespace App\Monitor;

use App\Enum\IntervalUnit;

final readonly class IntervalSchedule implements Schedule
{
    public const string TYPE = 'interval';

    public function __construct(
        public int $value,
        public IntervalUnit $unit,
    ) {
        if ($value < 1 || $value > $unit->perYear()) {
            throw new \InvalidArgumentException('The interval must be between 1 minute and 1 year.');
        }
    }

    public function nextAfter(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment
            ->setTimezone(new \DateTimeZone('UTC'))
            ->modify(\sprintf('+%d %s', $this->value, $this->unit->value))
            ->setTimezone($moment->getTimezone());
    }

    public function describe(): string
    {
        return \sprintf('every %d %s%s', $this->value, $this->unit->value, 1 === $this->value ? '' : 's');
    }

    public function toArray(): array
    {
        return ['type' => self::TYPE, 'value' => $this->value, 'unit' => $this->unit->value];
    }
}

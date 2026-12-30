<?php

declare(strict_types=1);

namespace App\Ingest;

use App\Entity\Monitor;
use App\Enum\CheckInStatus;
use App\Monitor\CheckIn;
use App\Monitor\MonitorConfig;
use App\Monitor\ScheduleFactory;
use App\Processing\Text;

final readonly class CheckInParser
{
    public function __construct(private JsonDecoder $json)
    {
    }

    public function parse(string $payload): CheckIn
    {
        $data = $this->json->decodeObject($payload);

        $slug = $data['monitor_slug'] ?? null;
        if (!\is_string($slug) || 1 !== preg_match('/^[A-Za-z0-9_-]{1,'.Monitor::SLUG_LENGTH.'}$/D', $slug)) {
            throw IngestException::invalidPayload(\sprintf('The monitor slug must be 1 to %d letters, digits, dashes or underscores.', Monitor::SLUG_LENGTH));
        }

        return new CheckIn(
            EventId::normalize($data['check_in_id'] ?? null) ?? throw IngestException::invalidPayload('The check-in id is missing or invalid.'),
            $slug,
            self::text($data['environment'] ?? null, Monitor::ENVIRONMENT_LENGTH) ?? Monitor::DEFAULT_ENVIRONMENT,
            self::status($data['status'] ?? null),
            self::text($data['release'] ?? null, 200),
            isset($data['monitor_config']) ? self::config($data['monitor_config']) : null,
        );
    }

    private static function status(mixed $value): CheckInStatus
    {
        return match ($value) {
            'in_progress' => CheckInStatus::InProgress,
            'ok' => CheckInStatus::Ok,
            'error' => CheckInStatus::Error,
            default => throw IngestException::invalidPayload('The check-in status must be in_progress, ok or error.'),
        };
    }

    private static function config(mixed $config): MonitorConfig
    {
        if (!\is_array($config) || !\is_array($config['schedule'] ?? null)) {
            throw IngestException::invalidPayload('The monitor schedule is missing.');
        }

        try {
            return new MonitorConfig(
                ScheduleFactory::create(['timezone' => $config['timezone'] ?? null] + $config['schedule']),
                self::minutes($config['checkin_margin'] ?? MonitorConfig::DEFAULT_MARGIN_MINUTES),
                self::minutes($config['max_runtime'] ?? MonitorConfig::DEFAULT_MAX_RUNTIME_MINUTES),
            );
        } catch (\InvalidArgumentException $e) {
            throw IngestException::invalidPayload('Invalid monitor configuration: '.$e->getMessage());
        }
    }

    private static function minutes(mixed $value): int
    {
        return \is_int($value) ? $value : throw new \InvalidArgumentException('The margin and the maximum run time must be whole minutes.');
    }

    private static function text(mixed $value, int $maxLength): ?string
    {
        return Text::of(\is_string($value) ? str_replace("\0", '', $value) : null, $maxLength);
    }
}

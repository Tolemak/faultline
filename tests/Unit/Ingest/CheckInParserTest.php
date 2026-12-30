<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ingest;

use App\Enum\CheckInStatus;
use App\Enum\IntervalUnit;
use App\Ingest\CheckInParser;
use App\Ingest\IngestException;
use App\Ingest\JsonDecoder;
use App\Monitor\CheckIn;
use App\Monitor\CrontabSchedule;
use App\Monitor\IntervalSchedule;
use App\Monitor\MonitorConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckInParserTest extends TestCase
{
    private const array VALID = [
        'check_in_id' => '9ec79c33-ec99-42ab-8353-589fcb2e04dc',
        'monitor_slug' => 'nightly-backup',
        'status' => 'in_progress',
    ];

    public function testReadsACrontabMonitor(): void
    {
        $checkIn = $this->parse(self::VALID + [
            'environment' => 'staging',
            'release' => 'shop@1.0.0',
            'monitor_config' => [
                'schedule' => ['type' => 'crontab', 'value' => ' 0 3 * * * '],
                'checkin_margin' => 5,
                'max_runtime' => 60,
                'timezone' => 'Europe/Warsaw',
                'failure_issue_threshold' => 2,
            ],
        ]);

        self::assertSame('9ec79c33ec9942ab8353589fcb2e04dc', $checkIn->id);
        self::assertSame('nightly-backup', $checkIn->slug);
        self::assertSame('staging', $checkIn->environment);
        self::assertSame('shop@1.0.0', $checkIn->release);
        self::assertSame(CheckInStatus::InProgress, $checkIn->status);
        self::assertEquals(new MonitorConfig(new CrontabSchedule('0 3 * * *', 'Europe/Warsaw'), 5, 60), $checkIn->config);
    }

    public function testReadsAnIntervalMonitorWithDefaults(): void
    {
        $checkIn = $this->parse(['status' => 'ok'] + self::VALID + [
            'environment' => null,
            'monitor_config' => [
                'schedule' => ['type' => 'interval', 'value' => 10, 'unit' => 'minute'],
                'checkin_margin' => null,
                'max_runtime' => null,
                'timezone' => null,
            ],
        ]);

        self::assertSame('production', $checkIn->environment);
        self::assertSame(CheckInStatus::Ok, $checkIn->status);
        self::assertEquals(new MonitorConfig(new IntervalSchedule(10, IntervalUnit::Minute), 1, 30), $checkIn->config);
    }

    public function testTheConfigurationIsOptional(): void
    {
        $checkIn = $this->parse(['status' => 'error'] + self::VALID);

        self::assertNull($checkIn->config);
        self::assertSame(CheckInStatus::Error, $checkIn->status);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidCheckIns(): iterable
    {
        yield 'no id' => [['check_in_id' => null]];
        yield 'no slug' => [['monitor_slug' => null]];
        yield 'slug with a slash' => [['monitor_slug' => 'jobs/backup']];
        yield 'slug with a newline' => [['monitor_slug' => "backup\n"]];
        yield 'long slug' => [['monitor_slug' => str_repeat('a', 101)]];
        yield 'unknown status' => [['status' => 'timeout']];
        yield 'configuration without a schedule' => [['monitor_config' => ['checkin_margin' => 5]]];
        yield 'configuration that is not an object' => [['monitor_config' => 'daily']];

        $crontab = ['type' => 'crontab', 'value' => '0 3 * * *'];
        yield 'unknown schedule type' => [['monitor_config' => ['schedule' => ['type' => 'rrule', 'value' => 'x']]]];
        yield 'broken crontab' => [['monitor_config' => ['schedule' => ['type' => 'crontab', 'value' => '99 * * * *']]]];
        yield 'crontab that is a number' => [['monitor_config' => ['schedule' => ['type' => 'crontab', 'value' => 5]]]];
        yield 'unknown time zone' => [['monitor_config' => ['schedule' => $crontab, 'timezone' => 'Mars/Base']]];
        yield 'interval in seconds' => [['monitor_config' => ['schedule' => ['type' => 'interval', 'value' => 5, 'unit' => 'second']]]];
        yield 'interval of zero' => [['monitor_config' => ['schedule' => ['type' => 'interval', 'value' => 0, 'unit' => 'hour']]]];
        yield 'interval in text' => [['monitor_config' => ['schedule' => ['type' => 'interval', 'value' => '5', 'unit' => 'hour']]]];
        yield 'margin of zero' => [['monitor_config' => ['schedule' => $crontab, 'checkin_margin' => 0]]];
        yield 'margin in text' => [['monitor_config' => ['schedule' => $crontab, 'checkin_margin' => 'long']]];
        yield 'run time over the limit' => [['monitor_config' => ['schedule' => $crontab, 'max_runtime' => 40_321]]];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('invalidCheckIns')]
    public function testRefusesInvalidCheckIns(array $change): void
    {
        $this->expectException(IngestException::class);

        $this->parse($change + self::VALID);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function parse(array $payload): CheckIn
    {
        return (new CheckInParser(new JsonDecoder(64, 1000)))->parse(json_encode($payload, \JSON_THROW_ON_ERROR));
    }
}

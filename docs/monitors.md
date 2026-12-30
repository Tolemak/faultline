[↑ Index](../README.md#docs) · [Polska wersja](monitors.pl.md)

# Cron monitors

A monitor watches a scheduled job through the check-ins of the official Sentry SDK. When the job does not run, runs too long or reports an error, Faultline opens an issue and sends the usual notification.

## Setup

No setting in Faultline is needed. The first check-in creates the monitor, and each later one may change its configuration. An example for PHP:

```php
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;

\Sentry\withMonitor(
    slug: 'nightly-backup',
    callback: fn () => $backup->run(),
    monitorConfig: new MonitorConfig(
        MonitorSchedule::crontab('0 3 * * *'),
        checkinMargin: 5,
        maxRuntime: 60,
        timezone: 'Europe/Warsaw',
    ),
);
```

Keep `messenger:consume async` running: the worker both stores the check-ins and looks for the missing ones. The project page has a **Monitors** link to the list.

## Monitor fields

| Field | Value |
| --- | --- |
| Slug | 1 to 100 letters, digits, `-` or `_`; separate for every project and environment (`production` when the SDK sends none) |
| Schedule | `crontab` with five fields or a nickname such as `@daily`, or `interval` in minutes, hours, days, weeks, months or years, at most one year |
| Time zone | Applies to crontab schedules, UTC by default. An interval counts real time from the last check-in |
| Margin | `checkin_margin`, 1 to 40,320 minutes, 1 by default |
| Maximum run time | `max_runtime`, 1 to 40,320 minutes, 30 by default |

A project holds at most 500 monitors, counting each environment separately. Above that, check-ins of new monitors are dropped with a warning in the worker log and a note on the list, while the known ones work as before. The list shows 25 monitors per page, failing ones first.

A check-in without `monitor_config` keeps the known schedule. The configuration sent last wins, even when several workers handle the check-ins in another order. A monitor that never got a schedule reports only errors and runs over the maximum time. `failure_issue_threshold` and `recovery_threshold` are ignored: the first failure opens the issue and the first good run resolves it.

## When an issue opens

| Failure | Condition |
| --- | --- |
| Missed | No check-in came by the expected time plus the margin |
| Over time | A run did not end within the maximum run time, or ended after it |
| Error | The job sent the status `error` |

A monitor has one issue. Later failures add events to it without another notification. The next check-in with the status `ok` resolves it, unless it is ignored; the late end of a run over its time does not. A failure after that reopens the issue as a regression, within the usual limit of one message per issue per hour.

The worker checks the monitors every minute and waits 30 seconds more, so an issue opens up to about 2 minutes after the margin ends. A check-in that comes after the margin but before that check still opens the issue as missed; with the status `ok` it also resolves it at once.

A run over its time opens no issue when another run succeeded after that time was up.

## Clock changes

Crontab schedules follow local time the way cron daemons do:

- a fixed time that the change skips (`30 2 * * *` in spring) is not expected on that day,
- a fixed time that repeats (`30 2 * * *` in autumn) is expected once, the first time,
- a schedule with `*` in the minute or hour field follows real time, so an hourly job is expected in both repeated hours.

A check-in up to 10 seconds before the scheduled time counts as that run, because server clocks differ.

## Restarts and several workers

- Check-ins wait in the queue while the worker is down. Each check of the monitors goes through the same queue, so it always comes after the check-ins received before it.
- After a break of more than 2 minutes the watch starts again: check-ins expected during the break are not reported, and neither are runs that began before it ended. The server could have been down too, so nobody knows whether they came. The price is that a job really missed during such a break is reported only at its next scheduled time.
- Several workers may run at once. One of them claims each check and a row lock on the monitor lets only one of them open the issue.

## Retention

`faultline:purge` deletes runs older than the project retention, except unfinished ones that the worker may still report as over time. It also deletes a monitor without a check-in for that long when it has been missed for the whole period or has no schedule, once it has no unfinished run. Monitors of rare jobs, for example yearly ones, stay.

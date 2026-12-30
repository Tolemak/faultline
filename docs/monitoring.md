[↑ Index](../README.md#docs) · [Polska wersja](monitoring.pl.md)

# Monitoring

Ingest only queues an event, the worker stores it. When the worker stops, the app shows no new issues, which looks the same as no errors. Two places tell these states apart. Both return only numbers, times and project slugs, never event data.

## `faultline:pipeline:status`

```sh
docker compose -f container/compose.yaml exec -T worker php bin/console faultline:pipeline:status --expect=shop:24
```

Run it in the `worker` container: the heartbeat is a file there, so in `web` the worker always looks stopped.

| Option | Meaning |
| --- | --- |
| `--format=text\|json` | Output format, `text` by default |
| `--max-wait=10` | Minutes the oldest message may wait |
| `--expect=<slug>:<hours>` | Fail when the project received no event or check-in for longer. May be repeated. Without it silence is only shown |

| Exit code | Meaning |
| --- | --- |
| 0 | All is well |
| 1 | Something needs a look, one reason per line (`reasons` in JSON). A database error also ends with a non-zero code, but prints an error instead of the report |
| 2 | Invalid option or unknown project in `--expect` |

Reasons for code 1: the oldest waiting message is over the limit, there are failed messages, the worker has not pinged within 90 seconds, or a project from `--expect` is silent.

JSON fields:

| Field | Meaning |
| --- | --- |
| `ok`, `reasons`, `checkedAt` | Result, list of reasons, time of the check |
| `queue.waiting` | Messages due now, including the one being handled |
| `queue.oldestWaitingSeconds` | How long the oldest of them has been due, `null` when none |
| `queue.delayed` | Retries planned for later. They are not overdue |
| `failed.count`, `failed.newestSeconds` | Messages in the failed queue and the age of the newest |
| `worker.pinged`, `worker.lastPing` | Whether the heartbeat is fresh, and its time |
| `telegram` | Whether the token and chat id are set and well-formed. Nothing is sent |
| `lastPurge` | Always `null`: the purge does not store its time |
| `databaseBytes` | Database size |
| `projects[]` | `slug`, `lastEvent` and `silentSeconds` of the last stored event, the last event or check-in by the time it was received, events over the daily limit included and monitor incidents not; `null` when there is none |

The command reads the queues of the Doctrine transport: messages in `failed` count as failed, messages in any other queue as waiting or planned for later, so the queue name in `MESSENGER_TRANSPORT_DSN` does not matter. With another transport there the waiting messages are not seen.

## Digest

`GET /api/digest` ([setup](../README.md#integrations)) has an additional `pipeline` object. The other fields have not changed, so existing readers can ignore it:

```json
{"pipeline": {"waiting": 2, "oldest_waiting_seconds": 900, "failed": 0}}
```

`oldest_waiting_seconds` is `null` when nothing waits. Delayed retries are not counted. The digest does not include the worker heartbeat, because `web` cannot read it.

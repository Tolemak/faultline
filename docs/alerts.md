# Telegram alerts

[Polski](alerts.pl.md)

A new issue or a regression waits in the database until Telegram confirms its alert. The worker sends it right after the event, and looks for waiting alerts again between messages (an idle worker wakes at least once a minute).

- One message per issue per hour at most. A change within that hour waits for its end.
- Telegram cannot confirm delivery exactly once, so the worker leases an alert for 60 seconds before sending it: when the lease ends with no stored result (the worker was killed), the alert is sent once more, marked "Possible repeat", and given up if that send leaves no result either, because a rare marked repeat is better than a lost alert and worse than an endless stream.
- A request that got no answer after it left (a timeout) keeps the alert waiting, because it looks the same as an outage. The next send is marked "Possible repeat", and there may be more than one while Telegram accepts messages without answering.
- After a failed send all alerts pause for 1, 2, 4, 8 and then 15 minutes, or for as long as Telegram asks with `retry_after` (429). Nothing else in the worker waits for them.
- Several waiting alerts go out as one summary that lists the 15 waiting longest and counts the rest.
- An alert is dropped, with a warning in the log, 3 days after its issue was opened or reopened, or when more than 100 newer alerts wait.
- Resolving or ignoring an issue silences its waiting alert.

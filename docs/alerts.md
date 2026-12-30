# Telegram alerts

[Polski](alerts.pl.md)

A new issue or a regression waits in the database until Telegram confirms its alert. The worker sends it right after the event, and looks for waiting alerts again between messages (an idle worker wakes at least once a minute).

- One message per issue per hour at most. A change within that hour waits for its end.
- Telegram cannot confirm delivery exactly once, so the worker leases an alert for 60 seconds before sending it: when the lease ends with no stored result (the worker was killed), the alert is sent once more, marked "Possible repeat", and given up if that send leaves no result either, because one marked repeat is better than a lost alert, and giving up after it is better than repeats without end.
- A request that got no answer after it left (a timeout) keeps the alert waiting, because it looks the same as an outage. The next send is marked "Possible repeat", and there may be more than one while Telegram accepts messages without answering.
- After a failed send all alerts pause for 1, 2, 4, 8 and then 15 minutes, or for as long as Telegram asks with `retry_after` (429). Nothing else in the worker waits for a pause.
- A send is synchronous: while it runs the worker does nothing else, for at most 10 seconds, or 20 when the short notice below follows.
- When Telegram refuses a message (400), a short notice without any text of the issues goes out instead: it says how many alerts there were and links to Faultline, and they count as sent. When the notice is refused too (for example a wrong chat id), the alerts keep waiting like after any other failure.
- Several waiting alerts go out as one summary that lists up to 15 of those waiting longest, fewer when they would not fit in a Telegram message, and counts the rest.
- An alert is dropped, with a warning in the log, 3 days after its issue was opened or reopened, or when 100 newer alerts wait. An alert being sent or held by the hourly limit is not dropped then.
- An event from before you clicked Resolve does not count as a regression, even when it arrives later. Client clocks can be wrong, so an event that arrives later and is dated at most 5 minutes before Resolve still reopens the issue.
- Resolving or ignoring an issue silences its waiting alert.

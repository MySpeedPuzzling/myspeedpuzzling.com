# Tracing (Sentry): object storage and templates

How requests, commands and messages show up in Sentry's traces. Configuration: `config/packages/sentry.php`
(sampling: `SentryTracesSampler`, 10 % on production). Queries, cache pools and the framework's HTTP client are traced by
the Sentry bundle; the two parts below are ours.

## Object storage: one span per operation (2026-12-15)

Saves of 2-8 seconds had no child span explaining them: the S3 client has an HTTP client of its own, which nothing
traced, and the time went into two 3-second timeouts there. `ObjectStorageTracing` gives every operation a span,
op `object_storage`, description = the operation (`read`, `write_stream`, `exists`, ...).

| Attribute | Values |
|---|---|
| `storage.operation` | `ObjectStorageOperation` |
| `storage.kind` | the first folder of the bucket from a fixed list (`players`, `avatars`, `tmp-uploads`, ...), `root` (puzzle pictures), `other` |
| `storage.outcome` | `ok`, `failed` (the caller got the exception; for `exists`: answered without the storage), `spooled`, `served_from_spool`, `copied_by_rewriting` |
| `storage.error` | short class name of the innermost exception, whenever the storage itself failed - also when the spool then helped |
| `storage.bytes` | size of what was written or read |
| `storage.attempts` | HTTP requests made; 2 for a read or a write = the first one failed (also halfway through the body) and was retried |

- **Where:** in `FailoverS3Adapter` (the only place that knows about the spool), `UploadSpoolProcessor` (`drain_write`,
  `drain_delete` - it bypasses the failover) and `S3OnlineMediaStorage` (the server's own requests for online competition
  media). Attempts are counted below the retries, `ObjectStorageAttemptCounter`.
- **`storage.error` = `ObjectStorageNotAsked`:** no request was made, the web request had already lost 12 s to the storage
  (`ObjectStoragePatience`, `docs/features/photo-uploads/README.md` §4.3).
- **Left out on purpose:** presigned URLs (signed here, no request is made; the browser talks to the storage itself) and
  `listContents()` (a generator: it asks for pages while the caller works, a span would measure the caller).
- **The whole download is inside the span**, for `readStream()` too: AsyncAws reads the body to its end before it returns
  the stream (`ObjectStorageTracingTest` pins it).
- **Never a path, an id, a URL or an exception's message** in a span: keys hold player ids, and pictures in the root of
  the bucket are named after puzzles that may still be secret. A new top folder is `other` until it is added to
  `ObjectStorageTracing::KINDS`.
- **Tracing never changes the operation:** it runs once, outside the tracing's own `try`; results and exceptions pass
  untouched. Not `Sentry\trace()`, which runs the work in a scope of its own and drops the breadcrumbs logged meanwhile.
- `result_image` "photo read" and the other card steps stay: the storage span nests inside and says why the step was slow.

## Templates: bounded (2026-12-15)

The bundle's Twig extension made a span of every partial, block and macro - 89 % of all our spans, most of them
microseconds long. Two limits were hit:

- the SDK keeps the first 1,000 spans of a transaction (fixed in `Transaction::initSpanRecorder()`, no option) and drops
  the rest, **queries included**;
- Sentry refuses a transaction over its size limit (`too_large:transaction`, 7 days to 2026-12-15: 4.1 M spans, 17.6 %).
  Transactions with the full 1,000 spans got through for guests, for signed-in players none above about 970. We send
  290-345 KB for them, below Relay's default limit of 1 MiB, so the limit probably applies after Sentry has added its own
  data to every span. The number of spans is what decides, and 95-99 % of them were templates.

`TemplateTracingTwigExtension` replaces it (`tracing.twig.enabled: false`). A transaction gets `view.render` spans for
each template rendered from PHP and for every template, block or macro inside it that took 5 ms or more (`SLOW_MS`), the
slowest first, 50 at most (`MAX_SPANS`). The transaction itself always carries `twig.render_ms` (time of the templates
rendered from PHP, queries run by them included) and `twig.templates` (how many were rendered).

Measured on a production-like database (spans / size of the transaction we send; 1,000 is the SDK's limit, not what the
page made):

| Page (templates rendered) | Before | After |
|---|---|---|
| Collection, 1,661 puzzles, guest (6,685) | 1,000 / 287 KB | 10 / 28 KB |
| The same, its owner (21,433) | 1,000 / 316 KB | 23 / 57 KB |
| Puzzle detail, popular puzzle, guest (874) | 1,000 / 302 KB | 27 / 49 KB |
| The same, member (1,391) | 1,000 / 345 KB | 44 / 96 KB |
| `PuzzleTimes::showMore` (2,516) | 1,000 / 301 KB | 17 / 46 KB |
| `PuzzleTimes::showAll` (22,283) | 1,000 / 312 KB | 17 / 56 KB |
| `admin_puzzle_change_requests` (5,519) | 1,000 / 318 KB | 18 / 52 KB |

Cost per template, block or macro: 0.6 µs in an unsampled request (3.9 µs before), 1.0 µs in a sampled one (5.6 µs) -
the owner's collection page renders 21,433 templates.

Other ways considered: no Twig tracing at all (loses the render time), dropping spans in `before_send_transaction` (too
late: the SDK's limit has already dropped the queries, and every span was already paid for), a lower limit of spans (not
configurable, and it keeps the first, not the slowest).

Other span types stay well below the limits in normal requests; bulk internal API calls and commands reach 500-600
query spans.

## Looking things up in Sentry

- Storage, by operation and outcome: `span.op:object_storage`, columns `storage.operation`, `storage.outcome`, `count()`,
  `p95(span.duration)`, `max(span.duration)`. Retried: add `storage.attempts:>1`.
- Slow saves the storage is not behind: `transaction:"POST puzzle_add" is_transaction:true span.duration:>1s`, then the
  trace's `object_storage` spans.
- Refused transactions: Stats, category spans, reason `too_large:transaction`.

# Error code on the error pages

A player who hits a server error sees **"Error code: <id>"** under the illustration of the 500 page (and of the generic
error page), with "If you write to us about it, include this code…". The code is the id of the Sentry event the failed
request sent, so a support mail points at the exact issue: paste it into Sentry's search (`id:<code>`) or open
`https://speedpuzzling.sentry.io/issues/?query=<code>`.

## How it works

- `SentryBeforeSend` hands every event, after the scrubbers, to `SentryErrorCode::remember()`. An **error event** (an
  exception, or a warning-or-above log) puts its id on the **main request's** attributes (`_sentry_error_code`); a
  transaction never does. The latest error event of the request wins - the exception that breaks the page is logged
  by Symfony's `ErrorListener` right before the error page renders, and both Sentry Monolog handlers are synchronous
  (top level in `config/packages/prod/monolog.php`).
- The error page renders in a sub-request; `sentry_error_code()` (Twig) reads the main request.
- Nothing is shown when no event was sent: Sentry off (no DSN - dev, tests), an exception in `ignore_exceptions`, a
  sampled-out event. 404/403 pages never show one, the generic error page only for 5xx (a 405 or 429 is no Sentry
  issue - an earlier warning's code would mislead).
- Known gap: the transport can still drop an event after `before_send` - Sentry's rate limit during an error storm
  (the DSN takes 1,000 events an hour), a failed send. The page then shows a code Sentry search does not find.

## Why on the request (FrankenPHP worker mode)

A worker serves many requests in one process. The SDK's own `getLastEventId()` lives in its runtime context, which
the bundle starts and ends per request - but outside a context it falls back to one context of the whole process. The
`Request` object ends with its request, so a code kept there can never be shown to another player; the service keeps
no state of its own. Pinned by `tests/Services/Sentry/SentryErrorCodeTest.php`.

## Sentry 6 options looked at (2026-12-19)

Already in place: releases (`SENTRY_RELEASE` = the commit, set in the Dockerfile; deploys reported), cron monitors
(lily wraps every cron in `sentry-cli monitors run`), profiling (excimer in the base image), one scope per Messenger
message, duplicate suppression (SDK 5 default). Deliberately off: database query parameters, outgoing HTTP bodies,
message payloads, Sentry Logs / Metrics (Loki and Prometheus cover them) - `config/packages/sentry.php`.

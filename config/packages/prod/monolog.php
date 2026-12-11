<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Sentry\Monolog\BreadcrumbHandler;
use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogToSentryIssueHandler;

// Channels whose problems reach Sentry by another route. Sending their log records
// as well would report every problem twice:
// - sentry_sdk: SDK send failures - capturing them would loop ("failed to send"
//   events sent through the failing transport)
// - messenger: worker failures are captured by the bundle's MessengerListener, which
//   also honours `capture_soft_fails: false` - the retry warnings logged here would
//   defeat that
// - php: PHP errors and warnings are captured by the SDK's own error handler
// - object_storage: AsyncAws logs every failed S3 request at error level, then throws.
//   The caller reports what the failure means - a spooled upload, a missing result
//   image, an uncaught exception - so the same problem would land twice, and a
//   failure the caller handles by design would page as an error
// - native_timing: the apps' navigation timing samples - measurements, never a problem; logged at info, and excluded
//   here as well so that a sample can never become an issue
// - ai_export: one line per AI export call (AiExportController) - a count, never a problem; a failed export is logged
//   on the default channel and reaches Sentry from there
$sentryExcludedChannels = ['!sentry_sdk', '!messenger', '!php', '!object_storage', '!native_timing', '!ai_export'];

return App::config([
    'monolog' => [
        'handlers' => [
            'main' => [
                'type' => 'fingers_crossed',
                'action_level' => 'warning',
                'handler' => 'nested',
                'excluded_http_codes' => [404, 405],
                'buffer_size' => 50,
                // internal_api_audit, service_worker, barcode_scanner, photo_upload, native_auth, native_app,
                // native_timing and ai_export have their own handlers below
                'channels' => ['!sentry_sdk', '!internal_api_audit', '!service_worker', '!barcode_scanner', '!photo_upload', '!native_auth', '!native_app', '!native_timing', '!ai_export'],
            ],
            'nested' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'debug',
                'formatter' => 'monolog.formatter.json',
            ],
            // Warning and above become Sentry issues. The two handlers split the work:
            // sentry = log messages, sentry_exceptions = records carrying an exception.
            // Each skips what the other takes - drop either and a whole class of
            // problems silently stops reaching Sentry (as it did 2026-07-12 → 09-18).
            'sentry' => [
                'type' => 'service',
                'id' => LogToSentryIssueHandler::class,
                'channels' => $sentryExcludedChannels,
            ],
            'sentry_exceptions' => [
                'type' => 'service',
                'id' => ExceptionToSentryIssueHandler::class,
                'channels' => $sentryExcludedChannels,
            ],
            'console' => [
                'type' => 'console',
                'process_psr_3_messages' => false,
                'channels' => ['!event', '!doctrine'],
            ],
            'sentry_breadcrumbs' => [
                'type' => 'service',
                'id' => BreadcrumbHandler::class,
                'level' => 'info',
                'channels' => ['!sentry_sdk', '!native_timing', '!ai_export'],
            ],
            // The audit trail of the internal admin API (InternalApiAuditSubscriber): info records,
            // which fingers_crossed above would drop for a request without a warning - written
            // as they come. Info never becomes a Sentry issue, so it needs no exclusion there.
            'internal_api_audit' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'info',
                'channels' => ['internal_api_audit'],
                'formatter' => 'monolog.formatter.json',
            ],
            // Navigations the service worker had to ask for twice
            // (NavigationFetchFailureController): info lines to count in Loki, written
            // as they come. Its warnings (an offline page shown to somebody online)
            // still reach Sentry through the handlers above.
            'service_worker' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'info',
                'channels' => ['service_worker'],
                'formatter' => 'monolog.formatter.json',
            ],
            // Camera scanner sessions and corrected misreads (ScanSessionController,
            // FindPuzzlesByScannedEan): info lines to count in Loki, written as they come
            'barcode_scanner' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'info',
                'channels' => ['barcode_scanner'],
                'formatter' => 'monolog.formatter.json',
            ],
            // Background photo uploads and add/edit-time saves as the browser saw them (PhotoUploadReportController,
            // docs/features/photo-uploads/README.md): info lines to count in Loki, written as they come. Its one
            // warning (object storage refusing a signed upload) still reaches Sentry through the handlers above.
            'photo_upload' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'info',
                'channels' => ['photo_upload'],
                'formatter' => 'monolog.formatter.json',
            ],
            // The apps' social sign-in hand-offs (docs/features/mobile-apps/social-sign-in.md "Counting"): which
            // callback each completion used, fallbacks to the custom scheme, loads of the https callback page (a
            // sign-in that did not reach the app) - info lines to count in Loki, written as they come
            'native_auth' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'info',
                'channels' => ['native_auth'],
                'formatter' => 'monolog.formatter.json',
            ],
            // Pages that did not load in the apps (NativeVisitErrorController) and the apps' JavaScript errors
            // (NativeJsErrorController, docs/features/mobile-apps/native-chrome.md): info lines to count in Loki, written
            // as they come. The channel is not excluded from the Sentry handlers above: a JS error's first report an
            // hour (within a budget of 30 an hour) is a warning and becomes a Sentry issue, grouped by message + file
            // (NativeJsErrorSentryGrouping); the visit-error beacon logs info only
            'native_app' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'info',
                'channels' => ['native_app'],
                'formatter' => 'monolog.formatter.json',
            ],
            // The apps' navigation timing (NativeNavTimingController, docs/features/mobile-apps/native-chrome.md "Navigation
            // timing"): one info line per sample, written as it comes - read as p50/p90 per route × platform × region
            // in Loki. Excluded from fingers_crossed above and from every Sentry handler (issues and breadcrumbs)
            'native_timing' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'info',
                'channels' => ['native_timing'],
                'formatter' => 'monolog.formatter.json',
            ],
            // The AI exports (AiExportController, docs/features/internal-api.md "AI exports"): one info line per
            // export call - export name, rows, ms - written as it comes, counted in Loki (the calls come over a private
            // network, so no access log sees them). Excluded from fingers_crossed above and from every Sentry handler
            'ai_export' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'info',
                'channels' => ['ai_export'],
                'formatter' => 'monolog.formatter.json',
            ],
            // SDK send failures land in stderr logs only
            'sentry_sdk' => [
                'type' => 'stream',
                'path' => 'php://stderr',
                'level' => 'warning',
                'channels' => ['sentry_sdk'],
                'formatter' => 'monolog.formatter.json',
            ],
        ],
    ],
]);

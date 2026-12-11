<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

return App::config([
    'monolog' => [
        // Dedicated channel for Sentry SDK internals (send failures etc.) so they
        // never loop back into Sentry as events — see prod/monolog.php handlers.
        // object_storage: AsyncAws' per-request log of the S3 client and its
        // retries (config/services.php)
        // internal_api_audit: one line per write through the internal admin API
        // (InternalApiAuditSubscriber) - kept apart so production writes it on its own
        // service_worker: navigations the service worker had to ask for twice
        // (NavigationFetchFailureController) - info lines meant to be counted
        // barcode_scanner: one line per camera scanner session (ScanSessionController) and per
        // misread the barcode lookup corrected (FindPuzzlesByScannedEan) - info lines meant to be counted
        // photo_upload: background photo uploads and add/edit-time saves as the browser saw them
        // (PhotoUploadReportController) - info lines meant to be counted
        // native_auth: the apps' social sign-in hand-offs (https vs custom scheme, fallbacks, the https callback page
        // loaded = a sign-in that did not reach the app) - info lines meant to be counted
        // native_app: pages that did not load in the apps (NativeVisitErrorController) and the apps' JavaScript errors
        // (NativeJsErrorController) - info lines meant to be counted; a JS error's first report an hour is a warning
        // native_timing: the apps' navigation timing samples (NativeNavTimingController) - info lines to read p50/p90
        // from in Loki, never a Sentry issue
        // ai_export: one line per AI export call (AiExportController: export, rows, ms) - counted in Loki, never a
        // Sentry issue; a failed export is reported on the default channel
        'channels' => ['sentry_sdk', 'object_storage', 'internal_api_audit', 'service_worker', 'barcode_scanner', 'photo_upload', 'native_auth', 'native_app', 'native_timing', 'ai_export'],
    ],
]);

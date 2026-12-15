<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use SpeedPuzzling\Web\Services\Sentry\GenericObjectSerializer;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

// Auto-discover FormData and Message classes for rich Sentry serialization
$classSerializers = [];
$namespaceDirs = [
    'SpeedPuzzling\\Web\\FormData\\' => __DIR__ . '/../../src/FormData/',
    'SpeedPuzzling\\Web\\Message\\' => __DIR__ . '/../../src/Message/',
];

foreach ($namespaceDirs as $namespace => $dir) {
    foreach (glob($dir . '*.php') ?: [] as $file) {
        $classSerializers[$namespace . basename($file, '.php')] = GenericObjectSerializer::class;
    }
}

return App::config([
    'sentry' => [
        'dsn' => '%env(SENTRY_DSN)%',
        'tracing' => [
            'enabled' => true,
            'console' => [
                'excluded_commands' => [
                    'messenger:consume',
                    'myspeedpuzzling:recalculate-puzzle-intelligence',
                    // One transaction for the whole run collects a span per query across thousands of
                    // players - it OOM-killed the first production backfill (2026-09-30)
                    'myspeedpuzzling:backfill-solving-time-predictions',
                ],
            ],
            'dbal' => [
                // PREPARE spans are noise and inflate transaction envelopes
                'ignore_prepare_spans' => true,
            ],
            // A span per partial, block and macro filled the SDK's 1,000 spans of a transaction and made Sentry refuse
            // the heavy pages as too large; TemplateTracingTwigExtension records the templates that matter instead
            // (docs/features/tracing.md)
            'twig' => [
                'enabled' => false,
            ],
        ],
        'register_error_listener' => false,
        // SDK errors (like HTTP send failures) go to a dedicated channel: visible in
        // stderr logs, but never captured back into Sentry as events
        'logger' => 'monolog.logger.sentry_sdk',
        'messenger' => [
            'enabled' => true,
            // Only report messages that exhausted all retries — retryable failures
            // (e.g. transient SMTP timeouts) recover via the async retry strategy
            'capture_soft_fails' => false,
            // Fresh runtime context (scope, logs, metrics) per consumed message —
            // the consumer is a long-running process, same leak risk as worker mode
            'isolate_context_by_message' => true,
        ],
        'options' => [
            // SENTRY_ENVIRONMENT names the installation (the sandbox sends `sandbox` into the same project,
            // docs/features/sandbox/README.md "Sentry"); without it the kernel environment, `prod` on production
            'environment' => '%env(default:kernel.environment:SENTRY_ENVIRONMENT)%',
            'send_default_pii' => true,
            // Only continue distributed traces whose baggage carries our org id —
            // forged/replayed sentry-trace headers from bots must not join our traces
            'org_id' => 4506172941991936,
            'strict_trace_continuation' => true,
            // Defaults (2s connect / 5s total) are too tight for envelopes carrying
            // profiles — sends happen post-response in kernel.terminate, so this
            // does not affect user-facing latency
            'http_connect_timeout' => 5,
            'http_timeout' => 15,
            'ignore_exceptions' => [
                AccessDeniedException::class,
                NotFoundHttpException::class,
                // Crawlers probing POST-only routes; the Sentry log handlers sit outside
                // fingers_crossed, so its excluded_http_codes no longer filter these
                MethodNotAllowedHttpException::class,
            ],
            'traces_sampler' => 'sentry.traces_sampler',
            // No personal link's token of an online competition in anything sent (OnlineTokenSentryScrubber), and
            // nothing a player typed into their own fields - the request body is attached to every event
            // (OwnFieldsSentryScrubber), and no hand-off token / verifier of the apps' social sign-in
            // (NativeAuthSentryScrubber; all three through SentryBeforeSend)
            'before_send' => 'sentry.before_send',
            'before_send_transaction' => 'sentry.before_send',
            'before_breadcrumb' => 'sentry.before_breadcrumb',
            // Relative to traced requests (traces_sampler decides what is traced)
            'profiles_sample_rate' => '%env(float:SENTRY_PROFILES_SAMPLE_RATE)%',
            'ignore_transactions' => [
                // Symfony profiler/debug toolbar routes
                '*/_wdt*',
                '*/_profiler*',
            ],
            'class_serializers' => $classSerializers,
        ],
    ],
]);

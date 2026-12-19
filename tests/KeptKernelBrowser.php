<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bridge\Monolog\Processor\DebugProcessor;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\CookieJar;
use Symfony\Component\BrowserKit\History;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Every test client keeps its kernel between requests, like a FrankenPHP worker in production: the services are reset
 * between requests (services_resetter, ResetInterface) instead of the container being built again. A reboot cost a
 * container rebuild + a full GC per request (~25-40 ms); a page walk of ~400 requests went 47 s -> 23 s in CI, the
 * whole suite ~10 % (2026-12-12, docs/ci-pipeline.md "Test suite speed"). It also runs the tests the way production
 * serves requests: a service that keeps one request's state into the next fails here as it would leak there.
 * A test that changes the environment between requests boots the kernel again (OverridesFeatureFlagEnv does).
 */
final class KeptKernelBrowser extends KernelBrowser
{
    /**
     * @param array<string, mixed> $server
     */
    public function __construct(
        KernelInterface $kernel,
        array $server = [],
        null|History $history = null,
        null|CookieJar $cookieJar = null,
        private readonly null|DebugProcessor $debugLogs = null,
    ) {
        parent::__construct($kernel, $server, $history, $cookieJar);
        $this->disableReboot();
    }

    /**
     * An error page lists the log records of its own request only, as in production. The debug logger (a debug kernel
     * only) also holds what a test's setup logged outside any request (handlers dispatched before the request, their
     * queries with the parameters), and Symfony 8.2's debug error page prints every record's whole context - a canary
     * asserting that a 404 never names a secret would read the secret from the setup's INSERT.
     */
    protected function doRequest(object $request): Response
    {
        $this->debugLogs?->clear();

        return parent::doRequest($request);
    }
}

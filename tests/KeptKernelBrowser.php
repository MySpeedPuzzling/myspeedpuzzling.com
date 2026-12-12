<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\CookieJar;
use Symfony\Component\BrowserKit\History;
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
    public function __construct(KernelInterface $kernel, array $server = [], null|History $history = null, null|CookieJar $cookieJar = null)
    {
        parent::__construct($kernel, $server, $history, $cookieJar);
        $this->disableReboot();
    }
}

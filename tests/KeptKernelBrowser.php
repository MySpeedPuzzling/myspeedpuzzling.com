<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\CookieJar;
use Symfony\Component\BrowserKit\History;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * EXPERIMENT: every test client keeps its kernel between requests, like a FrankenPHP worker in production - the
 * services are reset between requests (services_resetter) instead of the whole container being built again.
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

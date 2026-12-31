<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Value\RememberedFiltersCookie;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A page the browser loads itself - a typed address, a reload, a pull to refresh - with the cookie of "Remember my filters" as
 * assets/remembered_cookie.js writes it
 */
trait LoadsAsTheBrowser
{
    /**
     * @param array<string, mixed> $entry
     * @param bool $again the page was open when the browser asked
     */
    private function loadedByTheBrowser(KernelBrowser $client, string $url, string $list, array $entry, bool $again = false): Crawler
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $cookie = new Cookie(RememberedFiltersCookie::PREFIX . str_replace('-', '_', $list), rawurlencode(json_encode(['again' => $again] + $entry, JSON_THROW_ON_ERROR)), path: $path, encodedValue: true);
        $client->getCookieJar()->set($cookie);
        $page = $client->request('GET', $url, server: ['HTTP_SEC_FETCH_MODE' => 'navigate']);
        $client->getCookieJar()->expire($cookie->getName(), $path);

        return $page;
    }
}

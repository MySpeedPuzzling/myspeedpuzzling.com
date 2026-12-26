<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\EventSubscriber\SandboxNoIndexSubscriber;
use SpeedPuzzling\Web\Services\Sandbox\SandboxGate;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The sandbox's welcome page (docs/features/sandbox/README.md "Search engines"): every page answers it with 401 until
 * "Enter" - a POST no crawler makes - and what machines call stays open. Off - production - none of it.
 */
final class SandboxGateTest extends WebTestCase
{
    protected function tearDown(): void
    {
        unset($_ENV['SANDBOX'], $_SERVER['SANDBOX']);
        parent::tearDown();
    }

    public function testEveryPageShowsTheWelcomePageUntilEntered(): void
    {
        $client = self::sandboxClient();

        $crawler = $client->request('GET', '/en/for-developers?tab=api');

        self::assertResponseStatusCodeSame(401);
        self::assertSame(SandboxNoIndexSubscriber::HEADER_VALUE, $client->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertCount(1, $crawler->filter('[data-testid="sandbox-gate"]'));
        self::assertCount(1, $crawler->filter('meta[name="robots"][content="noindex, nofollow, noarchive"]'));
        self::assertSame('/en/for-developers?tab=api', $crawler->filter('input[name="return"]')->attr('value'));
        self::assertSame('en', $crawler->filter('html')->attr('lang'));
    }

    public function testEnteringRemembersItAndContinuesToThePageAskedFor(): void
    {
        $client = self::sandboxClient();
        $crawler = $client->request('GET', '/de/fuer-entwickler');
        self::assertSame('de', $crawler->filter('html')->attr('lang'));

        $client->submit($crawler->filter('form')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/de/fuer-entwickler');
        $cookie = $client->getCookieJar()->get(SandboxGate::COOKIE, '/', 'sandbox.myspeedpuzzling.com');
        self::assertNotNull($cookie);
        self::assertTrue($cookie->isHttpOnly());
        self::assertTrue($cookie->isSecure());

        $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="sandbox-banner"]');
    }

    public function testEnteringNeverRedirectsOffTheSite(): void
    {
        $client = self::sandboxClient();

        $client->request('POST', '/sandbox/enter', ['return' => '//evil.example/']);

        self::assertResponseRedirects('/');
    }

    public function testUnknownUrlsShowTheWelcomePageToo(): void
    {
        $client = self::sandboxClient();

        $client->request('GET', '/en/no-such-page-at-all');

        self::assertResponseStatusCodeSame(401);
        self::assertSelectorExists('[data-testid="sandbox-gate"]');
    }

    public function testWhatMachinesCallStaysOpen(): void
    {
        $client = self::sandboxClient();

        $client->request('GET', '/api/v1/me');

        // The API's own answer (no token), not the welcome page
        self::assertResponseStatusCodeSame(401);
        self::assertSelectorNotExists('[data-testid="sandbox-gate"]');
        self::assertSame('Bearer', $client->getResponse()->headers->get('WWW-Authenticate'));

        $client->request('GET', '/-/health-check/liveness');

        self::assertResponseIsSuccessful();

        // The analytics studio's JSON, fetched without cookies - its own answer (an unknown round), not the welcome page
        $client->request('GET', '/analytics-studio/018d0000-0000-0000-0000-00000000ffff/state');

        self::assertResponseStatusCodeSame(404);
        self::assertSelectorNotExists('[data-testid="sandbox-gate"]');

        // A display (OBS / hall screen) and its cookie-less JSON - their own answers (an unknown token), not the welcome page
        foreach (['/display/UnknownToken1234567890', '/display/UnknownToken1234567890/state', '/display/UnknownToken1234567890/design'] as $path) {
            $client->request('GET', $path);

            self::assertResponseStatusCodeSame(404, $path);
            self::assertSelectorNotExists('[data-testid="sandbox-gate"]');
        }

        // ...and the extra time's "N still going" it asks for, also without cookies - a number only
        $client->request('GET', '/round-stopwatch-still-going/018d0000-0000-0000-0000-00000000ffff');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="sandbox-gate"]');
        self::assertFalse(SandboxGate::isOpenPath('/round-stopwatch-still-going/018d0000-0000-0000-0000-00000000ffff/other'));
        self::assertFalse(SandboxGate::isOpenPath('/en/round-stopwatch/018d0000-0000-0000-0000-00000000ffff'));

        self::assertFalse(SandboxGate::isOpenPath('/display/UnknownToken1234567890/other'));
        self::assertFalse(SandboxGate::isOpenPath('/en/display-editor/018d0000-0000-0000-0000-00000000ffff'));

        // Its pages stay behind the gate (the Czech round redirect included)
        self::assertFalse(SandboxGate::isOpenPath('/analytics-studio/018d0000-0000-0000-0000-00000000ffff'));
        self::assertFalse(SandboxGate::isOpenPath('/en/events/x/analytics-studio/y'));

        // The apps' association files: Apple's CDN and Google's verifier send no cookie (sandbox TestFlight builds)
        foreach (['/.well-known/apple-app-site-association', '/.well-known/assetlinks.json'] as $path) {
            $client->request('GET', $path);

            self::assertResponseIsSuccessful($path);
            self::assertSame('application/json', $client->getResponse()->headers->get('Content-Type'), $path);
            self::assertSelectorNotExists('[data-testid="sandbox-gate"]');
        }

        self::assertFalse(SandboxGate::isOpenPath('/.well-known/other.json'));

        // The stores' billing notifications: Apple and Google POST without any cookie - their own answer (a body that is
        // not theirs: 400 / 401), never the welcome page
        $client->request('POST', '/webhooks/app-store', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(400);
        self::assertSelectorNotExists('[data-testid="sandbox-gate"]');

        $client->request('POST', '/webhooks/google-play', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(401);
        self::assertSelectorNotExists('[data-testid="sandbox-gate"]');

        self::assertFalse(SandboxGate::isOpenPath('/webhooks/other'));
    }

    public function testProductionHasNoWelcomePage(): void
    {
        $client = self::createClient([], ['HTTP_HOST' => 'myspeedpuzzling.com', 'HTTPS' => 'on']);

        $client->request('GET', '/en/for-developers');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="sandbox-gate"]');

        $client->request('POST', '/sandbox/enter');

        self::assertResponseStatusCodeSame(404);
    }

    private static function sandboxClient(): KernelBrowser
    {
        $_ENV['SANDBOX'] = $_SERVER['SANDBOX'] = '1';

        return self::createClient([], ['HTTP_HOST' => 'sandbox.myspeedpuzzling.com', 'HTTPS' => 'on']);
    }
}

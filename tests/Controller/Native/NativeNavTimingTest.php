<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The apps' navigation timing beacon (NativeNavTimingController, docs/features/mobile-apps/native-chrome.md "Navigation
 * timing").
 */
final class NativeNavTimingTest extends WebTestCase
{
    private const string PUZZLE_PATH = '/en/puzzle/018d0002-0000-0000-0000-000000000001';

    public function testEverySampleIsOneInfoLineWithLabelsOnly(): void
    {
        $browser = self::createClient();
        $handler = $this->captureLogs($browser);

        $this->report($browser, NativeChromeTest::ios('auth-state'), [
            ['kind' => 'visit', 'action' => 'advance', 'source' => 'tap', 'path' => self::PUZZLE_PATH, 'tap' => 12.4, 'fetch' => 180, 'render' => 40, 'preview' => null, 'total' => 240, 'hidden' => 35],
            ['kind' => 'cold', 'type' => 'navigate', 'path' => '/en/hub', 'response' => 210.6, 'dom' => 640.2, 'fcp' => 702.9, 'hidden' => 0],
        ]);

        $records = $this->records($handler);
        self::assertCount(2, $records);
        [$visit, $cold] = $records;

        self::assertSame(Level::Info, $visit->level);
        self::assertSame('native_timing', $visit->channel);
        self::assertSame([
            'kind' => 'visit',
            'action' => 'advance',
            'source' => 'tap',
            'navigation_type' => null,
            'route' => 'puzzle_detail',
            'platform' => 'ios',
            'app_version' => '1.1.0',
            'app_build' => null,
            'region' => 'unknown',
            'tap_ms' => 12,
            'fetch_ms' => 180,
            'render_ms' => 40,
            'total_ms' => 240,
            'hidden_ms' => 35,
        ], $visit->context, 'A guest: no region; what was not measured is left out');

        self::assertSame([
            'kind' => 'cold',
            'action' => null,
            'source' => null,
            'navigation_type' => 'navigate',
            'route' => 'hub',
            'platform' => 'ios',
            'app_version' => '1.1.0',
            'app_build' => null,
            'region' => 'unknown',
            'response_ms' => 211,
            'dom_ms' => 640,
            'fcp_ms' => 703,
            'hidden_ms' => 0,
        ], $cold->context);

        $logged = (string) json_encode(array_map(static fn (LogRecord $record): array => [$record->message, $record->context, $record->extra], $records));
        self::assertStringNotContainsString('018d0002', $logged, 'The path is never kept - the route name only');
        self::assertStringNotContainsString('/en/', $logged);
    }

    public function testASignedInPlayerIsCountedByTheContinentOfTheirProfile(): void
    {
        $browser = self::createClient();
        $handler = $this->captureLogs($browser);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $this->report($browser, NativeChromeTest::android(), [
            ['kind' => 'visit', 'action' => 'restore', 'path' => '/en/hub', 'fetch' => 300, 'render' => 50, 'total' => 360],
        ]);

        $records = $this->records($handler);
        self::assertCount(1, $records);
        self::assertSame('north_america', $records[0]->context['region']);
        self::assertSame('android', $records[0]->context['platform']);
        self::assertSame('other', $records[0]->context['source'], 'No source sent: neither a tap nor a form');

        $logged = (string) json_encode([$records[0]->context, $records[0]->extra]);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $logged, 'Never the player');
        self::assertStringNotContainsString('127.0.0.1', $logged, 'Never the IP');
    }

    public function testNobodyElseCanPostToIt(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/native/nav-timing', server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB], content: '{"samples":[]}');
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/native/nav-timing', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios()]);
        self::assertResponseStatusCodeSame(405);
    }

    public function testGarbageIsIgnored(): void
    {
        $browser = self::createClient();
        $handler = $this->captureLogs($browser);

        $browser->request('POST', '/native/nav-timing', server: ['HTTP_USER_AGENT' => NativeChromeTest::android()], content: str_repeat('x', 10000));
        self::assertResponseStatusCodeSame(204);
        $browser->request('POST', '/native/nav-timing', server: ['HTTP_USER_AGENT' => NativeChromeTest::android()], content: '{"samples":{"a":1}}');
        self::assertResponseStatusCodeSame(204);

        $this->report($browser, NativeChromeTest::android(), [
            ['kind' => 'console', 'total' => 100],
            ['kind' => 'visit', 'action' => 'jump', 'total' => 100],
            ['kind' => 'visit', 'action' => 'advance', 'total' => 3600000],
            ['kind' => 'visit', 'action' => 'advance', 'total' => -5],
            ['kind' => 'visit', 'action' => 'advance', 'total' => '100'],
            ['kind' => 'visit', 'action' => 'advance', 'fetch' => 900, 'render' => 50, 'total' => 400],
            ['kind' => 'cold', 'response' => null],
            'not a sample',
        ]);

        self::assertSame([], $this->records($handler));
    }

    public function testAtMostTenSamplesOfAReportAreKept(): void
    {
        $browser = self::createClient();
        $handler = $this->captureLogs($browser);

        $this->report($browser, NativeChromeTest::ios(), array_fill(0, 15, ['kind' => 'visit', 'action' => 'advance', 'path' => '/nowhere-at-all', 'total' => 100]));

        $records = $this->records($handler);
        self::assertCount(10, $records);
        self::assertSame('unknown', $records[0]->context['route'], 'No page of ours');
    }

    public function testTheRateLimitDropsReportsQuietly(): void
    {
        $browser = self::createClient();
        $handler = $this->captureLogs($browser);

        // A key of its own: the limiter's storage outlives tests and runs
        $ip = sprintf('198.18.%d.%d', random_int(0, 255), random_int(1, 254));
        self::getContainer()->get('limiter.native_nav_timing_ip')->create($ip)->consume(100000);

        $browser->request('POST', '/native/nav-timing', server: [
            'HTTP_USER_AGENT' => NativeChromeTest::ios(),
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => $ip,
        ], content: (string) json_encode(['samples' => [['kind' => 'visit', 'action' => 'advance', 'path' => '/en/hub', 'total' => 100]]]));

        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->records($handler));
    }

    /**
     * The script is rendered only in the apps, at the end of the body (the web's output stays byte-identical)
     */
    public function testTheScriptIsOnlyInTheApps(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios()]);
        self::assertResponseIsSuccessful();
        $app = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('mspNavTiming', $app);
        self::assertStringContainsString('"\/native\/nav-timing"', $app);

        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('mspNavTiming', (string) $browser->getResponse()->getContent());
    }

    /**
     * @param list<mixed> $samples
     */
    private function report(KernelBrowser $browser, string $userAgent, array $samples): void
    {
        $browser->request('POST', '/native/nav-timing', server: [
            'HTTP_USER_AGENT' => $userAgent,
            'CONTENT_TYPE' => 'application/json',
        ], content: (string) json_encode(['samples' => $samples]));

        self::assertResponseStatusCodeSame(204);
    }

    private function captureLogs(KernelBrowser $browser): TestHandler
    {
        $browser->disableReboot();
        $handler = new TestHandler();
        $logger = self::getContainer()->get('monolog.logger.native_timing');
        $logger->pushHandler($handler);

        return $handler;
    }

    /**
     * @return list<LogRecord>
     */
    private function records(TestHandler $handler): array
    {
        return array_values(array_filter(
            $handler->getRecords(),
            static fn (LogRecord $record): bool => $record->message === 'App navigation timing',
        ));
    }
}

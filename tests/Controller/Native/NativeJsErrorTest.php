<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The apps' JavaScript error beacon (NativeJsErrorController, docs/features/mobile-apps/native-chrome.md "JS error
 * beacon", architecture review R3-3).
 */
final class NativeJsErrorTest extends WebTestCase
{
    public function testTheFirstReportOfAnErrorIsAWarningAndTheNextOnesInfo(): void
    {
        $browser = self::createClient();
        $handler = $this->captureLogs($browser);
        // Unique per run: the per-error limiter outlives the test
        $name = self::uniqueWord();

        $this->report($browser, NativeChromeTest::ios('auth-state'), [
            'kind' => 'error',
            'message' => "Uncaught TypeError: {$name} is not a function at https://myspeedpuzzling.com/en/x?token=secret#y",
            'file' => 'https://myspeedpuzzling.com/build/app.0123abcd.js?v=1',
            'line' => 12,
            'column' => 34,
            'path' => '/en/faq?return=/secret',
        ]);
        $this->report($browser, NativeChromeTest::android(), [
            'kind' => 'error',
            'message' => "Uncaught TypeError: {$name} is not a function at https://myspeedpuzzling.com/en/x?token=other",
            'file' => 'https://myspeedpuzzling.com/build/app.4567cdef.js',
            'line' => 99,
            'column' => 1,
            'path' => '/en/faq',
        ]);

        $records = $this->records($handler);
        self::assertCount(2, $records);
        [$first, $second] = $records;

        self::assertSame(Level::Warning, $first->level, 'The first report of an error becomes a Sentry issue');
        self::assertSame(Level::Info, $second->level, 'The same error again (another deploy, line, platform) is counted in Loki only');
        self::assertSame("Uncaught TypeError: {$name} is not a function at https://myspeedpuzzling.com/en/x", $first->context['error_message']);
        self::assertSame('app.0123abcd.js', $first->context['file']);
        self::assertSame(12, $first->context['line']);
        self::assertSame(34, $first->context['column']);
        self::assertSame('faq', $first->context['route']);
        self::assertSame('ios', $first->context['platform']);
        self::assertSame('1.1.0', $first->context['app_version']);
        self::assertSame(['native-js-error', $first->context['error_message'], 'app.js'], $first->context['fingerprint']);
        self::assertSame($first->context['fingerprint'], $second->context['fingerprint']);
        self::assertSame('android', $second->context['platform']);

        $logged = (string) json_encode(array_map(static fn (LogRecord $record): array => [$record->message, $record->context], $records));
        self::assertStringNotContainsString('secret', $logged);
        self::assertStringNotContainsString('token', $logged);
        self::assertStringNotContainsString('/en/faq', $logged, 'The path is never kept - the route name only');
    }

    public function testTheNetworkOfThePhoneIsNobodysTask(): void
    {
        $browser = self::createClient();
        $handler = $this->captureLogs($browser);

        $this->report($browser, NativeChromeTest::ios(), ['kind' => 'unhandledrejection', 'message' => 'TypeError: Load failed', 'path' => '/en/hub']);

        $records = $this->records($handler);
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertSame('', $records[0]->context['file']);
    }

    /**
     * A lazy chunk that did not load (Google Play's pre-launch robot leaving pages mid-load - WEB-HJ/HK/HM): counted in
     * Loki, never a Sentry issue - also the first one, and it takes nothing of the hourly budget
     */
    public function testAChunkThatDidNotLoadIsCountedOnly(): void
    {
        $browser = self::createClient();
        $handler = $this->captureLogs($browser);
        $chunk = random_int(1000, 9999);

        $this->report($browser, NativeChromeTest::android(), [
            'kind' => 'unhandledrejection',
            'message' => "ChunkLoadError: Loading chunk {$chunk} failed.\n(error: https://myspeedpuzzling.com/build/{$chunk}.7d864b41.js)",
            'file' => 'https://myspeedpuzzling.com/build/runtime.43465583.js',
            'line' => 1,
            'column' => 6236,
            'path' => '/en/welcome',
        ]);

        $records = $this->records($handler);
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertSame('ChunkLoadError: Loading chunk <n> failed. (error: https://myspeedpuzzling.com/build/<n>.js)', $records[0]->context['error_message']);
        self::assertSame(['native-js-error', $records[0]->context['error_message'], 'runtime.js'], $records[0]->context['fingerprint']);
    }

    public function testNobodyElseCanPostToIt(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/native/js-error', server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB], content: '{}');
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/native/js-error', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios()]);
        self::assertResponseStatusCodeSame(405);
    }

    public function testGarbageIsIgnored(): void
    {
        $browser = self::createClient();
        $handler = $this->captureLogs($browser);

        $browser->request('POST', '/native/js-error', server: ['HTTP_USER_AGENT' => NativeChromeTest::android()], content: str_repeat('x', 10000));
        self::assertResponseStatusCodeSame(204);
        $this->report($browser, NativeChromeTest::android(), ['kind' => 'console', 'message' => 'not a kind we take']);
        $this->report($browser, NativeChromeTest::android(), ['kind' => 'error', 'message' => '   ']);

        self::assertSame([], $this->records($handler));
    }

    /**
     * The listener is rendered only in the apps, at the end of the body (the web's output stays byte-identical)
     */
    public function testTheListenerIsOnlyInTheApps(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios()]);
        self::assertResponseIsSuccessful();
        $app = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('mspJsErrorBeacon', $app);
        self::assertStringContainsString('"\/native\/js-error"', $app);

        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('mspJsErrorBeacon', (string) $browser->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function report(KernelBrowser $browser, string $userAgent, array $payload): void
    {
        $browser->request('POST', '/native/js-error', server: [
            'HTTP_USER_AGENT' => $userAgent,
            'CONTENT_TYPE' => 'application/json',
        ], content: (string) json_encode($payload));

        self::assertResponseStatusCodeSame(204);
    }

    private function captureLogs(KernelBrowser $browser): TestHandler
    {
        $browser->disableReboot();
        $handler = new TestHandler();
        $logger = self::getContainer()->get('monolog.logger.native_app');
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
            static fn (LogRecord $record): bool => str_starts_with($record->message, 'JavaScript error in the app'),
        ));
    }

    private static function uniqueWord(): string
    {
        $letters = '';

        for ($i = 0; $i < 12; $i++) {
            $letters .= chr(random_int(97, 122));
        }

        return $letters;
    }
}

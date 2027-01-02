<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The apps' visit-error beacon (NativeVisitErrorController, docs/features/mobile-apps/native-chrome.md WP12).
 */
final class NativeVisitErrorTest extends WebTestCase
{
    public function testAnAppReportsAPageThatDidNotLoad(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/native/visit-error', server: [
            'HTTP_USER_AGENT' => NativeChromeTest::ios('auth-state'),
            'CONTENT_TYPE' => 'application/json',
        ], content: (string) json_encode(['url' => 'http://localhost/en/puzzle?return=/x', 'kind' => 'server', 'status' => 500]));

        self::assertResponseStatusCodeSame(204);
    }

    /**
     * What the page itself reports (assets/native_visit_limit.js): a server that was there but slow is counted apart from no
     * answer at all
     */
    public function testASlowServerIsCountedApartFromNoAnswer(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $handler = new TestHandler();
        $logger = self::getContainer()->get('monolog.logger.native_app');
        $logger->pushHandler($handler);

        foreach (['slow_server', 'no_answer', 'made_up'] as $kind) {
            $browser->request('POST', '/native/visit-error', server: [
                'HTTP_USER_AGENT' => NativeChromeTest::android(),
                'CONTENT_TYPE' => 'application/json',
            ], content: (string) json_encode(['url' => 'http://localhost/en/puzzle', 'kind' => $kind]));
        }

        self::assertSame(['slow_server', 'no_answer'], array_map(static fn (LogRecord $record): mixed => $record->context['kind'] ?? null, $handler->getRecords()));
    }

    public function testNobodyElseCanPostToIt(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/native/visit-error', server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB], content: '{}');
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/native/visit-error', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios()]);
        self::assertResponseStatusCodeSame(405);
    }

    public function testGarbageIsIgnored(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/native/visit-error', server: ['HTTP_USER_AGENT' => NativeChromeTest::android()], content: str_repeat('x', 10000));

        self::assertResponseStatusCodeSame(204);
    }
}

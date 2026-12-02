<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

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

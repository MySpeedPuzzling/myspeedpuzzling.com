<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\EventSubscriber\SignedOutMarkSubscriber;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\Process;

/**
 * Back after a sign-out never shows the signed-in page the browser kept: the sign-out leaves its time in the browser, a
 * signed-in page made before it asks the server again (templates/_signed_out_check.html.twig).
 */
final class SignedOutBackTest extends WebTestCase
{
    private const string SCRIPT = 'msp_signed_out=';

    private const string APP = 'Mozilla/5.0 (iPhone) MySpeedPuzzlingApp/1.3 Hotwire Native iOS; Turbo Native iOS';

    public function testTheSignOutLeavesItsTimeAndOnlySignedInPagesLookAtIt(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/faq');
        self::assertStringNotContainsString(self::SCRIPT, (string) $browser->getResponse()->getContent());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/faq');
        self::assertStringContainsString(self::SCRIPT, (string) $browser->getResponse()->getContent());
        $madeAt = (int) $browser->getCrawler()->filter('meta[name="msp-rendered-at"]')->attr('content');
        self::assertGreaterThan(0, $madeAt);

        $browser->request('GET', '/logout');
        $mark = $browser->getCookieJar()->get(SignedOutMarkSubscriber::COOKIE_NAME);
        self::assertNotNull($mark);
        self::assertFalse($mark->isHttpOnly());
        // Both by the same clock: the page made before is older than the mark
        self::assertGreaterThanOrEqual($madeAt, (int) $mark->getValue());
        self::assertLessThan($madeAt + 3600, (int) $mark->getValue());
    }

    public function testTheAppsHaveNeither(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => self::APP]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/faq');
        self::assertStringNotContainsString(self::SCRIPT, (string) $browser->getResponse()->getContent());

        $browser->request('GET', '/logout');
        self::assertNull($browser->getCookieJar()->get(SignedOutMarkSubscriber::COOKIE_NAME));
    }

    /**
     * @param array{cookie?: string, type?: string, state?: string, persisted?: bool} $page
     */
    #[DataProvider('providePages')]
    public function testWhichPagesAskTheServerAgain(array $page, bool $asks): void
    {
        self::bootKernel();
        $html = self::getContainer()->get('twig')->render('_signed_out_check.html.twig');
        self::assertSame(1, preg_match('~<script>(.*)</script>~s', $html, $script));

        // The page was made at second 1000
        $harness = <<<'JS'
            const page = JSON.parse(process.argv[1]);
            let reloads = 0;
            const listeners = {};
            const root = { style: {} };
            globalThis.window = { performance, addEventListener: (name, listener) => { listeners[name] = listener; }, location: { reload: () => { reloads++; } } };
            globalThis.document = { cookie: page.cookie ?? '', readyState: page.state ?? 'loading', documentElement: root, querySelector: () => ({ content: '1000' }) };
            Object.defineProperty(globalThis, 'performance', { value: { getEntriesByType: () => [{ type: page.type ?? 'back_forward' }] } });
            window.performance = performance;
            JS;
        $process = new Process(['node', '-e', $harness . $script[1] . <<<'JS'

            const loading = reloads;
            listeners.pageshow({ persisted: page.persisted ?? false });
            process.stdout.write(JSON.stringify([loading, reloads, root.style.visibility ?? '']));
            JS, json_encode($page, JSON_THROW_ON_ERROR)]);
        $process->mustRun();

        $persisted = $page['persisted'] ?? false;
        self::assertSame(
            json_encode($asks ? [$persisted ? 0 : 1, 1, 'hidden'] : [0, 0, ''], JSON_THROW_ON_ERROR),
            $process->getOutput(),
        );
    }

    /**
     * @return iterable<string, array{array{cookie?: string, type?: string, state?: string, persisted?: bool}, bool}>
     */
    public static function providePages(): iterable
    {
        yield 'nobody signed out' => [[], false];
        yield 'signed out after it, from the cache' => [['cookie' => 'a=1; msp_signed_out=1500'], true];
        yield 'in the same second' => [['cookie' => 'msp_signed_out=1000'], true];
        yield 'signed out before it' => [['cookie' => 'msp_signed_out=999; b=2'], false];
        yield 'another cookie with a longer name' => [['cookie' => 'x_msp_signed_out=1500'], false];
        yield 'already loaded again: never a loop' => [['cookie' => 'msp_signed_out=1500', 'type' => 'reload'], false];
        yield 'run by Turbo in a page that is there' => [['cookie' => 'msp_signed_out=1500', 'state' => 'complete'], false];
        yield 'brought back whole' => [['cookie' => 'msp_signed_out=1500', 'state' => 'complete', 'persisted' => true], true];
        yield 'brought back whole, nobody signed out' => [['state' => 'complete', 'persisted' => true], false];
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The address of a shared stopwatch's QR code, and what somebody else sees of the stopwatch (docs/features/stopwatch.md "The join address")
 */
final class JoinStopwatchControllerTest extends WebTestCase
{
    use OneThingPageAssertions;
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;

    private const string BACK = 'after it this address sends the person on, and Back must not lead there';
    private const string TOKEN = '0123456789abcdef0123456789abcdef';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testACodeIsToldToBeNoLongerValidInEveryLanguage(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();

        foreach (
            [
                'en' => 'This code is no longer valid',
                'cs' => 'Tento kód už neplatí',
                'de' => 'Dieser Code ist nicht mehr gültig',
                'es' => 'Este código ya no es válido',
                'fr' => 'Ce code n\'est plus valable',
                'ja' => 'このコードは無効になりました',
            ] as $locale => $title
        ) {
            $browser->request('GET', '/s/' . self::TOKEN, server: ['HTTP_ACCEPT_LANGUAGE' => $locale]);

            self::assertResponseStatusCodeSame(200, $locale);
            self::assertSelectorTextSame('[data-testid="stopwatch-code-dead"] h1', $title);
        }

        $response = $browser->getResponse();
        self::assertSame('same-origin', $response->headers->get('Referrer-Policy'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));

        // Cut short, or with something behind it: the same page
        foreach (['0123', self::TOKEN . 'xyz', strtoupper(self::TOKEN)] as $token) {
            $browser->request('GET', '/s/' . $token);
            self::assertResponseStatusCodeSame(200, $token);
        }

        // Nothing to join, whoever asks: back to the same page
        $browser->request('POST', '/s/' . self::TOKEN);
        self::assertResponseRedirects('/s/' . self::TOKEN, 303);
    }

    public function testJoiningByTheCode(): void
    {
        $browser = $this->browser();
        [$id, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR, ['Aunt Zoe'], PuzzleFixture::PUZZLE_500_02);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $browser->request('GET', '/s/' . $code);
        self::assertResponseIsSuccessful();
        $response = $browser->getResponse();
        self::assertSame('same-origin', $response->headers->get('Referrer-Policy'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $view = $page->filter('[data-testid="stopwatch-join"]');
        self::assertStringContainsString('John Doe starts for everybody', $view->text());
        self::assertStringContainsString('2 at the table', $view->text());
        self::assertStringNotContainsString('Aunt Zoe', $view->text(), 'the names are the owner\'s list');
        self::assertCount(1, $view->filter('.stopwatch-header img'));
        self::assertCount(1, $page->filter('.stopwatch-page--clock.stopwatch-page--party'), 'the clock stands where it will run');
        self::assertSame('Not with me', $view->filter('a.stopwatch-reset-link')->text());
        self::assertSame(1, $this->onTheList($id), 'looking changes nothing');

        // With an old token: the same page again
        $browser->request('POST', '/s/' . $code, ['_token' => 'wrong']);
        self::assertResponseRedirects('/s/' . $code, 303);
        self::assertSame(1, $this->onTheList($id));

        self::assertSame(['replace'], $view->filter('form')->extract(['data-turbo-action']), self::BACK);
        $this->send($browser, (string) $view->filter('form')->attr('action'));
        self::assertResponseRedirects('/en/stopwatch/' . $id, 303);
        self::assertSame(2, $this->onTheList($id));

        $waiting = $browser->followRedirect()->filter('[data-testid="stopwatch-waiting"]');
        self::assertStringContainsString('You are in. John Doe starts for everybody.', $waiting->text());
        self::assertStringContainsString('3 at the table', $waiting->text());
        self::assertSame($id, $waiting->attr('data-stopwatch-waiting-id-value'));
        self::assertSame(['replace'], $waiting->filter('form')->extract(['data-turbo-action']), self::BACK);
        self::assertSame(
            ['turbo:submit-start->stopwatch-waiting#leaves turbo:submit-end->stopwatch-waiting#stays'],
            $waiting->filter('form')->extract(['data-action']),
            'from this tap on the page asks nothing (StopwatchWaitingScriptTest)',
        );

        // The code once more, or Back to its page: it stands still and has a way on, instead of sending them there again
        $already = $browser->request('GET', '/s/' . $code);
        self::assertResponseStatusCodeSame(200);
        self::assertSaysOneThing($already, 'stopwatch-joined-already', 'You are in already', '/en/stopwatch/' . $id);
        self::assertStringNotContainsString('John Doe', $already->filter('.one-thing')->text());

        $this->send($browser, (string) $waiting->filter('form')->attr('action'));
        self::assertResponseRedirects('/en/stopwatch', 303);
        self::assertSame(1, $this->onTheList($id));

        // The owner's own code: their stopwatch
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/s/' . $code);
        self::assertResponseRedirects('/en/stopwatch/' . $id);
        $this->send($browser, '/s/' . $code);
        self::assertResponseRedirects('/en/stopwatch/' . $id, 303);
        self::assertSame(1, $this->onTheList($id));
    }

    public function testWhoWasPutOnTheListJoinsAtTheStopwatchsOwnAddress(): void
    {
        $browser = $this->browser();
        $database = self::getContainer()->get(Connection::class);
        $code = $database->fetchOne('SELECT code FROM player WHERE id = ?', [PlayerFixture::PLAYER_WITH_STRIPE]);
        self::assertIsString($code);
        [$id] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR, ['#' . $code]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $view = $browser->request('GET', '/en/stopwatch/' . $id)->filter('[data-testid="stopwatch-join"]');
        self::assertSame(['/en/stopwatch-join/' . $id, '/en/stopwatch-leave/' . $id], $view->filter('form')->extract(['action']));
        self::assertSame(['replace', 'replace'], $view->filter('form')->extract(['data-turbo-action']), self::BACK);
        $noPuzzle = $view->filter('.stopwatch-header')->html();
        self::assertStringContainsString('Stopwatch ·', $noPuzzle);

        // One that a competition keeps secret on the whole site looks like none
        $database->executeStatement("UPDATE puzzle SET hide_until = '2100-01-01' WHERE id = ?", [CompetitionApiFixture::PUZZLE_HIDDEN_ENTIRELY]);
        $database->executeStatement('UPDATE competition_round_puzzle SET hides_everywhere = true WHERE puzzle_id = ?', [CompetitionApiFixture::PUZZLE_HIDDEN_ENTIRELY]);
        $database->executeStatement('UPDATE stopwatch SET puzzle_id = ? WHERE id = ?', [CompetitionApiFixture::PUZZLE_HIDDEN_ENTIRELY, $id]);
        self::assertSame($noPuzzle, $browser->request('GET', '/en/stopwatch/' . $id)->filter('.stopwatch-header')->html());

        $this->send($browser, '/en/stopwatch-join/' . $id);
        self::assertResponseRedirects('/en/stopwatch/' . $id, 303);
        self::assertCount(1, $browser->followRedirect()->filter('[data-testid="stopwatch-waiting"]'));

        // Somebody else gets what every stopwatch that is not theirs answers
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/stopwatch/' . $id);
        self::assertResponseRedirects('/en/stopwatch');

        self::assertSame(1, $this->onTheList($id));
    }

    /**
     * The owner took them off, or started it, while their page still had its buttons: never a bare 404
     */
    public function testATapThatComesTooLateLeadsOn(): void
    {
        $browser = $this->browser();
        [$id] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->send($browser, '/en/stopwatch-join/' . $id);
        self::assertResponseRedirects('/en/stopwatch/' . $id, 303);
        $browser->followRedirect();
        self::assertResponseRedirects('/en/stopwatch');

        $this->send($browser, '/en/stopwatch-leave/' . $id);
        self::assertResponseRedirects('/en/stopwatch', 303);
        self::assertSame(0, $this->onTheList($id));
    }

    public function testSignedOutAGoodCodeAsksToSignInAndNamesNobody(): void
    {
        $browser = $this->browser();
        [, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR, ['Aunt Zoe'], PuzzleFixture::PUZZLE_500_02);

        $page = $browser->request('GET', '/s/' . $code)->filter('[data-testid="stopwatch-join-signed-out"]');

        self::assertCount(1, $page);
        self::assertStringNotContainsString('John Doe', (string) $browser->getResponse()->getContent());
        self::assertSame(
            ['/login?return=/s/' . $code, '/register?return=/s/' . $code],
            $page->filter('a')->each(static fn (Crawler $link): string => urldecode((string) $link->attr('href'))),
        );

        $this->send($browser, '/s/' . $code);
        self::assertResponseRedirects('/s/' . $code, 303);
    }

    /**
     * The Android app before 1.6.0 leaves the code to the browser, where its sign-in does not count
     */
    public function testOnlyABrowserOnAndroidSaysThatTheAppsSignInDoesNotCount(): void
    {
        $browser = $this->browser();
        [, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR);

        foreach (
            [
                'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36' => true,
                'Mozilla/5.0 (iPhone; CPU iPhone OS 26_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.0 Mobile/15E148 Safari/604.1' => false,
                'MySpeedPuzzling Android/1.6.0; Hotwire Native Android; Turbo Native Android; Mozilla/5.0 (Linux; Android 16; Pixel 8; wv)' => false,
                'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)' => false,
            ] as $userAgent => $isSaid
        ) {
            $page = $browser->request('GET', '/s/' . $code, server: ['HTTP_USER_AGENT' => $userAgent])->filter('[data-testid="stopwatch-join-signed-out"]');
            self::assertSame($isSaid, str_contains($page->text(), 'Using our app already?'), $userAgent);
            self::assertTrue($browser->getResponse()->headers->hasCacheControlDirective('no-store'), 'no cache gives it to another browser');
        }
    }

    public function testAFullListSaysSo(): void
    {
        $browser = $this->browser();
        [, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR, array_map(static fn (int $number): string => 'Guest ' . $number, range(1, PuzzlersGrouping::MOST_CO_PUZZLERS)));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $view = $browser->request('GET', '/s/' . $code)->filter('[data-testid="stopwatch-join"]');
        self::assertStringContainsString('There is no room left in this stopwatch.', $view->text());
        self::assertCount(0, $view->filter('form'));
        self::assertSame('Open your own stopwatch', $view->filter('a.stopwatch-reset-link')->text());

        $this->send($browser, '/s/' . $code);
        self::assertResponseRedirects('/s/' . $code, 303);
    }

    public function testSwitchedOffNoCodeOpensAnythingAndWhoJoinedStaysIn(): void
    {
        $browser = $this->browser();
        [$id, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->send($browser, '/s/' . $code);
        self::assertSame(1, $this->onTheList($id));

        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'nobody');
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertCount(1, $browser->request('GET', '/s/' . $code)->filter('[data-testid="stopwatch-code-dead"]'));
        self::assertCount(1, $browser->request('GET', '/en/stopwatch/' . $id)->filter('[data-testid="stopwatch-waiting"]'));
    }

    /**
     * Past the limit also a good code opens nothing, with the same words; good codes do not count
     */
    public function testNobodyTriesCodesUntilOneOpens(): void
    {
        $browser = $this->browser();
        self::getContainer()->set('limiter.stopwatch_join_ip', new RateLimiterFactory(
            ['id' => 'stopwatch_join_ip', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '10 minutes'],
            new InMemoryStorage(),
        ));
        [$id, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        for ($i = 0; $i < 3; $i++) {
            self::assertCount(1, $browser->request('GET', '/s/' . $code)->filter('[data-testid="stopwatch-join"]'));
        }

        // Looking counts, and so does the tap on "Join" of a script that never looks
        $browser->request('GET', '/s/' . self::TOKEN);
        $this->send($browser, '/s/' . self::TOKEN);

        self::assertCount(1, $browser->request('GET', '/s/' . $code)->filter('[data-testid="stopwatch-code-dead"]'));
        $this->send($browser, '/s/' . $code);
        self::assertResponseRedirects('/s/' . $code, 303);
        self::assertSame(0, $this->onTheList($id));
    }

    /**
     * Every topic makes the cookie of every page longer: only for whom the switch is on
     */
    public function testWhoListensForNews(): void
    {
        $browser = $this->browser();

        foreach ([PlayerFixture::PLAYER_ADMIN => true, PlayerFixture::PLAYER_REGULAR => false] as $player => $listens) {
            TestingLogin::asPlayer($browser, $player);
            $page = $browser->request('GET', '/en/stopwatch?new=1');
            self::assertResponseIsSuccessful($player);
            $topics = (string) $page->filter('[data-mercure-hub-topics-value]')->attr('data-mercure-hub-topics-value');

            self::assertStringContainsString('unread-count', $topics);
            self::assertSame($listens, str_contains(stripslashes($topics), '/stopwatches/' . $player), $player);
        }
    }

    /**
     * As it is without the variable: for everybody. The pages of online events stay as they are until 28 February 2027, not a topic more
     */
    public function testEverybodyListensExceptOnThePagesOfOnlineEvents(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['/en/stopwatch?new=1' => true, '/en/compete/' . str_repeat('0', 32) => false] as $address => $listens) {
            $topics = (string) $browser->request('GET', $address)->filter('[data-mercure-hub-topics-value]')->attr('data-mercure-hub-topics-value');

            self::assertStringContainsString('unread-count', $topics, $address);
            self::assertSame($listens, str_contains($topics, 'stopwatches'), $address);
        }
    }

    private function browser(): KernelBrowser
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'admins');
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    private function send(KernelBrowser $browser, string $address): void
    {
        $browser->request('POST', $address, ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
    }

    private function onTheList(string $stopwatchId): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM stopwatch_person WHERE stopwatch_id = ? AND gone_at IS NULL', [$stopwatchId]);
        self::assertIsInt($count);

        return $count;
    }
}

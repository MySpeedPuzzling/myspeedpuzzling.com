<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\PuzzleQa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Puzzle Q&A has its own switch (FEED_QA, docs/features/home-feed/phase-5-puzzle-qa.md "Feature flag"): with it off
 * every `puzzle_qa_*` route 404s to a guest and a player - an admin gets them. Every route is read from the router, so
 * a new one fails here until it is listed.
 */
final class PuzzleQaGateTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_02;
    private const string UNKNOWN = '018d0099-0000-0000-0000-0000000000aa';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    /**
     * route => [method, path]
     *
     * @return array<string, array{string, string}>
     */
    private static function routes(): array
    {
        $puzzle = self::PUZZLE;
        $entry = self::UNKNOWN;

        return [
            'puzzle_qa_list' => ['GET', "/en/puzzle/{$puzzle}/tips-and-questions"],
            'puzzle_qa_mine' => ['GET', '/en/my-questions'],
            'puzzle_qa_question' => ['GET', "/en/puzzle/{$puzzle}/questions/{$entry}"],
            'puzzle_qa_ask' => ['GET', "/en/puzzle/{$puzzle}/questions/ask"],
            'puzzle_qa_tip' => ['GET', "/en/puzzle/{$puzzle}/tip"],
            'puzzle_qa_answer' => ['POST', "/en/puzzle-qa/{$entry}/answer"],
            'puzzle_qa_edit' => ['GET', "/en/puzzle-qa/{$entry}/edit"],
            'puzzle_qa_delete' => ['POST', "/en/puzzle-qa/{$entry}/delete"],
            'puzzle_qa_helpful' => ['POST', "/en/puzzle-qa/{$entry}/helpful"],
        ];
    }

    public function testEveryRouteIsListed(): void
    {
        $routes = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            $canonical = is_string($canonical) ? $canonical : $name;

            if (str_starts_with($canonical, 'puzzle_qa_')) {
                $routes[$canonical] = true;
            }
        }

        $routes = array_keys($routes);
        sort($routes);
        $listed = array_keys(self::routes());
        sort($listed);

        self::assertSame($listed, $routes);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRoutes(): iterable
    {
        foreach (array_keys(self::routes()) as $route) {
            yield $route => [$route];
        }
    }

    #[DataProvider('provideRoutes')]
    public function testDarkForEverybodyButAnAdmin(string $route): void
    {
        [$method, $path] = self::routes()[$route];
        $this->overrideFeatureFlagEnv('FEED_QA', false);
        $browser = self::createClient();

        $browser->request($method, $path);
        self::assertResponseStatusCodeSame(404, 'guest, flag off');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request($method, $path, $method === 'POST' ? ['_token' => 'csrf-token', 'text' => 'Hi'] : [], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(404, 'player, flag off');
    }

    public function testAnAdminUsesItWhileDark(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', false);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/tips-and-questions');
        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $browser->getResponse()->headers->get('X-Robots-Tag'));

        $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/ask');
        self::assertResponseIsSuccessful();

        $crawler = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#puzzle-qa'));
    }

    /**
     * With the flag on, a guest reads (docs/features/home-feed/phase-5-puzzle-qa.md "As built: the guest view"): the
     * Q&A page; the question page for an answered question (an unknown one is the sign-in redirect - next test); the ask
     * and tip forms and "Your questions and tips" send a guest to sign in; every write is a 404. route => expected status
     *
     * @return array<string, int>
     */
    private static function guestRules(): array
    {
        return [
            'puzzle_qa_list' => 200,
            'puzzle_qa_mine' => 302,
            'puzzle_qa_question' => 302,
            'puzzle_qa_ask' => 302,
            'puzzle_qa_tip' => 302,
            'puzzle_qa_answer' => 404,
            'puzzle_qa_edit' => 404,
            'puzzle_qa_delete' => 404,
            'puzzle_qa_helpful' => 404,
        ];
    }

    public function testEveryRouteHasItsGuestRule(): void
    {
        self::assertSame(array_keys(self::routes()), array_keys(self::guestRules()));
    }

    #[DataProvider('provideRoutes')]
    public function testWhatAGuestMayOpenWhileOn(string $route): void
    {
        [$method, $path] = self::routes()[$route];
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $browser = self::createClient();

        $browser->request($method, $path, $method === 'POST' ? ['_token' => 'csrf-token', 'text' => 'Hi'] : [], server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(self::guestRules()[$route], $route);
    }

    public function testAGuestIsSentToSignInFromAQuestionLink(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $browser = self::createClient();

        $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . self::UNKNOWN);

        self::assertResponseRedirects();
    }

    public function testAnUnapprovedPuzzleTakesNoQuestions(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => self::PUZZLE]);

        $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/ask');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * A secret puzzle (hide_until ahead, kept back by a competition round) is closed on every Q&A surface while it is
     * secret: the ask, tip, list and question routes answer 404, the puzzle page has no section, Home no question card,
     * the bell no Q&A row - though a question, a tip and an ask existed before it turned secret
     */
    public function testASecretPuzzleIsClosedOnEverySurface(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $origin = ['HTTP_ORIGIN' => 'http://localhost'];

        // PLAYER_ADMIN asks while the puzzle is open (routed to its solvers, PLAYER_WITH_STRIPE among them) and leaves no
        // tip; PLAYER_REGULAR leaves a tip
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('POST', '/en/puzzle/' . self::PUZZLE . '/questions/ask', ['_token' => 'csrf-token', 'text' => 'Secret later?', 'language' => 'en'], server: $origin);
        self::assertResponseStatusCodeSame(303);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', '/en/puzzle/' . self::PUZZLE . '/tip', ['_token' => 'csrf-token', 'text' => 'Secret tip', 'language' => 'en'], server: $origin);
        self::assertResponseStatusCodeSame(303);
        $question = $database->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question'");
        self::assertIsString($question);

        // The positive control: the routed solver has the card and the bell row while the puzzle is open
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertCount(1, $crawler->filter('#feed-question-' . $question), 'no card while open - no canary');
        $browser->request('GET', '/en/notifications');
        self::assertStringContainsString('data-notification-kind="puzzle-qa"', (string) $browser->getResponse()->getContent(), 'no bell row while open - no canary');

        // Secret: hide_until ahead and a round that hides it everywhere
        $database->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '5 days' WHERE id = :id", ['id' => self::PUZZLE]);
        $database->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, unboxed, hide_until_round_starts, reveal_mode, hides_everywhere) VALUES (:id, :round, :puzzle, false, true, 'manual', true)",
            ['id' => Uuid::uuid7()->toString(), 'round' => CompetitionRoundFixture::ROUND_CZECH_FINAL, 'puzzle' => self::PUZZLE],
        );

        foreach (
            [
                '/en/puzzle/' . self::PUZZLE . '/questions/ask',
                '/en/puzzle/' . self::PUZZLE . '/tip',
                '/en/puzzle/' . self::PUZZLE . '/tips-and-questions',
                '/en/puzzle/' . self::PUZZLE . '/questions/' . $question,
            ] as $path
        ) {
            $browser->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
        }

        // The puzzle page itself is a 404 for a secret puzzle (SecretPuzzleAccess) - if it ever shows, it has no section
        $crawler = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);

        if ($browser->getResponse()->getStatusCode() !== 404) {
            self::assertCount(0, $crawler->filter('#puzzle-qa'), 'the puzzle page has no Q&A section while the puzzle is secret');
            self::assertStringNotContainsString('Secret tip', (string) $browser->getResponse()->getContent());
        }

        $crawler = $browser->request('GET', '/en/hub');
        self::assertCount(0, $crawler->filter('#feed-question-' . $question), 'no question card about a secret puzzle');
        $browser->request('GET', '/en/notifications');
        self::assertStringNotContainsString('data-notification-kind="puzzle-qa"', (string) $browser->getResponse()->getContent(), 'no Q&A bell row about a secret puzzle');
    }
}

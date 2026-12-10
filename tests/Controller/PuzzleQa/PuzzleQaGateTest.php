<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\PuzzleQa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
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
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultComments;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Comments have their own switch (FEED_COMMENTS, docs/features/home-feed/phase-4-comments.md "Feature flag"): with it
 * off every `result_comments_*` route 404s to a guest and a player - an admin gets them. A player who hid comments gets
 * the 404 too, except "Your comments" (their own data, D-own-earlier). Every route is read from the router, so a new
 * one fails here until it is listed.
 */
final class ResultCommentsGateTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string UNKNOWN_COMMENT = '018d0099-0000-0000-0000-000000000001';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    /**
     * route => [method, path, opted-out player gets it]
     *
     * @return array<string, array{string, string, bool}>
     */
    private static function routes(): array
    {
        $time = self::TIME;
        $comment = self::UNKNOWN_COMMENT;

        return [
            'result_comments_thread' => ['GET', "/en/result/{$time}/comments", false],
            'result_comments_add' => ['POST', "/en/result/{$time}/comments", false],
            'result_comments_edit' => ['GET', "/en/result-comment/{$comment}/edit", false],
            // The author's own delete works while opted out - an unknown id is a 404 anyway
            'result_comments_delete' => ['POST', "/en/result-comment/{$comment}/delete", false],
            'result_comments_counts' => ['GET', "/en/result-comments/counts?ids={$time}", false],
            // The unread mark's seen beacon - signed in, comments shown
            'result_comments_seen' => ['POST', "/en/result/{$time}/comments/seen", false],
            'result_comments_mine' => ['GET', '/en/my-comments', true],
        ];
    }

    public function testEveryRouteIsListed(): void
    {
        $routes = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            $canonical = is_string($canonical) ? $canonical : $name;

            if (str_starts_with($canonical, 'result_comments_')) {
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
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', false);
        $browser = self::createClient();

        $browser->request($method, $path);
        self::assertResponseStatusCodeSame(404, 'guest, flag off');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request($method, $path);
        self::assertResponseStatusCodeSame(404, 'player, flag off');
    }

    #[DataProvider('provideRoutes')]
    public function testAPlayerWhoHidCommentsGetsNothingButTheirOwnList(string $route): void
    {
        [$method, $path, $optedOutGetsIt] = self::routes()[$route];
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', true);
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET comments_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request($method, $path, $method === 'POST' ? ['_token' => 'csrf-token', 'text' => 'Hi'] : [], server: ['HTTP_ORIGIN' => 'http://localhost']);

        if ($optedOutGetsIt) {
            self::assertResponseIsSuccessful();
        } else {
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testAnAdminReadsWhileDark(): void
    {
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', false);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/result-comments/counts?ids=' . self::TIME);
        self::assertResponseIsSuccessful();

        $browser->request('GET', '/en/result/' . self::TIME . '/comments');
        self::assertResponseIsSuccessful();
    }

    /**
     * With the flag off for the viewer the result detail is what it was: no thread, no composer
     */
    public function testTheResultDetailHasNoThreadWhileDark(): void
    {
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', false);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/result/' . self::TIME);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#comments-' . self::TIME));
    }
}

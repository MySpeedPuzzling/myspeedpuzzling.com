<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStorySignature;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Reactions, the story card and their notifications have their OWN switch (FEED_REACTIONS, Jan 2026-12-09: "keep
 * different switch for the feed itself and for the reactions"), independent of HOME_FEED. With it off every
 * `result_social_*` route 404s to a guest and a player - an admin gets them; every combination of the two flags works
 * on its own. The story card image is decided by its OWNER, never the session (the apps download it without cookies).
 * Every route is read from the router, so a new one fails here until it is listed.
 */
final class ResultSocialGateTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    // PLAYER_WITH_FAVORITES's solo time on PUZZLE_1000_01 (TIME_18): somebody else's, public, not an admin
    private const string OTHERS_TIME = PuzzleSolvingTimeFixture::TIME_18;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    /**
     * route => [method, path] - the paths are built per test, a signed card URL needs the kernel
     *
     * @return array<string, array{string, string}>
     */
    private static function routes(): array
    {
        $time = self::OTHERS_TIME;

        return [
            'result_social_react' => ['POST', "/en/result/{$time}/react"],
            'result_social_reactions' => ['GET', "/en/result/{$time}/applause"],
            'result_social_counts' => ['GET', "/en/result-reactions/counts?ids={$time}"],
            'result_social_share' => ['GET', "/en/result/{$time}/share"],
            'result_social_story_card' => ['GET', "/en/result/{$time}/story/00000000000000000000000000000000.jpg"],
        ];
    }

    public function testEveryRouteIsListed(): void
    {
        $routes = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            $canonical = is_string($canonical) ? $canonical : $name;

            if (str_starts_with($canonical, 'result_social_')) {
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
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', false);
        $this->overrideFeatureFlagEnv('HOME_FEED', true);
        $browser = self::createClient();

        $browser->request($method, $path);
        self::assertResponseStatusCodeSame(404, 'guest, flag off');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request($method, $path);
        self::assertResponseStatusCodeSame(404, 'player, flag off');
    }

    public function testAdminReactsWhileDark(): void
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', false);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/result-reactions/counts?ids=' . self::OTHERS_TIME);
        self::assertResponseIsSuccessful();

        $browser->request('GET', '/en/result/' . self::OTHERS_TIME . '/applause');
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function provideFlagCombinations(): iterable
    {
        yield 'both off' => [false, false];
        yield 'feed on, reactions off' => [true, false];
        yield 'feed off, reactions on' => [false, true];
        yield 'both on' => [true, true];
    }

    /**
     * The result detail carries the reactions row exactly while FEED_REACTIONS is on - whatever HOME_FEED says
     */
    #[DataProvider('provideFlagCombinations')]
    public function testResultDetailFollowsReactionsFlagOnly(bool $homeFeed, bool $reactions): void
    {
        $this->overrideFeatureFlagEnv('HOME_FEED', $homeFeed);
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', $reactions);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/result/' . self::OTHERS_TIME);

        self::assertResponseIsSuccessful();
        self::assertCount($reactions ? 1 : 0, $crawler->filter('.rx-' . self::OTHERS_TIME . '.rx-w'));
    }

    #[DataProvider('provideFlagCombinations')]
    public function testCountsEndpointFollowsReactionsFlagOnly(bool $homeFeed, bool $reactions): void
    {
        $this->overrideFeatureFlagEnv('HOME_FEED', $homeFeed);
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', $reactions);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/result-reactions/counts?ids=' . self::OTHERS_TIME);

        self::assertResponseStatusCodeSame($reactions ? 200 : 404);
    }

    /**
     * The story card is decided by its owner: while dark a non-admin's signed card 404s even to an admin's session,
     * once on it is served without any session (the apps' share bridge)
     */
    public function testStoryCardIsDecidedByItsOwner(): void
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', false);
        $browser = self::createClient();
        $signature = self::getContainer()->get(ResultStorySignature::class)->sign(self::OTHERS_TIME, 'en');
        $url = '/en/result/' . self::OTHERS_TIME . '/story/' . $signature . '.jpg';

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(404, 'dark: a non-admin owner\'s card');

        $this->overrideFeatureFlagEnv('FEED_REACTIONS', true);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        self::assertStringContainsString('no-cache', (string) $browser->getResponse()->headers->get('Cache-Control'));

        $browser->request('GET', '/en/result/' . self::OTHERS_TIME . '/story/ffffffffffffffffffffffffffffffff.jpg');
        self::assertResponseStatusCodeSame(404, 'a signature the server did not issue');
    }

    /**
     * The kill switch (docs/features/feature_flags.md FEED_REACTIONS): switched off, the reactions bell rows already
     * written leave a non-admin's list AND badge at once - an admin keeps them
     */
    public function testKillSwitchEmptiesTheBellRowsOfNonAdminsListAndBadgeAlike(): void
    {
        $owner = PlayerFixture::PLAYER_WITH_FAVORITES;

        foreach ([true, false] as $flag) {
            $this->overrideFeatureFlagEnv('FEED_REACTIONS', $flag);
            self::ensureKernelShutdown();
            $browser = self::createClient();
            $connection = self::getContainer()->get(Connection::class);
            $connection->executeStatement('DELETE FROM notification WHERE player_id IN (:owner, :admin)', ['owner' => $owner, 'admin' => PlayerFixture::PLAYER_ADMIN]);
            $connection->executeStatement(
                'INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, \'applause\', ' . TestClock::SQL_NOW . ')
                ON CONFLICT DO NOTHING',
                ['id' => Uuid::uuid7()->toString(), 'time' => self::OTHERS_TIME, 'player' => PlayerFixture::PLAYER_REGULAR],
            );

            foreach ([$owner, PlayerFixture::PLAYER_ADMIN] as $reader) {
                $connection->executeStatement(
                    "INSERT INTO notification (id, type, notified_at, player_id, target_solving_time_id) VALUES (:id, 'ResultReactions', " . TestClock::SQL_NOW . ', :player, :time)',
                    ['id' => Uuid::uuid7()->toString(), 'player' => $reader, 'time' => self::OTHERS_TIME],
                );
            }

            foreach ([$owner => $flag, PlayerFixture::PLAYER_ADMIN => true] as $reader => $shown) {
                // The badge first: opening the list marks it read
                self::assertSame($shown ? 1 : 0, self::getContainer()->get(GetNotifications::class)->countUnreadForPlayer($reader), ($flag ? 'flag on' : 'flag off') . ': badge of ' . $reader);
                TestingLogin::asPlayer($browser, $reader);
                $browser->request('GET', '/en/notifications');
                self::assertResponseIsSuccessful();
                $listed = str_contains((string) $browser->getResponse()->getContent(), 'data-notification-kind="reactions"');
                self::assertSame($shown, $listed, ($flag ? 'flag on' : 'flag off') . ': list of ' . $reader);
            }
        }
    }

    /**
     * Edit profile's "In MySpeedPuzzling" switches exist only while reactions are visible to the player
     */
    public function testEditProfileSwitchesFollowTheFlag(): void
    {
        foreach ([false, true] as $flag) {
            $this->overrideFeatureFlagEnv('FEED_REACTIONS', $flag);
            self::ensureKernelShutdown();
            $browser = self::createClient();
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

            $crawler = $browser->request('GET', '/en/edit-profile');

            self::assertResponseIsSuccessful();
            self::assertCount($flag ? 1 : 0, $crawler->filter('#in-app-notifications'), $flag ? 'flag on' : 'flag off');
        }
    }
}

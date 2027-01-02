<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Tests\Services\Leagues\LeagueReaderPartsTest;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\WithRankingData;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\JoinOnlineRound;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Tests\LiveCard\SaysRoundCards;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Value\EstimatesLineUpPeople;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use Symfony\Component\Messenger\MessageBusInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\DeclaredAdvancementStep;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\PublishedStanding;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\SolveAllBlockSetup;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PartnerFinderFixture;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use SpeedPuzzling\Web\Value\CompetitionLineupId;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use SpeedPuzzling\Web\Tests\HiddenResults\HiddenResultApiCanary;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\UnofficialResults\UnofficialResultsScene;
use SpeedPuzzling\Web\Tests\OnlineGiveaways\OnlineGiveawaysScene;
use SpeedPuzzling\Web\Tests\OnlineStage\OnlineStageScene;
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\OnlineBroadcast\BroadcastWatchScene;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\DataFixtures\SuspiciousTimesFixture;
use SpeedPuzzling\Web\Message\GrantModeratorRole;

/**
 * The read side has no chokepoint - every query is hand-written SQL - so nothing but a test can
 * notice a page that forgot the blocklist (docs/features/player-blocklist.md).
 *
 * For each page that lists players: another signed-in viewer must see the blocked player (or the
 * page proves nothing), and the blocker must not. **Add every new player-listing page here.**
 */
final class BlocklistCanaryTest extends WebTestCase
{
    use SaysRoundCards;
    use WithRankingData;

    use AnalyticsStudioTesting;
    use ComparisonSeeding;
    use ToldOfferSeeding;
    use InteractsWithLiveComponents;
    use UnfinishedResultSeeding;
    use RelaxSolveSeeding;
    use TrackerlessTimeSeeding;
    use ParticipantLinkSuggestionsSeeding;
    use TimesBoardSnapshotSwitch;
    use LeaderboardSeeding;
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;
    use InsightsLadderSeeding;
    use ClonesSolvingTimes;

    private const string BLOCKER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string BLOCKER_NAME = PlayerFixture::PLAYER_WITH_FAVORITES_NAME;
    private const string BLOCKED = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string BLOCKED_NAME = PlayerFixture::PLAYER_WITH_STRIPE_NAME;
    private const string BYSTANDER = PlayerFixture::PLAYER_ADMIN;

    /**
     * The pages whose rows carry applause + comments (phase-3-reactions-share.md "Everywhere", 2026-12-11) - on for the
     * page canaries below, as on production
     */
    private const array SOCIAL_PAGES = [
        '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 => 'social-compact',
        '/en/ladder/solo/500-pieces' => 'social-compact',
        '/en/ladder/solo/500-pieces?period=last-12-months' => 'social-compact',
        '/en/recent-activity' => 'sc-activity-',
    ];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    #[DataProvider('providePlayerListingPages')]
    public function testBlockedPlayerIsNowhereOnThePage(string $url): void
    {
        $browser = self::createClient();

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        // Home is the feed - its log needs rows
        if ($url === '/en/hub') {
            self::seedHomeFeed(self::getContainer(), [self::BLOCKED]);
        }

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertTrue(
            str_contains($content, self::BLOCKED) || str_contains($content, self::BLOCKED_NAME),
            'The page does not show the player to anyone - it is no canary. Pick a page/fixture that does.',
        );

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');

        if (array_key_exists($url, self::SOCIAL_PAGES)) {
            self::assertStringContainsString(self::SOCIAL_PAGES[$url], $content, 'The rows carry no applause + comments control - the canary does not cover it.');
        }
    }

    /**
     * A kept game of puzzle chess stays, without the name of who was blocked since. They still read hers: the block is no secret to tell
     */
    public function testAKeptGameOfPuzzleChessDoesNotNameTheBlockedPlayer(): void
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', 'everybody');
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $game = PuzzleChessGameSeeding::kept(self::getContainer()->get(MessageBusInterface::class), PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, [self::BLOCKER], [self::BLOCKED]);
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $names = static fn (): array => array_map(
            static fn (string $page): bool => str_contains($browser->request('GET', '/en/puzzle-chess/games' . $page)->filter('.chess-kept')->html(), self::BLOCKED_NAME),
            ['', '/' . $game],
        );
        self::assertSame([true, true], $names());

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        self::assertSame([false, false], $names());
    }

    /**
     * Who is offered under the names of puzzle chess: somebody of the favourites or of an earlier result, until they are blocked
     */
    public function testPuzzleChessDoesNotOfferTheBlockedPlayer(): void
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', 'everybody');
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET favorite_players = ? WHERE id = ?', [json_encode([self::BLOCKED], JSON_THROW_ON_ERROR), self::BLOCKER]);
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $isOffered = static function () use ($browser): bool {
            $list = $browser->request('GET', '/en/puzzle-chess-people')->filter('ul');
            self::assertResponseIsSuccessful();

            return $list->count() > 0 && (str_contains($list->outerHtml(), self::BLOCKED_NAME) || str_contains($list->outerHtml(), self::BLOCKED));
        };
        self::assertTrue($isOffered());

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        self::assertFalse($isOffered());
    }

    /**
     * "Your registration" (competitions-management/registration.md) names whom somebody plays with: their own pair or team
     * is whole, also with somebody they blocked. The event's page hides that person from them as ever
     */
    public function testOnesOwnTeamIsWholeOnYourRegistrationAndTheEventPageStaysWithoutTheBlocked(): void
    {
        $browser = self::createClient();
        $event = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
        $round = CompetitionRoundFixture::ROUND_CZECH_FINAL;
        $team = '018d0005-0000-0000-0000-0000000000d3';
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE competition SET registration_managed = true, date_from = '2026-12-13', date_to = NULL WHERE id = ?", [$event]);
        $database->executeStatement('INSERT INTO competition_team (id, round_id, name) VALUES (?, ?, ?)', [$team, $round, 'Team of ' . self::BLOCKED_NAME]);

        foreach ([self::BLOCKER => 'Blocker', self::BYSTANDER => 'Bystander', self::BLOCKED => self::BLOCKED_NAME] as $playerId => $name) {
            $participant = Uuid::uuid7()->toString();
            $database->executeStatement(
                "INSERT INTO competition_participant (id, competition_id, player_id, name, source, registration_status, connected_at) VALUES (?, ?, ?, ?, 'self_joined', 'reserved', " . TestClock::SQL_NOW . ')',
                [$participant, $event, $playerId, $name],
            );
            $database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id, team_id) VALUES (?, ?, ?, ?)', [Uuid::uuid7()->toString(), $participant, $round, $team]);
        }

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (?, ?, ?, " . TestClock::SQL_NOW . ", 'self')",
            [Uuid::uuid7()->toString(), self::BLOCKER, self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/en/events/czech-nationals-2024');
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'No canary: the event page does not list them.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/events/czech-nationals-2024');
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content);
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content);

        $browser->request('GET', '/en/my-registration/' . $event);
        self::assertSelectorTextContains('[data-my-team]', self::BLOCKED_NAME);
        self::assertStringNotContainsString(self::BLOCKED, (string) $browser->getResponse()->getContent());

        // They leave: a line in the bell of both others, by name only for whom no block is between
        $database->executeStatement("UPDATE competition_round SET category = 'team', starts_at = '2026-12-13 10:00:00' WHERE id = ?", [$round]);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new LeaveCompetition($event, self::BLOCKED));

        foreach ([self::BYSTANDER => self::BLOCKED_NAME, self::BLOCKER => 'Somebody'] as $reader => $named) {
            TestingLogin::asPlayer($browser, $reader);
            $browser->request('GET', '/en/notifications');
            self::assertSelectorTextContains('[data-type="TeammateLeft"]', $named . ' is no longer in your team');
        }

        self::assertSelectorTextNotContains('[data-type="TeammateLeft"]', self::BLOCKED_NAME);
        self::assertStringNotContainsString(self::BLOCKED, $browser->getCrawler()->filter('[data-type="TeammateLeft"]')->outerHtml());
    }

    /**
     * The other people's times beside a time raised as too slow (docs/features/suspicious-time-review.md) - moderation
     * tooling: whom a moderator blocked for themselves is not missing from what they decide about.
     */
    public function testTheTimeVerificationPageShowsAModeratorSomebodyTheyBlocked(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(self::BLOCKER));
        $this->cloneSolvingTime(SuspiciousTimesFixture::TIME_STEADY_TYPO, ['player_id' => self::BLOCKED, 'seconds_to_solve' => 7200]);
        $this->block();

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $others = $browser->request('GET', '/admin/time-verification?tab=slow')->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_SLOW . ' [data-testid="slow-comparison"]');

        self::assertStringContainsString(self::BLOCKED_NAME, $others->text());
        self::assertStringContainsString('0 of 1 other person', $others->text());
    }

    /**
     * What is behind the skill tier on a profile (SkillTierCardController)
     */
    public function testABlockedPlayersSkillTierCardIsNotThere(): void
    {
        $browser = self::createClient();
        $ask = static function (string $viewer) use ($browser): string {
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', '/en/skill-tier/card/' . self::BLOCKED, server: ['HTTP_TURBO_FRAME' => 'player-card']);

            return (string) $browser->getResponse()->getContent();
        };

        self::assertStringContainsString(self::BLOCKED_NAME, $ask(self::BYSTANDER), 'No canary: a member sees no card.');
        $this->blockBetween(self::BYSTANDER, self::BLOCKED);
        self::assertStringNotContainsString(self::BLOCKED_NAME, $ask(self::BYSTANDER));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * A tap on a name opens the player card (docs/features/players-page/README.md) - a blocked player's card has no
     * address on the page either
     */
    public function testBlockedPlayersCardIsNowhereForTheBlocker(): void
    {
        $browser = self::createClient();
        $this->block();
        self::seedHomeFeed(self::getContainer(), [self::BLOCKED]);
        $card = 'data-player-card="/en/puzzler-card/' . self::BLOCKED . '"';

        foreach (['/en/hub', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02, '/en/ladder/solo/500-pieces', '/en/recent-activity'] as $url) {
            TestingLogin::asPlayer($browser, self::BYSTANDER);
            $browser->request('GET', $url);
            self::assertStringContainsString($card, (string) $browser->getResponse()->getContent(), $url . ' is no canary');

            TestingLogin::asPlayer($browser, self::BLOCKER);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertStringNotContainsString($card, (string) $browser->getResponse()->getContent(), $url);
        }
    }

    /**
     * The ladder once more with the shared board snapshot on (production's path): the bystander reads the snapshot, the
     * blocker the live board
     */
    #[DataProvider('provideBoardPages')]
    public function testBlockedPlayerIsNowhereOnTheBoardWithTheSharedSnapshot(string $url): void
    {
        $this->useTheSharedBoardSnapshot();
        $this->testBlockedPlayerIsNowhereOnThePage($url);
    }

    /**
     * The same with the snapshot kept between requests: the first request builds it, the bystander's second one reads
     * and checks it (production's usual path). The blocker reads the board live - a viewer who hides somebody never
     * shares the snapshot - and sees nobody he blocked
     */
    #[DataProvider('provideBoardPages')]
    public function testBlockedPlayerIsNowhereOnTheBoardReadFromAnEarlierSnapshot(string $url): void
    {
        $this->useTheSharedBoardSnapshot();
        $browser = self::createClient();
        $this->keepTheBoardSnapshotBetweenRequests($browser);
        $this->block();

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        $this->profileTheNextRequest($browser);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $this->assertTheBoardWasReadFromTheSnapshot($browser);
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'The page does not show the player to anyone - it is no canary.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $this->profileTheNextRequest($browser);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $this->assertTheBoardWasReadLive($browser);
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
    }

    /**
     * The rows a full Times board's "Show more" and gap row add (LadderRowsController - only those rows, as a Turbo
     * Stream): the blocked player stands below the first 25 rows, so the bystander meets him in the added rows only,
     * the blocker never. Live, and from a snapshot an earlier request built.
     *
     * @return iterable<string, array{bool}>
     */
    public static function provideSnapshotUse(): iterable
    {
        yield 'live board' => [false];
        yield 'snapshot built earlier' => [true];
    }

    #[DataProvider('provideSnapshotUse')]
    public function testBlockedPlayerIsNowhereInTheRowsTheFullBoardAdds(bool $snapshot): void
    {
        if ($snapshot) {
            $this->useTheSharedBoardSnapshot();
        }

        $browser = self::createClient();

        if ($snapshot) {
            $this->keepTheBoardSnapshotBetweenRequests($browser);
        }

        // 30 solvers faster than every fixture time: the blocked player (Sarah, 20:00 on a 500-piece puzzle) is #31+
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 30, firstSeconds: 100);
        $this->block();
        $url = '/en/ladder/solo/500-pieces';

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $onScreen = new TimesBoardOnScreen($browser->request('GET', $url)->filter('[data-live-name-value="LadderTable"]'));
        self::assertStringNotContainsString(self::BLOCKED_NAME, $onScreen->table()->text(), 'The blocked player must stand below the first rows.');

        if ($snapshot) {
            $this->profileTheNextRequest($browser);
        }

        $onScreen->tap($browser, $onScreen->hasGapRow() ? 'down' : 'more');

        if ($snapshot) {
            $this->assertTheBoardWasReadFromTheSnapshot($browser);
        }

        $onScreen->revealAll($browser);
        self::assertStringContainsString(self::BLOCKED_NAME, $onScreen->answers, 'The added rows do not show the player to anyone - it is no canary.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $onScreen = new TimesBoardOnScreen($browser->request('GET', $url)->filter('[data-live-name-value="LadderTable"]'));
        $onScreen->revealAll($browser);
        self::assertNotSame('', $onScreen->answers, 'The blocker\'s board must add rows too.');
        self::assertStringContainsString('social-compact', $onScreen->answers, 'The added rows carry no applause + comments control - the canary does not cover it.');
        self::assertStringNotContainsString(self::BLOCKED, $onScreen->answers, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $onScreen->answers, 'The blocker is shown a player they blocked.');
    }

    /**
     * Insights' pairs & teams frame (InsightsPairsFrameController, the player's own page) - its filtered lists and "How
     * you do together" (the pair/team model's synergy, LineUpSynergies): a pair with a player blocked EITHER way (D7) is
     * not listed, named or counted - the frame is self-only, so the control is the same viewer before the block; then
     * the partner blocks the viewer, the direction HiddenPlayers does not hide.
     */
    public function testInsightsPairsFrameLeavesOutAPairWithAPlayerBlockedEitherWay(): void
    {
        try {
            $viewer = PlayerFixture::PLAYER_WITH_STRIPE; // a member: the frame names pairs only for members
            $browser = self::createClient();
            TestingLogin::asPlayer($browser, $viewer);
            $partner = self::ladderPlayer(2);
            $this->joinInsightsLadder($browser, $viewer, 'Canary blocked pair', function (Connection $connection) use ($partner): void {
                // No shared name: the partner's own name is what the frame prints
                $connection->executeStatement('UPDATE puzzling_team SET name = NULL');
                $connection->executeStatement("UPDATE player SET name = 'Canary Blocked Partner' WHERE id = :id", ['id' => $partner]);
            }, fitGroupModel: true);
            $url = '/en/insights/pairs-and-teams?period=all';
            $database = self::getContainer()->get(Connection::class);

            $crawler = $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'insights-frame']);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('Canary Blocked Partner', $content, 'No canary: the frame does not name the partner before the block.');
            self::assertStringContainsString('data-testid="insights-pairs-takeaway"', $content);
            self::assertStringContainsString('Canary Blocked Partner', $crawler->filter('[data-testid="insights-together-pairs"]')->text(), 'No canary: "How you do together" does not list the pair before the block.');

            $database->executeStatement(
                "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
                ['id' => Uuid::uuid7()->toString(), 'blocker' => $viewer, 'blocked' => $partner],
            );

            $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'insights-frame']);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString('Canary Blocked Partner', $content, 'The pairs frame names a player the viewer blocked.');
            self::assertStringNotContainsString($partner, $content, 'The pairs frame carries the id of a player the viewer blocked.');
            self::assertStringNotContainsString('data-testid="insights-together-row"', $content, '"How you do together" lists a pair with a player the viewer blocked.');
            self::assertStringContainsString('data-testid="insights-section-pairs"', $content);

            // The other way: the partner blocked the viewer (HiddenPlayers hides only the viewer's own blocks)
            $database->executeStatement('DELETE FROM user_block WHERE blocker_id = :viewer', ['viewer' => $viewer]);
            $database->executeStatement(
                "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
                ['id' => Uuid::uuid7()->toString(), 'blocker' => $partner, 'blocked' => $viewer],
            );

            $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'insights-frame']);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString('Canary Blocked Partner', $content, 'The pairs frame names a player who blocked the viewer.');
            self::assertStringNotContainsString($partner, $content, 'The pairs frame carries the id of a player who blocked the viewer.');
            self::assertStringNotContainsString('data-testid="insights-together-row"', $content, '"How you do together" lists a pair with a player who blocked the viewer.');
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * Messages of an online round (venue-parts.md §2): the hosts' list is organiser tooling - a person who wrote to the
     * hosts is listed whoever they blocked, by the organiser's name only (never the profile's name or id); a host's
     * message to everybody names nobody, so a block on its author leaves nothing to hide
     */
    public function testRoundMessagesNameNobodyBehindTheOrganisersName(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocked WHERE id = :id', ['blocked' => self::BLOCKED, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocker WHERE id = :id', ['blocker' => self::BLOCKER, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $database->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, author_id, text, received_at, seq)
             VALUES (gen_uuid_v7(), :competition, :round, 'to_hosts', 'problem', :participant, NULL, NULL, " . TestClock::SQL_NOW . ", NULL),
                    (gen_uuid_v7(), :competition, :round, 'to_all', 'text', NULL, :blocked, 'Restart in 2 minutes', " . TestClock::SQL_NOW . ', 1)',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'blocked' => self::BLOCKED],
        );
        $this->block();
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BYSTANDER, 'blocked' => self::BLOCKED],
        );
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);

        // The organiser (an admin) blocked the writer: listed by the event's name, nothing of the profile
        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/messages');
        self::assertResponseIsSuccessful();
        $hosts = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Arthur Anonymous', $hosts, 'The message is not listed - no canary.');

        // The blocker's phone reads the blocked host's message - without its author
        $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/messages');
        self::assertResponseIsSuccessful();
        $phone = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Restart in 2 minutes', $phone, 'The host\'s message is not read - no canary.');

        foreach (['hosts' => $hosts, 'phone' => $phone] as $surface => $content) {
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, $surface);
            self::assertStringNotContainsString(self::BLOCKED, $content, $surface);
        }
    }

    /**
     * The live board of an online round (venue-parts.md §2, `/api/compete/{token}/board`): the shared answer holds
     * participant ids only, never a name, and the names come from the viewer's own `people` - which leaves the blocked
     * player out, so the page draws no row for them (tests/online-board-panel-harness.mjs)
     */
    public function testTheLiveBoardNamesNobodyAndItsPeopleLeaveTheBlockedPlayerOut(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocker WHERE id = :id', ['blocker' => self::BLOCKER, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocked WHERE id = :id', ['blocked' => self::BLOCKED, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $database->executeStatement('UPDATE competition_participant_round SET result_seconds = 900 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        $forget = static function (): void {
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        };
        $read = static function (string $endpoint) use ($browser): string {
            $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/' . $endpoint);
            self::assertResponseIsSuccessful($endpoint);

            return (string) $browser->getResponse()->getContent();
        };

        $forget();
        self::assertStringContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $read('board'), 'No row of the blocked player - no canary.');
        self::assertStringContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $read('people'), 'Not named before the block - no canary.');

        $this->block();
        $forget();

        $board = $read('board');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $board);
        self::assertStringNotContainsString(self::BLOCKED, $board);
        self::assertStringNotContainsString('Arthur', $board);
        $people = $read('people');
        self::assertStringNotContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $people, 'The blocked player is named for the board.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $people);
    }

    /**
     * The lounge's chat (venue-parts.md §4, `/api/compete/{token}/lounge`): the lines carry participant ids only, a line
     * of somebody whose player the link's player blocked is left out on the server, and `people` names nobody blocked -
     * so neither their words nor their name reach the blocker (tests/online-lounge-panel-harness.mjs draws no line without
     * a name). Their open voice is left out of the blocker's `venue` (voices and `heard`), so it is not heard either, and their
     * lounge camera (`cameras`, `seen` - F2), so it is not seen. The hosts' moderation page is organiser tooling: the writer is listed by the event's name only.
     */
    /**
     * A lounge camera (F2) makes its person known to a viewer (`people`) and listed in the venue answer only without a
     * block between them - either way: whom the viewer blocked, and who blocked the viewer (a live camera is a person's own
     * room). Nora is not in the viewer's round, so nothing else makes her known.
     */
    public function testALoungeCameraNeverCrossesABlockEitherWay(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $nora = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocker WHERE id = :id', ['blocker' => self::BLOCKER, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocked WHERE id = :id', ['blocked' => self::BLOCKED, 'id' => $nora]);
        $database->executeStatement("UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $round = self::getContainer()->get(\SpeedPuzzling\Web\Repository\CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $scope = \SpeedPuzzling\Web\Value\LiveVideoScope::hall($round)->value;
        $database->executeStatement(
            "INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at)
             VALUES (gen_uuid_v7(), :competition, :scope, :participant, :identity, " . TestClock::SQL_NOW . ')',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'scope' => $scope, 'participant' => $nora, 'identity' => 'p:' . $nora],
        );
        $read = static function (string $endpoint) use ($browser, $scope): string {
            self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($scope);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
            $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/' . $endpoint);
            self::assertResponseIsSuccessful($endpoint);

            return (string) $browser->getResponse()->getContent();
        };

        self::assertStringContainsString('"id":"' . $nora . '"', $read('people'), 'Her lounge camera does not make her known - no canary.');
        self::assertStringContainsString('"cameras":[{"kind":"participant","id":"' . $nora . '"', $read('venue'), 'Her camera is not listed - no canary.');

        // The viewer blocked her
        $this->block();
        self::assertStringNotContainsString($nora, $read('people'), 'Whom the viewer blocked is met by a lounge camera.');
        self::assertStringNotContainsString($nora, $read('venue'), 'Whom the viewer blocked is listed in the lounge.');

        // She blocked the viewer
        $database->executeStatement('DELETE FROM user_block WHERE blocker_id = :blocker AND blocked_id = :blocked', ['blocker' => self::BLOCKER, 'blocked' => self::BLOCKED]);
        self::assertStringContainsString($nora, $read('people'), 'The block lifted - no canary.');
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKED, 'blocked' => self::BLOCKER],
        );
        self::assertStringNotContainsString($nora, $read('people'), 'Who blocked the viewer is met by her lounge camera.');
        self::assertStringNotContainsString($nora, $read('venue'), 'Who blocked the viewer shows the viewer her camera.');
    }

    /**
     * A lounge table (F3, venue-parts.md §4 "Tables"): the blocked player opened it and sits there, the blocker sat down
     * too. After the block the blocker's venue lists neither the blocked one's seat nor the table's name (their text), the
     * table's own voices and cameras leave them out, and the table's chat leaves their lines out - as in the hall.
     */
    public function testALoungeTableLeavesTheBlockedPlayerOut(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $arthur = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocker WHERE id = :id', ['blocker' => self::BLOCKER, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocked WHERE id = :id', ['blocked' => self::BLOCKED, 'id' => $arthur]);
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        // No other round of the cup calls the tables back today
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-01 10:00:00' WHERE competition_id = :competition AND id <> :id", ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $round = self::getContainer()->get(\SpeedPuzzling\Web\Repository\CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $scope = \SpeedPuzzling\Web\Value\LiveVideoScope::hall($round)->value;
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $tableId = Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\OpenOnlineTable($tableId, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, $arthur, 'Table of the blocked one', false));
        $bus->dispatch(new \SpeedPuzzling\Web\Message\JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $tableId));
        $bus->dispatch(new \SpeedPuzzling\Web\Message\SendLoungeMessage(Uuid::uuid7()->toString(), OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, $arthur, null, 'Table words of the blocked one', $tableId));
        $read = static function (string $endpoint) use ($browser, $scope): string {
            self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($scope);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
            $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/' . $endpoint);
            self::assertResponseIsSuccessful($endpoint);

            return (string) $browser->getResponse()->getContent();
        };

        $venue = $read('venue');
        self::assertStringContainsString($arthur, $venue, 'The blocked one is not at the table before the block - no canary.');
        self::assertStringContainsString('Table of the blocked one', $venue, 'The table has no name - no canary.');
        self::assertStringContainsString('Table words of the blocked one', $read('lounge?table=' . $tableId), 'The table\'s line is not read - no canary.');

        $this->block();

        $venue = $read('venue');
        $chat = $read('lounge?table=' . $tableId);
        $people = $read('people');
        self::assertStringContainsString('"tables":[{"id":"' . $tableId . '"', $venue, 'The table itself stays listed.');
        self::assertStringNotContainsString($arthur, $venue, 'The blocked one sits at a table the blocker sees, or is heard or seen there.');
        self::assertStringNotContainsString('Table of the blocked one', $venue, 'The blocked one\'s table name reaches the blocker.');
        self::assertStringNotContainsString('Table words of the blocked one', $chat, 'The blocked one\'s line at the table reaches the blocker.');
        self::assertStringNotContainsString($arthur, $people, 'The blocked one is named for the table.');

        foreach (['venue' => $venue, 'lounge' => $chat, 'people' => $people] as $surface => $content) {
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, $surface);
            self::assertStringNotContainsString(self::BLOCKED, $content, $surface);
        }
    }

    /**
     * The other direction at a lounge table (F3: a block counts both ways there). The blocker opened the table and wrote
     * at it, the blocked one sat down; after the block the blocked one's venue, table chat and people leave the blocker
     * out (seat, voice, camera, name, line). Once they leave, the table - where only the blocker sits - is not listed
     * to them at all, and sitting down or knocking there again is answered as at a closed table (`table_gone`).
     */
    public function testALoungeTableLeavesOutWhoBlockedTheViewer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $nora = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocked WHERE id = :id', ['blocked' => self::BLOCKED, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocker WHERE id = :id', ['blocker' => self::BLOCKER, 'id' => $nora]);
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-01 10:00:00' WHERE competition_id = :competition AND id <> :id", ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $round = self::getContainer()->get(\SpeedPuzzling\Web\Repository\CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $scope = \SpeedPuzzling\Web\Value\LiveVideoScope::hall($round)->value;
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $tableId = Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\OpenOnlineTable($tableId, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, $nora, 'Table of the blocker', false));
        $bus->dispatch(new \SpeedPuzzling\Web\Message\JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $tableId));
        $bus->dispatch(new \SpeedPuzzling\Web\Message\SendLoungeMessage(Uuid::uuid7()->toString(), OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, $nora, null, 'Table words of the blocker', $tableId));
        $read = static function (string $endpoint) use ($browser, $scope): string {
            self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
            self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($scope);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
            $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/' . $endpoint);
            self::assertResponseIsSuccessful($endpoint);

            return (string) $browser->getResponse()->getContent();
        };

        $venue = $read('venue');
        self::assertStringContainsString($nora, $venue, 'The blocker is not at the table before the block - no canary.');
        self::assertStringContainsString('Table of the blocker', $venue, 'The table has no name - no canary.');
        $before = $read('lounge?table=' . $tableId);
        self::assertStringContainsString('Table words of the blocker', $before, 'The table\'s line is not read - no canary.');
        /** @var array{messages: list<array{id: string, seq: int}>, last: int} $beforeAnswer */
        $beforeAnswer = json_decode($before, true, flags: JSON_THROW_ON_ERROR);
        $shownLine = $beforeAnswer['messages'][0]['id'];
        // The hall's people list everybody of the round for the board (one way in the hall, `boardOnly`); a table mate
        // is met - a person the page may play
        $metAs = static function (string $people) use ($nora): string {
            /** @var array{people: list<array{id: string, boardOnly?: bool}>} $answer */
            $answer = json_decode($people, true, flags: JSON_THROW_ON_ERROR);

            foreach ($answer['people'] as $person) {
                if ($person['id'] === $nora) {
                    return ($person['boardOnly'] ?? false) ? 'board only' : 'met';
                }
            }

            return 'not listed';
        };
        self::assertSame('met', $metAs($read('people')), 'The table mate is not met - no canary.');

        $this->block();

        $venue = $read('venue');
        $chat = $read('lounge?table=' . $tableId);
        $people = $read('people');
        self::assertStringContainsString('"tables":[{"id":"' . $tableId . '"', $venue, 'The own table stays listed while they sit there.');
        self::assertStringNotContainsString($nora, $venue, 'Who blocked the viewer sits at their table, or is heard or seen there.');
        self::assertStringNotContainsString('Table of the blocker', $venue, 'The blocker\'s table name reaches the blocked one.');
        self::assertStringNotContainsString('Table words of the blocker', $chat, 'The blocker\'s line at the table reaches the blocked one.');
        self::assertNotSame('met', $metAs($people), 'Who blocked the viewer is met at the table.');
        // The page's paced read (`after`) takes back the line it already showed, as a deleted one
        /** @var array{deleted: list<string>} $paced */
        $paced = json_decode($read('lounge?table=' . $tableId . '&after=' . $beforeAnswer['last']), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains($shownLine, $paced['deleted'], 'The blocker\'s line already on the page stays there.');

        foreach (['venue' => $venue, 'lounge' => $chat] as $surface => $content) {
            self::assertStringNotContainsString(self::BLOCKER_NAME, $content, $surface);
            self::assertStringNotContainsString(self::BLOCKER, $content, $surface);
        }

        $bus->dispatch(new \SpeedPuzzling\Web\Message\LeaveOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::PARTICIPANT_CONNECTED));
        $venue = $read('venue');
        self::assertStringNotContainsString($tableId, $venue, 'A table where only who blocked the viewer sits is listed to them.');

        foreach ([false, true] as $knock) {
            if ($knock) {
                $database->executeStatement('UPDATE online_table SET knock_first = true WHERE id = :id', ['id' => $tableId]);
            }

            try {
                $bus->dispatch(new \SpeedPuzzling\Web\Message\JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $tableId));
                self::fail('The blocked one sits down (or knocks) at the blocker\'s table.');
            } catch (\Symfony\Component\Messenger\Exception\HandlerFailedException $exception) {
                $refusal = $exception->getPrevious();
                self::assertInstanceOf(\SpeedPuzzling\Web\Exceptions\LoungeRefused::class, $refusal);
                self::assertSame('table_gone', $refusal->reason, 'Answered as a closed table (it is not listed to them) - never told apart');
            } finally {
                self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
            }
        }
    }

    public function testTheLoungeChatLeavesTheBlockedPlayerOut(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocker WHERE id = :id', ['blocker' => self::BLOCKER, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocked WHERE id = :id', ['blocked' => self::BLOCKED, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        // The lounge is open: the round began half an hour ago, its clock not running - nobody is still solving
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $round = self::getContainer()->get(\SpeedPuzzling\Web\Repository\CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $scope = \SpeedPuzzling\Web\Value\LiveVideoScope::hall($round)->value;
        $database->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, author_id, text, received_at, seq, scope, scope_seq)
             VALUES (gen_uuid_v7(), :competition, :round, 'lounge', 'text', :participant, NULL, 'Words of the blocked one', " . TestClock::SQL_NOW . ', NULL, :scope, 1)',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'scope' => $scope],
        );
        $forget = static function (): void {
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        };
        $read = static function (string $endpoint) use ($browser): string {
            $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/' . $endpoint);
            self::assertResponseIsSuccessful($endpoint);

            return (string) $browser->getResponse()->getContent();
        };

        // Arthur speaks in the lounge: a host let him (the server's voices list, LiveVideoVoices)
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\AllowLiveVideoVoice(
            OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            $scope,
            'p:' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS,
            PlayerFixture::PLAYER_ADMIN,
            OnlineRoundsFixture::PARTICIPANT_ANONYMOUS,
        ));

        // ... and shows his camera to the lounge (F2)
        $database->executeStatement(
            "INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at)
             VALUES (gen_uuid_v7(), :competition, :scope, :participant, :identity, " . TestClock::SQL_NOW . ')',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'scope' => $scope, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'identity' => 'p:' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS],
        );
        self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($scope);

        $forget();
        self::assertStringContainsString('Words of the blocked one', $read('lounge'), 'The line is not read before the block - no canary.');
        $before = $read('venue');
        self::assertStringContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $before, 'The voice is not heard before the block - no canary.');
        self::assertStringContainsString('"cameras":[{"kind":"participant","id":"' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS . '"', $before, 'The camera is not seen before the block - no canary.');

        $this->block();
        $forget();

        $chat = $read('lounge');
        self::assertStringNotContainsString('Words of the blocked one', $chat);
        self::assertStringNotContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $chat);
        $people = $read('people');
        self::assertStringNotContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $people, 'The blocked writer is named for the chat.');
        // Not heard either: neither in the voices nor in `heard`, so the blocker's page never subscribes to the microphone -
        // nor seen: neither in `cameras` nor in `seen` (F2), so it never receives the camera
        $venue = $read('venue');
        self::assertStringNotContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $venue, 'The blocked one is heard by the blocker.');

        foreach (['lounge' => $chat, 'people' => $people, 'venue' => $venue] as $surface => $content) {
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, $surface);
            self::assertStringNotContainsString(self::BLOCKED, $content, $surface);
        }

        // The hosts' page: listed by the event's name, nothing of the profile
        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation');
        self::assertResponseIsSuccessful();
        $hosts = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Arthur Anonymous', $hosts, 'The line is not listed for the hosts - no canary.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $hosts);
        self::assertStringNotContainsString(self::BLOCKED, $hosts);
    }

    /**
     * The join link (docs/features/online-competitions/join-link.md D5): the pick list of co-puzzlers on the join page
     * never offers a player blocked either way, and a team request sent before the block is neither a bell row nor an
     * open invite page for the blocker afterwards
     */
    public function testTheJoinLinksPickListAndTeamRequestsKeepTheBlocklist(): void
    {
        $browser = self::createClient(server: ['HTTPS' => 'on']);
        $database = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $competitionId = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
        $pairsRound = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category)
             VALUES (:id, :competition, 'Pairs round', 60, " . TestClock::SQL_NOW . " + INTERVAL '30 days', 'pairs-round', 'duo')",
            ['id' => $pairsRound, 'competition' => $competitionId],
        );
        $bus->dispatch(new EnableOnlineRound($competitionId, $pairsRound, PlayerFixture::PLAYER_ADMIN));
        // The two puzzled together, so each is the other's co-puzzler
        $teamId = Uuid::uuid7()->toString();
        $database->executeStatement('INSERT INTO puzzling_team (id, composition_key, size, created_at, name) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ", 'Old pair')", ['id' => $teamId, 'key' => sha1($teamId)]);
        foreach ([self::BLOCKER, self::BLOCKED] as $position => $playerId) {
            $database->executeStatement(
                'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, guest_name, position) VALUES (:id, :team, :key, :player, NULL, :position)',
                ['id' => Uuid::uuid7()->toString(), 'team' => $teamId, 'key' => $playerId, 'player' => $playerId, 'position' => $position],
                ['position' => ParameterType::INTEGER],
            );
        }
        $bus->dispatch(new EnableOnlineJoin($competitionId));
        $token = $database->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => $competitionId]);
        self::assertIsString($token);
        $page = '/en/join/' . $token . '?round=' . $pairsRound;

        // Before the block: each is offered to the other, and the blocked player's request reaches the blocker
        foreach ([self::BLOCKER => self::BLOCKED, self::BLOCKED => self::BLOCKER] as $viewer => $other) {
            TestingLogin::asPlayer($browser, $viewer);
            $crawler = $browser->request('GET', $page);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('select[name="members[0][pick]"] option[value="' . $other . '"]'), 'No pick offered - no canary.');
        }
        // The venue's check-in offers the same co-puzzlers (venue-parts.md §9)
        OnlineVenueScene::build($database, $bus);
        $database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " + INTERVAL '3 hours' WHERE id = :id", ['id' => $pairsRound]);
        // Both are hosts of the venue: their "Take part yourself" form (a host's card comes first) - the partner step is
        // the server's answer to its check-in step
        $venue = '/en/play/' . OnlineVenueScene::SLUG . '?form=1';
        $checkIn = ['_token' => 'csrf-token', 'act' => 'check_in', 'passcode' => OnlineVenueScene::PASSCODE, 'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN];
        foreach ([self::BLOCKER => self::BLOCKED, self::BLOCKED => self::BLOCKER] as $viewer => $other) {
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', $venue);
            self::assertCount(1, $browser->request('POST', $venue, $checkIn)->filter('[data-venue-partner-step] option[value="' . $other . '"]'), 'No pick offered at check-in - no canary.');
        }
        $bus->dispatch(new JoinOnlineRound($competitionId, $pairsRound, $token, self::BLOCKED, null, null, [new OnlineJoinMember(self::BLOCKER_NAME, self::BLOCKER)], null, null, null));
        $memberId = $database->fetchOne(
            'SELECT entry.participant_id FROM competition_join_invite invite INNER JOIN competition_participant_round entry ON entry.id = invite.participant_round_id WHERE invite.invited_player_id = :player',
            ['player' => self::BLOCKER],
        );
        self::assertIsString($memberId);
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertCount(1, $crawler->filter('[data-testid="join-invite-notification"]'), 'No request in the bell - no canary.');
        $browser->request('GET', '/en/team-invite/' . $memberId);
        self::assertResponseIsSuccessful();

        $this->block();

        foreach ([self::BLOCKER => self::BLOCKED, self::BLOCKED => self::BLOCKER] as $viewer => $other) {
            TestingLogin::asPlayer($browser, $viewer);
            $crawler = $browser->request('GET', $page);
            self::assertCount(0, $crawler->filter('option[value="' . $other . '"]'), 'The join page offers a player blocked either way.');
            $browser->request('GET', $venue);
            // The blocked one's own pair (the join link above) is complete, so their own place asks nothing any more - playing
            // instead of somebody asks every pair round, with the picks
            $crawler = $browser->request('POST', $venue, $checkIn + ['instead_of' => 'Somebody Else']);
            self::assertCount(1, $crawler->filter('[data-venue-partner-step] [data-venue-team="' . $pairsRound . '"]'), 'The check-in does not ask for a partner - no canary.');
            self::assertCount(0, $crawler->filter('option[value="' . $other . '"]'), 'The check-in offers a player blocked either way.');
        }
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertCount(0, $crawler->filter('[data-testid="join-invite-notification"]'), 'The bell shows a blocked player\'s team request.');
        $browser->request('GET', '/en/team-invite/' . $memberId);
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent());
    }

    /**
     * The Level board's "This month" list (XpBoardPeriod) is a ranked list of its own, read from the XP ledger - not
     * the all-time branch: a bystander sees the blocked player on it, the blocker does not
     */
    public function testTheLevelBoardThisMonthLeavesOutTheBlockedPlayer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $playerIds = [self::BLOCKED, self::BYSTANDER];
        foreach ($playerIds as $playerId) {
            $database->executeStatement('UPDATE player SET xp_total = 500, experience_system_opted_out = false WHERE id = :id', ['id' => $playerId]);
            $database->executeStatement(
                "INSERT INTO xp_entry (id, player_id, amount, reason, in_weekly_delta, earned_at, created_at) VALUES (:id, :player, 120, 'solve_base', true, '2026-10-05 18:00', " . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'player' => $playerId],
            );
        }
        $this->block();
        $url = '/en/ladder/level?period=month';

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $page = (string) $browser->request('GET', $url)->filter('table.board-table')->html();
        self::assertStringContainsString(self::BLOCKED_NAME, $page, 'The blocked player must be on this month\'s list - else it is no canary.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $page = (string) $browser->request('GET', $url)->filter('table.board-table')->html();
        self::assertStringContainsString('board-row-' . self::BYSTANDER, $page, 'The blocker\'s list must show the others.');
        self::assertStringNotContainsString(self::BLOCKED, $page, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $page, 'The blocker is shown a player they blocked.');
    }

    /**
     * The owner's solves on her collection page ("Solved by …" chips, the card's line and data-owner-solved -
     * docs/features/collections/home-collection/README.md "Solved by the owner"): a block either way = nothing of
     * them. Here the BLOCKED player (PLAYER_WITH_STRIPE) is the owner of the public "My Ravensburger Collection", her
     * Solved puzzles list public; the bystander keeps seeing her solves throughout.
     */
    public function testABlockEitherWayHidesTheOwnersSolvesOnHerCollection(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE player SET solved_puzzles_visibility = 'public' WHERE id = :id", ['id' => self::BLOCKED]);
        $url = '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC;

        $solvesShownTo = function (string $viewer) use ($browser, $url): string {
            $browser->restart();
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', $url);
            $page = (string) $browser->getResponse()->getContent();

            // ... and what the page fetches: the same yes or no
            return $page . CollectionListAnswers::everything($browser, $url, [PuzzleFixture::PUZZLE_500_01]);
        };

        $content = $solvesShownTo(self::BLOCKER);
        self::assertStringContainsString('data-owner-solved="1"', $content, 'No canary: the viewer does not get her solves before any block.');
        self::assertStringContainsString('"ownerSolved":"', $content, 'No canary: nor in the data of the list.');

        // She blocks the viewer: her public collection still opens for them, her solves do not
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKED, 'blocked' => self::BLOCKER],
        );
        $content = $solvesShownTo(self::BLOCKER);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('data-collection-filter-target="item"', $content, 'No canary: her collection is not shown to the viewer she blocked.');
        foreach (['data-owner-solved', 'collection-owner-solved', 'ownerSolvedChip', '"ownerSolved"'] as $needle) {
            self::assertStringNotContainsString($needle, $content, 'The owner blocked the viewer: ' . $needle);
        }
        self::assertStringContainsString('data-owner-solved="1"', $solvesShownTo(self::BYSTANDER));

        // The viewer blocks her: her pages are not there for them at all (GetPlayerProfile::byId())
        $connection->executeStatement('DELETE FROM user_block WHERE blocker_id = :blocker', ['blocker' => self::BLOCKED]);
        $this->block();
        self::assertStringContainsString('data-owner-solved="1"', $solvesShownTo(self::BYSTANDER));
        // (the test environment's error page quotes this test's source - the status is the proof)
        $solvesShownTo(self::BLOCKER);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('', CollectionListAnswers::everything($browser, $url, [PuzzleFixture::PUZZLE_500_01]));
    }

    /**
     * The owner solved a puzzle of her collection only in a team with somebody the viewer blocked: her Solved puzzles
     * list leaves that result out for the viewer, and so does her collection page - "not solved", no line. PLAYER_REGULAR
     * solved PUZZLE_1000_03 only with PLAYER_PRIVATE (TIME_41).
     */
    public function testATeamSolveWithABlockedMemberIsNoSolveOfTheOwnerForTheBlocker(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $owner = PlayerFixture::PLAYER_REGULAR;
        $connection->executeStatement("UPDATE player SET solved_puzzles_visibility = 'public', puzzle_collection_visibility = 'public' WHERE id = :id", ['id' => $owner]);
        $connection->executeStatement(
            'INSERT INTO collection_item (id, added_at, collection_id, player_id, puzzle_id) SELECT :id, ' . TestClock::SQL_NOW . ', NULL, :owner, :puzzle
             WHERE NOT EXISTS (SELECT 1 FROM collection_item WHERE player_id = :owner AND puzzle_id = :puzzle AND collection_id IS NULL)',
            ['id' => Uuid::uuid7()->toString(), 'owner' => $owner, 'puzzle' => PuzzleFixture::PUZZLE_1000_03],
        );
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => PlayerFixture::PLAYER_PRIVATE],
        );
        $url = '/en/puzzle-collection/' . $owner;
        $card = '/data-puzzle-id="' . PuzzleFixture::PUZZLE_1000_03 . '"[^>]*data-owner-solved="%s"/s';

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression(sprintf($card, '1'), (string) $browser->getResponse()->getContent(), 'No canary: the bystander does not see the team solve.');
        self::assertMatchesRegularExpression(sprintf($card, '1'), CollectionListAnswers::everything($browser, $url, [PuzzleFixture::PUZZLE_1000_03]));

        $browser->restart();
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression(sprintf($card, '0'), (string) $browser->getResponse()->getContent());
        self::assertMatchesRegularExpression(sprintf($card, '0'), CollectionListAnswers::everything($browser, $url, [PuzzleFixture::PUZZLE_1000_03]));
    }

    /**
     * Pair/team estimates (docs/features/pair-team-predictions/README.md D7): a pair with a player blocked EITHER way is
     * no line-up - here the viewer (a member) was blocked BY their partner, the direction HiddenPlayers does not hide.
     * The card, the chooser, "Choose people…", "Estimates for" and a list with the pair stored before the block.
     */
    public function testAPairWithAPlayerWhoBlockedTheViewerIsNoLineUp(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $teamId = Uuid::uuid7()->toString();
        $database->executeStatement('INSERT INTO puzzling_team (id, composition_key, size, created_at) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ')', ['id' => $teamId, 'key' => sha1($teamId)]);

        foreach ([self::BLOCKED, self::BLOCKER] as $position => $playerId) {
            $database->executeStatement(
                'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, guest_name, position) VALUES (:id, :team, :key, :player, NULL, :position)',
                ['id' => Uuid::uuid7()->toString(), 'team' => $teamId, 'key' => $playerId, 'player' => $playerId, 'position' => $position],
                ['position' => ParameterType::INTEGER],
            );
        }

        $database->executeStatement(
            "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, team, puzzling_team_id, puzzling_type, puzzlers_count) VALUES (:id, :player, :puzzle, 2400, " . TestClock::SQL_NOW . " - INTERVAL '1 day', " . TestClock::SQL_NOW . " - INTERVAL '1 day', true, false, NULL, :team, 'duo', 2)",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::BLOCKED, 'puzzle' => PuzzleFixture::PUZZLE_500_03, 'team' => $teamId],
        );
        $database->executeStatement('UPDATE player SET estimates_line_up_team_id = :team WHERE id = :id', ['team' => $teamId, 'id' => self::BLOCKED]);
        TestingLogin::asPlayer($browser, self::BLOCKED);

        // [url, server, the part that is the feature's - the blocker's own results elsewhere on a page are not this test's]
        $pages = [
            ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '?estimates=pair', [], '[data-testid="estimate-card-frame"]'],
            ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/line-ups?kind=pair', ['HTTP_TURBO_FRAME' => 'line-up-chooser'], null],
            ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/line-ups?kind=pair&people=1', ['HTTP_TURBO_FRAME' => 'line-up-chooser'], null],
            ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/line-ups?kind=team&people=1', ['HTTP_TURBO_FRAME' => 'line-up-chooser'], null],
            ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/line-ups?kind=pair&people=1', ['HTTP_TURBO_FRAME' => 'line-up-chooser', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: []'], null],
            ['/en/insights/pairs-and-teams/people', ['HTTP_TURBO_FRAME' => 'insights-line-up-people'], null],
            ['/en/estimates-for?puzzle=' . PuzzleFixture::PUZZLE_500_02, ['HTTP_TURBO_FRAME' => 'estimates-for'], null],
            ['/en/estimates-for?all=1', ['HTTP_TURBO_FRAME' => 'estimates-for'], null],
            ['/en/estimates-for?people=1', ['HTTP_TURBO_FRAME' => 'estimates-for'], null],
            ['/en/wish-list/' . self::BLOCKED, [], '[data-testid="estimates-for-control"], [data-testid="estimate-line"]'],
        ];

        // Before the block: the canary sings
        $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/line-ups?kind=pair', server: ['HTTP_TURBO_FRAME' => 'line-up-chooser']);
        self::assertStringContainsString(self::BLOCKER_NAME, (string) $browser->getResponse()->getContent(), 'No canary: the chooser does not list the pair.');

        $this->block();
        $withoutThePair = static function (string $case) use ($browser, $pages, $teamId): void {
            foreach ($pages as [$url, $server, $part]) {
                $crawler = $browser->request('GET', $url, server: $server);
                self::assertResponseIsSuccessful("{$case}: {$url}");
                $content = $part === null
                    ? (string) $browser->getResponse()->getContent()
                    : implode('', $crawler->filter($part)->each(static fn (Crawler $node): string => $node->outerHtml()));
                self::assertStringNotContainsString(self::BLOCKER_NAME, $content, "{$case}: {$url}");
                self::assertStringNotContainsString(self::BLOCKER, $content, "{$case}: {$url}");
                self::assertStringNotContainsString($teamId, $content, "{$case}: {$url}");
            }
        };
        $withoutThePair('solved together before');

        // The same pair put together ahead, nothing solved yet
        $database->executeStatement('DELETE FROM puzzle_solving_time WHERE puzzling_team_id = :team', ['team' => $teamId]);
        $database->executeStatement('UPDATE puzzling_team SET prepared_by_id = :viewer WHERE id = :team', ['viewer' => self::BLOCKED, 'team' => $teamId]);
        $withoutThePair('put together ahead');

        // Chosen in "Choose people…" before the block, never solved together
        $database->executeStatement('DELETE FROM puzzling_team_member WHERE team_id = :team', ['team' => $teamId]);
        $people = EstimatesLineUpPeople::of(self::BLOCKED, [self::BLOCKER]);
        self::assertNotNull($people);
        $database->executeStatement('UPDATE player SET estimates_line_up_team_id = NULL, estimates_line_up_people = :people WHERE id = :id', ['people' => json_encode($people->toStored()), 'id' => self::BLOCKED]);
        $withoutThePair('chosen before the block');

        // The other direction: the viewer blocks
        $database->executeStatement('UPDATE user_block SET blocker_id = blocked_id, blocked_id = blocker_id WHERE blocker_id = :blocker AND blocked_id = :blocked', ['blocker' => self::BLOCKER, 'blocked' => self::BLOCKED]);
        $withoutThePair('chosen, then blocked by the viewer');

        // The canary of the choice itself
        $database->executeStatement('DELETE FROM user_block WHERE blocker_id = :blocked AND blocked_id = :blocker', ['blocker' => self::BLOCKER, 'blocked' => self::BLOCKED]);
        $browser->request('GET', '/en/estimates-for', server: ['HTTP_TURBO_FRAME' => 'estimates-for']);
        self::assertStringContainsString(self::BLOCKER_NAME, (string) $browser->getResponse()->getContent(), 'No canary: the people chosen are not in the sheet.');
    }

    /**
     * "Find results with you" (docs/features/pairs-and-teams/guest-claims.md): the guests of a person the player blocks
     * are not offered, their preview is not found, and nothing on the page names them.
     */
    public function testABlockedPersonsGuestIsNotOfferedToTheBlocker(): void
    {
        $browser = self::createClient();
        // The blocked player saved a pair with a guest "Michael" - the blocker is Michael Johnson
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\AddPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: PlayerFixture::PLAYER_WITH_STRIPE_USER_ID,
            puzzleId: PuzzleFixture::PUZZLE_1500_01,
            competitionId: null,
            time: '01:00:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: ['Michael'],
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        ));
        $preview = '/en/pairs-and-teams/find-me/' . self::BLOCKED . '?guest=' . urlencode('g:michael');

        // Picked by her code: she is neither the blocker's co-member nor favourite in the fixtures
        $page = '/en/pairs-and-teams/find-me?person=' . urlencode('#player4');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $page);
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'No canary: the guest is not offered before the block.');
        $browser->request('GET', $preview);
        self::assertResponseIsSuccessful();

        $this->block();

        $browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is offered a guest of a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is offered a guest of a player they blocked.');
        $browser->request('GET', $preview);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * The librarians of an organization's collection: the team named them itself and has to be able to take them off, so a
     * blocked one stays on the list (BlocklistQueryCoverageTest) - but the card of theirs tells the blocker nothing.
     */
    public function testTheCardOfABlockedLibrarianTellsNothing(): void
    {
        $browser = self::createClient();
        $librarian = PlayerFixture::PLAYER_REGULAR;
        $database = self::getContainer()->get(Connection::class);
        $database->update('collection', ['organization_id' => OrganizationFixture::ORGANIZATION_RIVERBEND], ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
        $database->insert('collection_librarian', ['id' => Uuid::uuid7()->toString(), 'collection_id' => CollectionFixture::COLLECTION_STRIPE_TREFL, 'player_id' => $librarian, 'added_at' => TestClock::sqlParameter()]);
        $openCard = static function () use ($browser): string {
            $card = $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL . '/organization')
                ->filter('[data-testid="organization-collection-librarians"] a[data-player-card]')->attr('data-player-card');
            $browser->request('GET', (string) $card, server: ['HTTP_TURBO_FRAME' => 'player-card']);

            return (string) $browser->getResponse()->getContent();
        };

        TestingLogin::asPlayer($browser, self::BLOCKER);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $openCard(), 'The card names nobody - it is no canary.');
        self::assertResponseIsSuccessful();

        $database->insert('user_block', ['id' => Uuid::uuid7()->toString(), 'blocker_id' => self::BLOCKER, 'blocked_id' => $librarian, 'blocked_at' => TestClock::sqlParameter(), 'source' => 'self']);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $openCard(), 'The blocker is shown the card of a player they blocked.');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Lists that leave a blocked player out and open the player card for everybody else: who earned an achievement, the
     * offers of the marketplace, the favourites of "My activity", the supporters on a profile
     */
    public function testABlockedPlayersCardIsOnNoFurtherList(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->insert('badge', ['id' => Uuid::uuid7()->toString(), 'type' => 'pieces_solved', 'earned_at' => TestClock::sqlParameter(), 'tier' => 1, 'player_id' => self::BLOCKED]);
        $database->executeStatement("UPDATE player SET referral_program_joined_at = " . TestClock::SQL_NOW . " WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);
        $database->insert('referral', ['id' => Uuid::uuid7()->toString(), 'source' => 'link', 'created_at' => TestClock::sqlParameter(), 'updated_at' => TestClock::sqlParameter(), 'affiliate_player_id' => PlayerFixture::PLAYER_REGULAR, 'subscriber_id' => self::BLOCKED]);

        foreach ([self::BLOCKER, self::BYSTANDER] as $follower) {
            $database->executeStatement('UPDATE player SET favorite_players = :favorites WHERE id = :id', ['favorites' => json_encode([self::BLOCKED]), 'id' => $follower]);
        }

        $urls = ['/en/achievements/pieces_solved', '/en/marketplace', '/en/my/activity/2026-10', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR];
        $card = 'data-player-card="/en/puzzler-card/' . self::BLOCKED . '"';

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        foreach ($urls as $url) {
            $browser->request('GET', $url);
            self::assertStringContainsString($card, (string) $browser->getResponse()->getContent(), 'No canary: ' . $url);
        }

        $this->block();
        TestingLogin::asPlayer($browser, self::BLOCKER);
        foreach ($urls as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertStringNotContainsString($card, (string) $browser->getResponse()->getContent(), $url);
        }
    }

    /**
     * The puzzle's card (docs/features/puzzle-card.md): the offers of a seller the viewer blocked are not counted. Their own
     * best time together stays with whom it was, as in their own results (GetPuzzleCardTimes)
     */
    public function testThePuzzlesCardCountsNoOfferOfABlockedSellerAndKeepsTheOwnTimeTogether(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $puzzle = $this->seedPuzzle(500, 'Card canary', $this->seedManufacturer('Card canary brand'));
        $this->seedTime(self::BLOCKER, $puzzle, 2700, new DateTimeImmutable('2025-03-01'), teamId: $this->seedTeam([self::BLOCKER, self::BLOCKED]));
        $database->executeStatement(
            "INSERT INTO sell_swap_list_item (id, player_id, puzzle_id, listing_type, condition, added_at, reserved, published_on_marketplace)
             VALUES (:id, :seller, :puzzle, 'swap', 'like_new', " . TestClock::SQL_NOW . ', false, true)',
            ['id' => Uuid::uuid7()->toString(), 'seller' => self::BLOCKED, 'puzzle' => $puzzle],
        );
        $card = static function (string $viewer) use ($browser, $puzzle): array {
            TestingLogin::asPlayer($browser, $viewer);
            $card = $browser->request('GET', '/en/puzzle-card/' . $puzzle, server: ['HTTP_TURBO_FRAME' => 'puzzle-card']);
            self::assertResponseIsSuccessful();

            return [trim($card->filter('[data-testid="puzzle-card-offers"]')->text()), $card->filter('.puzzle-card-box')->text('')];
        };

        self::assertSame('1 offer', $card(self::BLOCKER)[0], 'No canary: the offer is not counted before the block.');

        $this->block();

        [$offers, $box] = $card(self::BLOCKER);
        self::assertSame('0 offers', $offers);
        self::assertStringContainsString('with ' . self::BLOCKED_NAME, $box);
        self::assertSame('1 offer', $card(self::BYSTANDER)[0]);
    }

    /**
     * "From your wishlist" in the bell (docs/features/quiet-notices.md), told before the block: gone from the list and the number
     */
    public function testAnOfferOfABlockedSellerIsNoLineFromTheWishlist(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $puzzle = $this->seedPuzzle(500, 'Wished canary', $this->seedManufacturer('Wished canary brand'));
        $listing = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO sell_swap_list_item (id, player_id, puzzle_id, listing_type, condition, added_at, reserved, published_on_marketplace)
             VALUES (:id, :seller, :puzzle, 'swap', 'like_new', " . TestClock::SQL_NOW . ', false, true)',
            ['id' => $listing, 'seller' => self::BLOCKED, 'puzzle' => $puzzle],
        );
        $database->insert('wish_list_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::BLOCKER, 'puzzle_id' => $puzzle, 'added_at' => '2026-01-01 12:00:00']);
        $database->executeStatement('UPDATE player SET country = NULL WHERE id = ?', [self::BLOCKER]);
        $database->delete('notification', ['player_id' => self::BLOCKER]);
        self::seedToldOffer(self::BLOCKER, $listing);
        $unread = static fn (): int => self::getContainer()->get(GetNotifications::class)->bellForReader(self::BLOCKER)->aboutYou;
        self::assertSame(1, $unread());
        TestingLogin::asPlayer($browser, self::BLOCKER);

        self::assertStringContainsString('Wished canary', $browser->request('GET', '/en/notifications')->text(), 'No canary: the offer is not told of before the block.');
        $database->executeStatement('UPDATE notification SET read_at = NULL WHERE player_id = ?', [self::BLOCKER]);
        $this->block();

        self::assertSame(0, $unread());
        self::assertStringNotContainsString('Wished canary', $browser->request('GET', '/en/notifications')->text());
    }

    private function block(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideBoardPages(): iterable
    {
        yield 'ladder solo 500' => ['/en/ladder/solo/500-pieces'];
    }

    /**
     * Unfinished results are bottom rows of the puzzle page (docs/features/competitions-management/unfinished-results-plan.md):
     * the blocked player's own and a team they are in, on a puzzle they have no time of - the bystander sees both, the
     * blocker neither.
     */
    /**
     * The event page shows a single round's results inline, and an event of several rounds the latest one's top 3
     * (docs/features/events-page/detail-pages.md "Results on the event page") - the blocked claimer's team is gone from
     * both for the blocker, the bystander sees it
     */
    public function testABlockedPlayersTeamIsNowhereInTheEventPagesResults(): void
    {
        $browser = self::createClient();
        $round = $this->seedTrackerlessEvent(PuzzleFixture::PUZZLE_1500_01);
        $time = $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_1500_01, 'Blocked Corners', 3000, size: 2);
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\ClaimEventResultSlot($time->id->toString(), self::BLOCKED));
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $url = '/en/events/' . self::TRACKERLESS_EVENT_SLUG;

        foreach (['[data-event-results-inline]', '[data-results-preview]'] as $surface) {
            if ($surface === '[data-results-preview]') {
                // A second round, without results: the page shows the top 3 of the first one instead
                $connection->executeStatement(
                    "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug) SELECT :id, competition_id, 'Encore', 30, starts_at + INTERVAL '2 hours', 'encore' FROM competition_round WHERE id = :round",
                    ['id' => Uuid::uuid7()->toString(), 'round' => $round->id->toString()],
                );
            }

            TestingLogin::asPlayer($browser, self::BYSTANDER);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists($surface);
            self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'No canary: the bystander does not see the team - ' . $surface);

            TestingLogin::asPlayer($browser, self::BLOCKER);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'The blocker is shown a player they blocked - ' . $surface);
        }
    }

    /**
     * A relay team's row on its round page (docs/features/event-results-import/solo-and-relays.md §2) - read by the
     * round's own statement, a new listing of people: the blocked claimer's relay team is gone for the blocker.
     */
    public function testABlockedPlayersRelayTeamIsNowhereOnTheRoundPage(): void
    {
        $browser = self::createClient();
        $round = $this->seedTrackerlessEvent(PuzzleFixture::PUZZLE_1500_01, secondPuzzleId: PuzzleFixture::PUZZLE_1500_02);
        [$first] = $this->seedTrackerlessRelay($round, [PuzzleFixture::PUZZLE_1500_01, PuzzleFixture::PUZZLE_1500_02], 'Relay Rockets', 5025, size: 3);
        $this->seedTrackerlessRelay($round, [PuzzleFixture::PUZZLE_1500_01, PuzzleFixture::PUZZLE_1500_02], 'Corner Crew', 5200, size: 3);
        $this->seedTrackerlessRelay($round, [PuzzleFixture::PUZZLE_1500_01, PuzzleFixture::PUZZLE_1500_02], 'Night Owls', 5300, size: 3);
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\ClaimEventResultSlot($first->id->toString(), self::BLOCKED));
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $url = '/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG;

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED_NAME, $content, 'No canary: the bystander does not see the relay team.');
        self::assertStringContainsString('data-player-card="/en/puzzler-card/' . self::BLOCKED . '"', $content, 'No canary: the name opens no card.');
        self::assertStringContainsString('01:23:45', $content);
        self::assertSame([['', ''], ['2:55', '2:55'], ['4:35', '1:40']], self::gaps($browser->getCrawler()), 'No canary: no gaps.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString('01:23:45', $content, 'The blocked player\'s relay team is gone, not just their name.');
        self::assertSame([['', ''], ['1:40', '1:40']], self::gaps($browser->getCrawler()), 'A gap gives away the time of a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED, $content);
    }

    /**
     * Android's personal widget (widget.md "Personal widget") lists the followed puzzlers' newest results as the viewer:
     * a player the viewer blocked is gone from it even while still followed.
     */
    public function testThePersonalWidgetLeavesOutAFollowedPlayerTheViewerBlocked(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $connection->executeStatement(
            'UPDATE player SET favorite_players = json_build_array(:blocked::text, :regular::text) WHERE id = :id',
            ['blocked' => self::BLOCKED, 'regular' => PlayerFixture::PLAYER_REGULAR, 'id' => self::BLOCKER],
        );
        foreach ([[PlayerFixture::PLAYER_REGULAR, 2200], [self::BLOCKED, 1500]] as [$playerId, $seconds]) {
            $connection->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count)
                 VALUES (:id, :player, :puzzle, :seconds, " . TestClock::SQL_NOW . " - INTERVAL '10 minutes', " . TestClock::SQL_NOW . " - INTERVAL '10 minutes', true, false, 'solo', 1)",
                ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'seconds' => $seconds],
            );
        }

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $account = self::getContainer()->get(\SpeedPuzzling\Web\Repository\UserAccountRepository::class)->findByUserId(PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID);
        self::assertNotNull($account);
        $token = self::getContainer()->get(\SpeedPuzzling\Web\Services\Native\NativeWidgetToken::class)->issue($account);
        $browser->restart();

        $browser->request('GET', '/native/widget/me_v1.json', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content, 'No canary: the personal widget names nobody.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The personal widget names a player the viewer blocked.');
        self::assertStringNotContainsString(self::BLOCKED, $content);
    }

    /**
     * The apps' home-screen widget (docs/features/mobile-apps/widget.md) is one anonymous snapshot for everybody - it
     * cannot hide a player from one viewer only, so a player anybody blocked is named for nobody: not for the blocker,
     * not for a bystander, not for a guest. John's solve beside it proves the widget names players at all.
     */
    public function testTheWidgetNamesABlockedPlayerForNobody(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        foreach ([[PlayerFixture::PLAYER_REGULAR, 2200], [self::BLOCKED, 1500]] as [$playerId, $seconds]) {
            $connection->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count)
                 VALUES (:id, :player, :puzzle, :seconds, " . TestClock::SQL_NOW . " - INTERVAL '10 minutes', " . TestClock::SQL_NOW . " - INTERVAL '10 minutes', true, false, 'solo', 1)",
                ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'seconds' => $seconds],
            );
        }

        foreach ([null, self::BYSTANDER, self::BLOCKER] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            $browser->request('GET', '/native/widget/community_v1.json');
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content, 'No canary: the widget names nobody.');
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The widget names a player somebody blocked.');
        }

        // The apps' guest Home shows the same last day (docs/features/mobile-apps/guest-home.md) - guests only, the
        // signed-in go to their hub
        $browser->restart();
        $crawler = $browser->request('GET', '/native/en/welcome');
        self::assertResponseIsSuccessful();
        $today = $crawler->filter('[data-testid="community-today"]')->text();
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $today, 'No canary: the guest Home names nobody.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $today, 'The guest Home names a player somebody blocked.');

        // The web homepage's "Today in the community" is the same snapshot (docs/features/homepage.md) - for a guest at
        // the domain root, and for the signed-in on a locale path (the root sends them to their hub)
        foreach ([[null, '/'], [self::BYSTANDER, '/cs'], [self::BLOCKER, '/cs']] as [$viewer, $url]) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $today = $crawler->filter('[data-testid="community-today"]')->text();
            self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $today, 'No canary: the homepage names nobody.');
            self::assertStringNotContainsString(self::BLOCKED_NAME, $today, 'The homepage names a player somebody blocked.');
        }
    }

    /**
     * The apps' top-bar badges (docs/features/mobile-apps/native-chrome.md "Top bar") count unread messages like the web
     * header: a blocked player's messages never light the blocker's Messages badge - neither on the page nor in the
     * foreground refresh. The blocker's unread messages all come from the blocked player (fixtures).
     */
    public function testABlockedPlayersMessagesAreNoUnreadBadgeInTheApps(): void
    {
        $browser = self::createClient();
        $app = ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button auth-state top-bar nav-badges]'];
        TestingLogin::asPlayer($browser, self::BLOCKER);

        $hub = $browser->request('GET', '/en/hub', server: $app);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, (int) $hub->filter('#native-nav-badge-messages')->attr('value'), 'No canary: the blocker has no unread messages.');

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        $hub = $browser->request('GET', '/en/hub', server: $app);
        self::assertResponseIsSuccessful();
        self::assertSame('0', $hub->filter('#native-nav-badge-messages')->attr('value'), 'The blocked player\'s messages light the badge.');

        $browser->request('GET', '/native/unread-counts', server: $app);
        self::assertResponseIsSuccessful();
        /** @var array{messages: int} $counts */
        $counts = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(0, $counts['messages'], 'The foreground refresh counts the blocked player\'s messages.');
    }

    /**
     * A message request counts on the Messages badge (web header + apps) - but never one from a player the recipient
     * blocked, like the request list. Fixture: WITH_STRIPE's pending request to REGULAR.
     */
    public function testABlockedPlayersMessageRequestIsNoUnreadBadge(): void
    {
        $browser = self::createClient();
        $app = ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button auth-state top-bar nav-badges]'];
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $before = (int) $browser->request('GET', '/en/hub', server: $app)->filter('#native-nav-badge-messages')->attr('value');
        self::assertGreaterThan(0, $before, 'No canary: the request does not count.');

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        self::assertSame($before - 1, (int) $browser->request('GET', '/en/hub', server: $app)->filter('#native-nav-badge-messages')->attr('value'), 'A blocked player\'s request lights the badge.');
        $web = $browser->request('GET', '/en/hub');
        self::assertSame((string) ($before - 1), trim($web->filter('#unread-badge-container .navbar-tool-label')->text()), 'The web header counts a blocked player\'s request.');
    }

    /**
     * Artist pages (docs/features/artists/README.md "P6"): "On MySpeedPuzzling:" names the page's maintainers - the
     * blocked one is gone for the blocker.
     */
    public function testABlockedMaintainerIsNowhereOnTheArtistPage(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            'INSERT INTO artist_maintainer (id, artist_id, player_id, since) VALUES (:id, :artist, :player, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'artist' => ArtistFixture::ARTIST_CLARA, 'player' => self::BLOCKED],
        );
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $url = '/en/puzzle/artist/' . ArtistFixture::ARTIST_CLARA_SLUG;

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED_NAME, $content, 'No canary: the bystander does not see the maintainer.');
        self::assertStringContainsString('data-player-card="/en/puzzler-card/' . self::BLOCKED . '"', $content, 'No canary: the name opens no card.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
    }

    /**
     * "Solved in relax mode" after the puzzle page's leaderboard (docs/features/relax-solves.md): the blocked player's own
     * relax solve and a pair they are in - the bystander sees both, the blocker neither, not even counted on the link
     */
    public function testBlockedPlayersRelaxSolvesAreNowhereOnThePuzzlePage(): void
    {
        $browser = self::createClient();
        $puzzle = PuzzleFixture::PUZZLE_500_05;

        $this->seedRelaxSolve(self::BLOCKED, $puzzle);
        $this->seedRelaxSolve(self::BYSTANDER, $puzzle, puzzlers: [self::BYSTANDER, self::BLOCKED]);
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        foreach (['solo', 'duo'] as $category) {
            foreach ([self::BYSTANDER => true, self::BLOCKER => false] as $viewer => $sees) {
                TestingLogin::asPlayer($browser, $viewer);
                $component = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => $puzzle, 'piecesCount' => 500, 'category' => $category], $browser);
                $component->setRouteLocale('en');
                $html = $component->render()->toString();

                if ($sees) {
                    self::assertStringContainsString(self::BLOCKED_NAME, $html, "No canary: the bystander does not see the {$category} relax solve.");
                    self::assertStringContainsString('data-testid="relax-row"', $html);
                } else {
                    self::assertStringNotContainsString(self::BLOCKED, $html, 'The blocker is shown a player they blocked.');
                    self::assertStringNotContainsString(self::BLOCKED_NAME, $html, 'The blocker is shown a player they blocked.');
                    self::assertStringNotContainsString('data-testid="relax-row"', $html);
                }
            }
        }
    }

    /**
     * The place in the viewer's card on the puzzle page (docs/features/puzzle-page.md "My card first") is counted before the
     * filters, on its own: a blocked player is in neither number, whatever filter is on
     */
    public function testABlockedPlayerIsNotCountedInTheViewersPlaceOnThePuzzlePage(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $puzzle = PuzzleFixture::PUZZLE_1000_04;
        // The blocked player first, five others, then the two viewers. Only they and the viewers have a first try
        $this->seedSoloTime($puzzle, self::BLOCKED, 1000, firstAttempt: true);
        $this->seedSoloSolvers($puzzle, 5);
        $this->seedSoloTime($puzzle, self::BLOCKER, 6000, firstAttempt: true);
        $this->seedSoloTime($puzzle, self::BYSTANDER, 6001, firstAttempt: true);
        $connection->executeStatement(
            "INSERT INTO membership (id, player_id, created_at, granted_until) VALUES (:id, :player, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . " + INTERVAL '1 year')",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::BLOCKER],
        );
        $this->block();

        foreach ([self::BLOCKER => ['#6 of 7', '2 times'], self::BYSTANDER => ['#8 of 8', '3 times']] as $viewer => [$place, $filtered]) {
            TestingLogin::asPlayer($browser, $viewer);
            $component = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => $puzzle, 'piecesCount' => 1000], $browser);
            $component->setRouteLocale('en');
            self::assertSame($place, $component->render()->crawler()->filter('[data-testid="my-rank"]')->text(), $viewer);

            $firstTries = $component->set('onlyFirstTries', true)->render()->crawler();
            self::assertSame($filtered, $firstTries->filter('[data-testid="times-title"]')->text(), $viewer);
            self::assertSame($place, $firstTries->filter('[data-testid="my-rank"]')->text(), "{$viewer}: the place is counted before the filter, over the same people");
        }
    }

    /**
     * The rows a tap on "Show more" or on the gap row brings on the puzzle page (PuzzleTimesRowsController), the unfinished
     * ones after the last of them included
     */
    public function testABlockedPlayerIsNowhereInTheRowsThePuzzlePageAdds(): void
    {
        $browser = self::createClient();
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 3);
        $this->seedSoloTime(PuzzleFixture::PUZZLE_1000_04, self::BLOCKED, 6000);
        $this->seedSoloTime(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_REGULAR, 6000);
        $this->seedSoloTime(PuzzleFixture::PUZZLE_9000, self::BYSTANDER, 6001);
        $this->seedUnfinishedResult(self::BLOCKED, PuzzleFixture::PUZZLE_9000, 321);
        $this->block();

        foreach ([self::BYSTANDER => true, self::BLOCKER => false] as $viewer => $sees) {
            TestingLogin::asPlayer($browser, $viewer);

            foreach ([PuzzleFixture::PUZZLE_1000_04, PuzzleFixture::PUZZLE_9000] as $puzzle) {
                $rows = PuzzleTimesOnScreen::rowsAfterTheFirst($browser, $puzzle);
                self::assertStringContainsString('id="leaderboard-row-', $rows, 'No rows, no canary.');
                self::assertSame($sees, str_contains($rows, self::BLOCKED_NAME), $viewer);
                self::assertSame($sees, str_contains($rows, self::BLOCKED), $viewer);
            }
        }
    }

    public function testBlockedPlayersUnfinishedResultsAreNowhereOnThePuzzlePage(): void
    {
        $browser = self::createClient();
        $puzzle = PuzzleFixture::PUZZLE_500_05;
        $url = '/en/puzzle/' . $puzzle;

        $this->seedUnfinishedResult(self::BLOCKED, $puzzle, 321);
        $this->seedUnfinishedResult(self::BYSTANDER, $puzzle, 432, puzzlers: [self::BYSTANDER, self::BLOCKED, 'Rita Guest']);
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED_NAME, $content, 'No canary: the bystander does not see the unfinished result.');
        self::assertStringContainsString('321 / 500', $content);

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString('321 / 500', $content);

        // The team tab: the bystander's team with the blocked player
        foreach ([self::BYSTANDER => true, self::BLOCKER => false] as $viewer => $sees) {
            TestingLogin::asPlayer($browser, $viewer);
            $teams = $this->createLiveComponent('PuzzleTimes', ['puzzleId' => $puzzle, 'piecesCount' => 500, 'category' => 'group'], $browser);
            $teams->setRouteLocale('en');
            $html = $teams->render()->toString();
            self::assertSame($sees, str_contains($html, self::BLOCKED_NAME));
            self::assertSame($sees, str_contains($html, '432 / 500'));
        }
    }

    /**
     * Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Blocks (both ways)"): the blocked player's tip and question
     * are nowhere for the blocker (puzzle page, Q&A page), a bystander sees them; a question is never routed across a
     * block either way.
     */
    public function testABlockedPlayersTipsAndQuestionsAreNowhereForTheBlockerAndNeverRoutedAcrossTheBlock(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);

        try {
            $browser = self::createClient();
            $connection = self::getContainer()->get(Connection::class);
            $puzzle = PuzzleFixture::PUZZLE_1000_02;
            $origin = ['HTTP_ORIGIN' => 'http://localhost'];
            $connection->executeStatement(
                "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
                ['blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
            );

            // The blocker solved the puzzle too (their TIME_18 moved onto it): routing must still never cross the block
            $connection->executeStatement('UPDATE puzzle_solving_time SET puzzle_id = :puzzle WHERE id = :time', ['puzzle' => $puzzle, 'time' => PuzzleSolvingTimeFixture::TIME_18]);

            // The blocked player solved PUZZLE_1000_02: a tip and a question
            TestingLogin::asPlayer($browser, self::BLOCKED);
            $browser->request('POST', '/en/puzzle/' . $puzzle . '/tip', ['_token' => 'csrf-token', 'text' => 'Tip of the blocked player', 'language' => 'en'], server: $origin);
            self::assertResponseStatusCodeSame(303);
            $browser->request('POST', '/en/puzzle/' . $puzzle . '/questions/ask', ['_token' => 'csrf-token', 'text' => 'Question of the blocked player', 'language' => 'en'], server: $origin);
            self::assertResponseStatusCodeSame(303);

            TestingLogin::asPlayer($browser, self::BYSTANDER);
            $browser->request('GET', '/en/puzzle/' . $puzzle);
            self::assertStringContainsString('Tip of the blocked player', (string) $browser->getResponse()->getContent(), 'A bystander does not see the tip - it is no canary.');

            TestingLogin::asPlayer($browser, self::BLOCKER);
            foreach (['/en/puzzle/' . $puzzle, '/en/puzzle/' . $puzzle . '/tips-and-questions?kind=tips', '/en/puzzle/' . $puzzle . '/tips-and-questions?kind=questions'] as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful();
                $content = (string) $browser->getResponse()->getContent();
                self::assertStringNotContainsString('Tip of the blocked player', $content, $url);
                self::assertStringNotContainsString('Question of the blocked player', $content, $url);
                self::assertStringNotContainsString(self::BLOCKED_NAME, $content, $url);
            }

            $asked = $connection->fetchFirstColumn('SELECT player_id::text FROM puzzle_question_ask');
            self::assertNotContains(self::BLOCKER, $asked);

            // "Your questions and tips": an ask that reached the blocker before the block (routing never crosses one
            // after it) leaves their "Asked to you" - the bystander, asked the same way, still has it
            $blockedQuestion = $connection->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question' AND player_id = :p", ['p' => self::BLOCKED]);
            self::assertIsString($blockedQuestion);
            foreach ([self::BLOCKER, self::BYSTANDER] as $receiver) {
                $connection->executeStatement(
                    'INSERT INTO puzzle_question_ask (question_id, player_id, asked_at, wave) VALUES (:q, :p, ' . TestClock::SQL_NOW . ', 1) ON CONFLICT DO NOTHING',
                    ['q' => $blockedQuestion, 'p' => $receiver],
                );
            }
            TestingLogin::asPlayer($browser, self::BYSTANDER);
            $browser->request('GET', '/en/my-questions');
            self::assertStringContainsString('Question of the blocked player', (string) $browser->getResponse()->getContent(), 'The bystander has no ask - it is no canary.');
            TestingLogin::asPlayer($browser, self::BLOCKER);
            $browser->request('GET', '/en/my-questions');
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString('Question of the blocked player', $content, '/en/my-questions');
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, '/en/my-questions');

            // A guest ("As built: the guest view"): the blocked side's answer to the blocker's question is shadowed for
            // guests too (no author exception), a bystander's answer is shown
            $browser->request('POST', '/en/puzzle/' . $puzzle . '/questions/ask', ['_token' => 'csrf-token', 'text' => 'Question of the blocker', 'language' => 'en'], server: $origin);
            self::assertResponseStatusCodeSame(303);
            $question = $connection->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question' AND player_id = :p", ['p' => self::BLOCKER]);
            self::assertIsString($question);
            TestingLogin::asPlayer($browser, self::BLOCKED);
            $browser->request('POST', '/en/puzzle-qa/' . $question . '/answer', ['_token' => 'csrf-token', 'text' => 'Answer of the blocked player'], server: $origin);
            self::assertResponseStatusCodeSame(303);
            TestingLogin::asPlayer($browser, self::BYSTANDER);
            $browser->request('POST', '/en/puzzle-qa/' . $question . '/answer', ['_token' => 'csrf-token', 'text' => 'Answer of the bystander'], server: $origin);
            self::assertResponseStatusCodeSame(303);
            $browser->restart();

            $browser->request('GET', '/en/puzzle/' . $puzzle . '/questions/' . $question);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('Answer of the bystander', $content, 'A guest does not read the question - it is no canary.');
            self::assertStringNotContainsString('Answer of the blocked player', $content);
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content);
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * A page about one player's results (docs/features/puzzle-result-detail.md) does not mask a blocked player -
     * for the blocker it does not exist.
     */
    public function testResultDetailOfABlockedPlayerDoesNotExistForTheBlocker(): void
    {
        $browser = self::createClient();
        // PLAYER_WITH_STRIPE's time on PUZZLE_500_02
        $url = '/en/result/' . PuzzleSolvingTimeFixture::TIME_45_UNBOXED;

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent());

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Result photos shown to others (docs/features/result-photos.md §4): a bystander sees the blocked player's photos
     * on their result - the blocker nowhere (neither the result nor the profile listing it is there for them)
     */
    public function testABlockedPlayersResultPhotosAreNowhereForTheBlocker(): void
    {
        $browser = self::createClient();
        $timeId = PuzzleSolvingTimeFixture::TIME_45_UNBOXED;
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/blocked/shown-cover.jpg' WHERE id = :id", ['id' => $timeId]);
        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')', ['id' => $timeId]);
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        // The puzzle page's "N player photos" link and its "See all" grid (phase 3)
        $puzzleId = $connection->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertIsString($puzzleId);
        $photoSurfaces = static function (KernelBrowser $browser) use ($puzzleId): array {
            $pages = [];
            foreach (['puzzle page' => '/en/puzzle/' . $puzzleId, 'photos grid' => '/en/puzzle/' . $puzzleId . '/photos'] as $surface => $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful($url);
                $pages[$surface] = (string) $browser->getResponse()->getContent();
            }

            return $pages;
        };

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('shown-cover.jpg', (string) $browser->getResponse()->getContent(), 'The photo is not shown to anyone - it is no canary.');
        $seen = $photoSurfaces($browser);
        self::assertStringContainsString('data-testid="result-photos-link"', $seen['puzzle page'], 'No canary: the bystander gets no photos link.');
        self::assertStringContainsString('shown-cover.jpg', $seen['photos grid'], 'No canary: the grid shows no photo.');
        $browser->request('GET', '/en/player-profile/' . self::BLOCKED);
        self::assertStringContainsString('shown-cover.jpg', (string) $browser->getResponse()->getContent(), 'No canary: the profile\'s photo row shows no photo.');
        $browser->request('GET', '/en/player-results/' . self::BLOCKED);
        self::assertResponseIsSuccessful('No canary: the bystander does not get the results.');
        $browser->request('GET', '/en/player-result-rows/' . self::BLOCKED . '?offset=0');
        self::assertResponseIsSuccessful('No canary: the bystander does not get the next results.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseStatusCodeSame(404);
        // The profile and the results it is in are not there for the blocker either
        foreach (['/en/player-profile/', '/en/player-results/', '/en/player-result-rows/', '/en/activity-calendar/'] as $page) {
            $browser->request('GET', $page . self::BLOCKED);
            self::assertResponseStatusCodeSame(404, $page);
        }
        $browser->request('GET', '/en/player-profile/' . self::BLOCKED . '/photos');
        self::assertResponseStatusCodeSame(404);

        foreach ($photoSurfaces($browser) as $surface => $content) {
            self::assertStringNotContainsString('shown-cover.jpg', $content, $surface);
            self::assertStringNotContainsString(self::BLOCKED, $content, $surface);
        }
    }

    /**
     * An event's Photos page (docs/features/galleries.md §3.3, E1): John's shared finish at WJPC 2024 is on it for a
     * bystander, never for a player who blocked him
     */
    public function testABlockedPlayersFinishIsNowhereOnTheEventsPhotosPage(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/blocked/event-finish.jpg' WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_09]);
        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')', ['id' => PuzzleSolvingTimeFixture::TIME_09]);
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );
        $url = '/en/events/wjpc-2024/photos';

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertStringContainsString('event-finish.jpg', (string) $browser->getResponse()->getContent(), 'No canary: the page shows no photo.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('event-finish.jpg', (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, (string) $browser->getResponse()->getContent());
    }

    /**
     * A Community upload (docs/features/galleries.md §3.3, E3): the blocked player's photo at WJPC 2024 is on the page for
     * a bystander, never for a player in a block relation with him - either way -, and the event's team (the admin) sees it
     * in its manage mode credited "A puzzler", with no id of his anywhere
     */
    public function testABlockedPlayersUploadIsNowhereEitherWayAndMaskedForTheTeam(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $photoId = \SpeedPuzzling\Web\Tests\EventPhotoSeeding::community($connection, \SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture::COMPETITION_WJPC_2024, self::BLOCKED);
        $path = \SpeedPuzzling\Web\Tests\EventPhotoSeeding::pathOf($connection, $photoId);
        $url = '/en/events/wjpc-2024/photos?view=community';

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', $url);
        self::assertStringContainsString($path, (string) $browser->getResponse()->getContent(), 'No canary: the bystander sees no upload.');
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent());
        self::assertStringContainsString('data-player-card="/en/puzzler-card/' . self::BLOCKED . '"', (string) $browser->getResponse()->getContent());

        // The viewer blocked him
        $this->block();
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($path, (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString(self::BLOCKED, (string) $browser->getResponse()->getContent());

        // He blocked the viewer
        $connection->executeStatement('DELETE FROM user_block');
        \SpeedPuzzling\Web\Tests\EventPhotoSeeding::block($connection, self::BLOCKED, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertStringNotContainsString($path, (string) $browser->getResponse()->getContent());

        // The event's team in a block relation with him: listed, masked, no id - so it can still hide it
        \SpeedPuzzling\Web\Tests\EventPhotoSeeding::block($connection, self::BYSTANDER, self::BLOCKED);
        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString($path, $content);
        self::assertStringContainsString('data-testid="event-photos-upload-masked"', $content);
        self::assertStringNotContainsString(self::BLOCKED, $content);
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content);
    }

    /**
     * "Block this player" on a Community upload credited "A puzzler" (docs/features/galleries.md §4.3, E3): the blocker's
     * blocklist - its page and the settings - names nothing that ties the photo to a player: a masked row with no name,
     * no code and no id (Unblock goes by the block's own id). Control: a public player they block keeps their code.
     * Unblock from the masked row lifts the block.
     */
    public function testBlockingAMaskedUploaderLeavesNeitherIdNorCodeOnTheBlocklist(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $stranger = PlayerFixture::PLAYER_WITH_STRIPE;
        \SpeedPuzzling\Web\Tests\EventPhotoSeeding::community($connection, \SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture::COMPETITION_WJPC_2024, PlayerFixture::PLAYER_PRIVATE);
        \SpeedPuzzling\Web\Tests\EventPhotoSeeding::block($connection, $stranger, PlayerFixture::PLAYER_REGULAR);

        TestingLogin::asPlayer($browser, $stranger);
        $crawler = $browser->request('GET', '/en/events/wjpc-2024/photos?view=community');
        $tile = $crawler->filter('[data-testid="event-photos-upload-item"]');
        self::assertCount(1, $tile->filter('[data-testid="event-photos-upload-masked"]'), 'No canary: the stranger sees no masked upload.');
        $browser->submit($tile->filter('[data-testid="event-photos-upload-block"]')->form());
        self::assertTrue(self::getContainer()->get(\SpeedPuzzling\Web\Query\GetUserBlocks::class)->isBlocked($stranger, PlayerFixture::PLAYER_PRIVATE), 'No canary: the block did not happen.');

        foreach (['/en/blocked-users', '/en/settings/privacy'] as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();

            if ($url === '/en/blocked-users') {
                self::assertStringContainsString('data-testid="blocked-player-masked"', $content, "No canary: {$url} lists no masked row");
                self::assertStringContainsString('#PLAYER1', $content, "{$url}: a public player's row keeps their code");
            } else {
                self::assertGreaterThan(1, (int) $crawler->filter('#blocked-players .ns-row-value')->text(), 'No canary: the settings count no blocks');
            }

            self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $content, $url);
            self::assertStringNotContainsStringIgnoringCase('player2', $content, $url);
        }

        $crawler = $browser->request('GET', '/en/blocked-users');
        $row = $crawler->filter('[data-testid="blocked-player-masked"]')->closest('.list-group-item');
        self::assertNotNull($row);
        $browser->submit($row->filter('form')->form());
        self::assertResponseRedirects();
        self::assertFalse(self::getContainer()->get(\SpeedPuzzling\Web\Query\GetUserBlocks::class)->isBlocked($stranger, PlayerFixture::PLAYER_PRIVATE));
        self::assertTrue(self::getContainer()->get(\SpeedPuzzling\Web\Query\GetUserBlocks::class)->isBlocked($stranger, PlayerFixture::PLAYER_REGULAR));
    }

    /**
     * Albums (docs/features/galleries.md §3.2, G2): an album of a blocked player - or of a player who blocked the viewer -
     * is the one 404 page by its link, while a bystander opens it; and a pair with a player the viewer blocked is
     * nowhere in somebody else's album (Michael is on Jane's allow list, so he sees John's pair with her until he blocks
     * her)
     */
    public function testAnAlbumOfABlockedPlayerIsNotThereEitherWayAndAPairWithThemIsNowhereInAnAlbum(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $photo = static function (string $timeId, string $path) use ($connection): void {
            $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => $path, 'id' => $timeId]);
            $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true', ['id' => $timeId]);
        };
        /** @param list<string> $resultIds */
        $album = static function (string $ownerId, array $resultIds) use ($bus, $connection): string {
            $id = Uuid::uuid7()->toString();
            $bus->dispatch(new \SpeedPuzzling\Web\Message\CreateGallery($id, $ownerId, 'Album', null, \SpeedPuzzling\Web\Value\GalleryVisibility::Link, resultIds: $resultIds));
            $token = $connection->fetchOne('SELECT share_token FROM gallery WHERE id = :id', ['id' => $id]);
            self::assertIsString($token);

            return '/en/gallery/' . $token;
        };
        $photo(PuzzleSolvingTimeFixture::TIME_24, 'players/blocked/album-blocked.jpg');
        $photo(PuzzleSolvingTimeFixture::TIME_18, 'players/blocker/album-blocker.jpg');
        $photo(PuzzleSolvingTimeFixture::TIME_12, 'players/p/album-pair.jpg');
        $photo(PuzzleSolvingTimeFixture::TIME_08, 'players/p/album-john.jpg');
        $blockedsAlbum = $album(self::BLOCKED, [PuzzleSolvingTimeFixture::TIME_24]);
        $blockersAlbum = $album(self::BLOCKER, [PuzzleSolvingTimeFixture::TIME_18]);
        $johnsAlbum = $album(PlayerFixture::PLAYER_REGULAR, [PuzzleSolvingTimeFixture::TIME_12, PuzzleSolvingTimeFixture::TIME_08]);
        $this->block();

        // The bystander opens both albums - the canary sings
        TestingLogin::asPlayer($browser, self::BYSTANDER);
        foreach ([$blockedsAlbum => 'album-blocked.jpg', $blockersAlbum => 'album-blocker.jpg'] as $url => $file) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertStringContainsString($file, (string) $browser->getResponse()->getContent(), 'No canary: the album shows no photo.');
        }

        // The blocker does not get the blocked player's album, nor the blocked player the blocker's
        foreach ([[self::BLOCKER, $blockedsAlbum, self::BLOCKED_NAME], [self::BLOCKED, $blockersAlbum, self::BLOCKER_NAME]] as [$viewer, $url, $ownerName]) {
            $browser->getCookieJar()->clear();
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $viewer);
            self::assertStringNotContainsString($ownerName, (string) $browser->getResponse()->getContent());
            self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        }

        // John's album: Michael (the blocker) sees the pair with Jane, his friend, until he blocks her
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $johnsAlbum);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('album-pair.jpg', (string) $browser->getResponse()->getContent(), 'No canary: the friend does not see the pair.');

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => PlayerFixture::PLAYER_PRIVATE],
        );
        $browser->request('GET', $johnsAlbum);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('album-john.jpg', $content, 'John\'s own finish stays');
        self::assertStringNotContainsString('album-pair.jpg', $content, 'A pair with a blocked player in an album');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $content);
    }

    /**
     * Galleries G3 (docs/features/galleries.md §3.2: blocks outrank every choice): a blocked player's albums "On my
     * profile" and "Chosen people" are on no profile row, no `player_galleries` and in no "Shared with you" of the
     * blocker - nor the blocker's for the blocked player -, while a bystander chosen for both has them (a pair with a
     * blocked player inside somebody's album: GetPlayerGalleriesTest, the gallery page's rule)
     */
    public function testAlbumsOfABlockedPlayerAreOnNoProfileRowAndInNoSharedWithYouEitherWay(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $photo = static function (string $timeId, string $path) use ($connection): void {
            $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => $path, 'id' => $timeId]);
            $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true', ['id' => $timeId]);
        };
        /** @param list<string> $chosen */
        $album = static function (string $ownerId, string $title, \SpeedPuzzling\Web\Value\GalleryVisibility $visibility, string $timeId, array $chosen = []) use ($bus): void {
            $id = Uuid::uuid7()->toString();
            $bus->dispatch(new \SpeedPuzzling\Web\Message\CreateGallery($id, $ownerId, $title, null, $visibility, resultIds: [$timeId]));

            foreach ($chosen as $viewerId) {
                $bus->dispatch(new \SpeedPuzzling\Web\Message\ShareGalleryWith($id, $ownerId, $viewerId));
            }
        };
        $photo(PuzzleSolvingTimeFixture::TIME_24, 'players/blocked/row-blocked.jpg');
        $photo(PuzzleSolvingTimeFixture::TIME_18, 'players/blocker/row-blocker.jpg');
        $album(self::BLOCKED, 'Blocked profile album', \SpeedPuzzling\Web\Value\GalleryVisibility::Profile, PuzzleSolvingTimeFixture::TIME_24);
        $album(self::BLOCKED, 'Blocked chosen album', \SpeedPuzzling\Web\Value\GalleryVisibility::Chosen, PuzzleSolvingTimeFixture::TIME_24, [self::BLOCKER, self::BYSTANDER]);
        $album(self::BLOCKER, 'Blocker profile album', \SpeedPuzzling\Web\Value\GalleryVisibility::Profile, PuzzleSolvingTimeFixture::TIME_18);
        $album(self::BLOCKER, 'Blocker chosen album', \SpeedPuzzling\Web\Value\GalleryVisibility::Chosen, PuzzleSolvingTimeFixture::TIME_18, [self::BLOCKED, self::BYSTANDER]);
        $this->block();

        // The bystander chosen by both: every album on both rows and in "Shared with you" - the canary sings
        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/en/my-galleries');
        $shared = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Blocked chosen album', $shared, 'No canary: Shared with you');
        self::assertStringContainsString('Blocker chosen album', $shared, 'No canary: Shared with you');
        $browser->request('GET', '/en/player-profile/' . self::BLOCKED . '/galleries');
        self::assertStringContainsString('Blocked profile album', (string) $browser->getResponse()->getContent(), 'No canary: player_galleries');

        // The blocker: the blocked player's profile pages are not there, nor their chosen album in "Shared with you"
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/player-profile/' . self::BLOCKED . '/galleries');
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', '/en/my-galleries');
        self::assertStringNotContainsString('Blocked chosen album', (string) $browser->getResponse()->getContent());

        // The blocked player: the blocker's profile shows no row (their profile itself stays - the blocker's side only),
        // `player_galleries` lists nothing and "Shared with you" has nothing of the blocker
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, self::BLOCKED);

        foreach (['/en/player-profile/' . self::BLOCKER, '/en/player-profile/' . self::BLOCKER . '/galleries', '/en/my-galleries'] as $url) {
            $browser->request('GET', $url);
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString('Blocker profile album', $content, $url);
            self::assertStringNotContainsString('Blocker chosen album', $content, $url);
            self::assertStringNotContainsString('data-testid="profile-gallery"', $content, $url);
        }
    }

    /**
     * The favorite puzzlers page is the owner's alone, so there is no bystander to compare with: the blocker sees the
     * follower until the block, and never after it.
     */
    public function testFollowerTheOwnerBlocksIsNowhereOnTheFavoritesPage(): void
    {
        $browser = self::createClient();
        $url = '/en/player-favorites/' . self::BLOCKER;
        $database = self::getContainer()->get(Connection::class);

        $database->executeStatement(
            'UPDATE player SET favorite_players = :favorites WHERE id = :id',
            ['favorites' => json_encode([self::BLOCKER]), 'id' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'No canary: the follower is not shown before the block.');
        self::assertStringContainsString('data-player-card="/en/puzzler-card/' . self::BLOCKED . '"', (string) $browser->getResponse()->getContent(), 'No canary: the name opens no card.');

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
    }

    /**
     * Before selling (GetBorrowRequests::openAsksOfPuzzle(), wishlist-availability.md "Before the owner sells it"): who
     * waits to borrow the puzzle is named on "Mark as sold" - never somebody the seller blocks. "Add to sell/swap" is for
     * members and says the same: AskOwnerToLendControllerTest.
     */
    public function testWhoWaitsToBorrowIsNotNamedToASellerWhoBlocksThem(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $now = TestClock::SQL_NOW;
        $request = Uuid::uuid7()->toString();
        $listing = Uuid::uuid7()->toString();
        $listed = PuzzleFixture::PUZZLE_9000;
        $ids = ['blocker' => self::BLOCKER, 'blocked' => self::BLOCKED];

        $database->executeStatement('DELETE FROM sell_swap_list_item WHERE player_id = :blocker AND puzzle_id = :listed', ['blocker' => self::BLOCKER, 'listed' => $listed]);
        $database->executeStatement(
            "INSERT INTO sell_swap_list_item (id, player_id, puzzle_id, listing_type, condition, added_at) VALUES (:id, :blocker, :puzzle, 'swap', 'like_new', {$now})",
            ['id' => $listing, 'blocker' => self::BLOCKER, 'puzzle' => $listed],
        );
        $database->executeStatement(
            "INSERT INTO borrow_request (id, asker_id, owner_id, send_id, created_at, expires_at) VALUES (:id, :blocked, :blocker, :send, {$now}, {$now} + INTERVAL '30 days')",
            [...$ids, 'id' => $request, 'send' => Uuid::uuid7()->toString()],
        );

        $database->executeStatement(
            "INSERT INTO borrow_request_item (id, request_id, asker_id, owner_id, puzzle_id, status) VALUES (:id, :request, :blocked, :blocker, :puzzle, 'waiting')",
            [...$ids, 'id' => Uuid::uuid7()->toString(), 'request' => $request, 'puzzle' => $listed],
        );

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $url = '/en/sell-swap/' . $listing . '/mark-sold';
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED_NAME . ' would like to borrow', (string) $browser->getResponse()->getContent(), 'No canary: nobody is named before the block.');

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, {$now}, 'self')",
            [...$ids, 'id' => Uuid::uuid7()->toString()],
        );

        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'The seller is told of somebody they block.');
    }

    /**
     * The wishlist's "… has it" line and the ask-to-borrow candidates (docs/features/wishlist-availability.md) are only
     * on the list owner's own page, so the canary is the owner before and after blocking a favorite who owns a puzzle.
     */
    public function testFavoriteTheOwnerBlocksIsNoLenderOnTheirWishlist(): void
    {
        $browser = self::createClient();
        $url = '/en/wish-list/' . self::BLOCKER;
        $database = self::getContainer()->get(Connection::class);
        $now = TestClock::SQL_NOW;

        $database->executeStatement(
            "UPDATE player SET favorite_players = (favorite_players::jsonb || jsonb_build_array(:blocked::text))::json WHERE id = :blocker",
            ['blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'public' WHERE id = :id", ['id' => self::BLOCKED]);
        $database->executeStatement(
            "INSERT INTO collection_item (id, added_at, collection_id, player_id, puzzle_id) VALUES (:id, {$now}, NULL, :owner, :puzzle)",
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::BLOCKED, 'puzzle' => PuzzleFixture::PUZZLE_9000],
        );
        $database->executeStatement(
            "INSERT INTO wish_list_item (id, added_at, player_id, puzzle_id) VALUES (:id, {$now}, :player, :puzzle) ON CONFLICT DO NOTHING",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::BLOCKER, 'puzzle' => PuzzleFixture::PUZZLE_9000],
        );

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED_NAME . ' has it', (string) $browser->getResponse()->getContent(), 'No canary: the favorite is not shown before the block.');

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, {$now}, 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'The blocker is offered a player they blocked to borrow from.');
    }

    /**
     * The compare page (docs/features/player-comparison.md) checks visibility on every read: a shared comparison never
     * shows the blocker the player they blocked, and one who was in their line-up before the block turns into a neutral
     * "No longer available" chip - no name, no id.
     */
    public function testComparePageNeverShowsTheBlockerAPlayerTheyBlocked(): void
    {
        $browser = self::createClient();
        $url = '/en/compare?kind=solo&with=p-' . self::BLOCKER . ',p-' . self::BLOCKED;
        $database = self::getContainer()->get(Connection::class);

        foreach ([self::BLOCKER, self::BLOCKED] as $subjectId) {
            $database->executeStatement(
                'INSERT INTO comparison_subject (id, player_id, subject_player_id, added_at) VALUES (:id, :owner, :subject, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'owner' => self::BLOCKER, 'subject' => $subjectId],
            );
        }

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'No canary: the shared comparison does not show the player to anyone.');

        TestingLogin::asPlayer($browser, self::BLOCKER);

        foreach ([$url, '/en/compare?kind=solo'] as $blockerUrl) {
            $crawler = $browser->request('GET', $blockerUrl);
            self::assertResponseIsSuccessful();
            // The layout echoes the URL the blocker typed (language links, feedback) - the page itself must not know them
            $content = $crawler->filter('[data-testid="comparison"]')->outerHtml();
            self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
            self::assertStringNotContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'The blocker is shown a player they blocked.');
        }

        self::assertSelectorExists('[data-testid="comparison-chip-unavailable"]');
    }

    /**
     * The partner card's faces on an event page (docs/features/partner-finder.md "Part B"): the blocked player's open
     * listing still counts, but they are no face for the blocker
     */
    public function testBlockedPlayerIsNoFaceOnThePartnerCard(): void
    {
        $browser = self::createClient();
        $url = '/en/events/' . PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN_SLUG;
        $database = self::getContainer()->get(Connection::class);

        // The blocked player's listing open again; the blocker (going) not listed, so the card shows them faces
        $database->executeStatement(
            'UPDATE partner_listing SET closed_at = NULL, closed_reason = NULL WHERE id = :id',
            ['id' => PartnerFinderFixture::LISTING_STRIPE_CLOSED],
        );
        $database->executeStatement(
            "UPDATE partner_listing SET closed_at = " . TestClock::SQL_NOW . ", closed_reason = 'withdrawn' WHERE id = :id",
            ['id' => PartnerFinderFixture::LISTING_FAVORITES_TEAM],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED_NAME, $crawler->filter('[data-testid="partner-card"]')->html(), 'No canary: no face on the card.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-testid="partner-card"]');
        self::assertCount(1, $card);
        self::assertCount(1, $card->filter('.face-stack-face'), 'only the other listed puzzler');
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
    }

    /**
     * The other direction on the event page (docs/features/partner-finder.md D5): the card agrees with the finder page,
     * which hides the listing of whoever blocks the viewer - so the blocked viewer gets neither the blocker's face nor a
     * count one higher than the rows they can see there
     */
    public function testBlockedViewerSeesNeitherFaceNorCountOfTheBlockerOnThePartnerCard(): void
    {
        $browser = self::createClient();
        $eventUrl = '/en/events/' . PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN_SLUG;
        $finderUrl = $eventUrl . '/partners';
        $blockersListing = 'partner-listing-row-' . PartnerFinderFixture::LISTING_FAVORITES_TEAM;

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        // Two open listings: PLAYER_REGULAR's pair and the blocker's team
        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $crawler = $browser->request('GET', $eventUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKER_NAME, $crawler->filter('[data-testid="partner-card"]')->html(), 'No canary: the blocker is no face on the card.');
        self::assertSame('2', trim($crawler->filter('.pf-find-count')->text()), 'No canary: the count is not shown.');

        TestingLogin::asPlayer($browser, self::BLOCKED);
        $crawler = $browser->request('GET', $eventUrl);
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('[data-testid="partner-card"]');
        self::assertCount(1, $card);
        self::assertStringNotContainsString(self::BLOCKER_NAME, $card->html(), 'The blocked viewer is shown the face of who blocks them.');
        self::assertCount(1, $card->filter('.face-stack-face'), 'only the other listed puzzler');
        self::assertSame('1', trim($crawler->filter('.pf-find-count')->text()), 'The count tells the blocked viewer about a listing they cannot see.');

        $browser->request('GET', $finderUrl);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString($blockersListing, $content, 'The blocked viewer is shown the listing of who blocks them.');
        self::assertStringContainsString('partner-listing-row-' . PartnerFinderFixture::LISTING_REGULAR_PAIR, $content);
    }

    /**
     * A round's published official results (docs/features/competitions-management/official-results.md): the row of a
     * player the viewer blocked is not there - by the organiser's name neither - and nobody behind it moves up a place.
     */
    public function testBlockedPlayerIsNowhereInPublishedOfficialResults(): void
    {
        $browser = self::createClient();
        $url = '/en/events/results-cup/results/group-a';
        $database = self::getContainer()->get(Connection::class);

        // "Ben Steady", tied second in Group A, is the blocked player
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_BEN],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED, $content, 'No canary: the official results do not link the player.');
        self::assertStringContainsString('Ben Steady', $content);

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString('Ben Steady', $content, 'The blocker is shown a player they blocked.');
        self::assertSame(['1', '2', '4'], $crawler->filter('[data-official-results] tbody tr')->each(
            static fn (Crawler $row): string => (string) $row->attr('data-official-rank'),
        ));
    }

    /**
     * One division of a round's published official results (`?division=`, shared-puzzles-and-divisions.md D5): the
     * blocked player's row is not there either, and the division ranks of everybody else stay (A13).
     */
    public function testBlockedPlayerIsNowhereInOneDivisionOfPublishedOfficialResults(): void
    {
        $browser = self::createClient();
        $url = '/en/events/results-cup/results/group-a?division=S';
        $database = self::getContainer()->get(Connection::class);

        // "Ben Steady" and "Cara Tied" (tied second) are Seniors; Ben is the blocked player
        $division = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO competition_division (id, competition_id, name, short_name, position, created_at) VALUES (:id, :competition, 'Senior 55+', 'S', 0, " . TestClock::SQL_NOW . ')',
            ['id' => $division, 'competition' => OfficialResultsFixture::COMPETITION_RESULTS_CUP],
        );
        $database->executeStatement(
            'INSERT INTO competition_round_division (id, round_id, division_id) VALUES (:id, :round, :division)',
            ['id' => Uuid::uuid7()->toString(), 'round' => OfficialResultsFixture::ROUND_GROUP_A, 'division' => $division],
        );
        $database->executeStatement(
            'UPDATE competition_participant_round SET division_id = :division WHERE id IN (:ben, :cara)',
            ['division' => $division, 'ben' => OfficialResultsFixture::ENTRY_A_BEN, 'cara' => OfficialResultsFixture::ENTRY_A_CARA],
        );
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_BEN],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED, $content, 'No canary: the division\'s official results do not link the player.');
        self::assertStringContainsString('Ben Steady', $content);

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString('Ben Steady', $content, 'The blocker is shown a player they blocked.');
        self::assertSame(['1'], $crawler->filter('[data-official-results] tbody tr')->each(
            static fn (Crawler $row): string => (string) $row->attr('data-official-division-rank'),
        ));
    }

    /**
     * A `pick` round's published official results (competition toolkit A5): the blocked player's row with its chosen
     * puzzles is not there either - the chips ride on the row the blocklist drops (OfficialEntrantsView).
     */
    public function testBlockedPlayerIsNowhereInAPickRoundsPublishedOfficialResults(): void
    {
        $browser = self::createClient();
        $url = '/en/events/results-cup/results/group-b';
        $database = self::getContainer()->get(Connection::class);
        $roundPuzzleId = $database->fetchOne('SELECT id FROM competition_round_puzzle WHERE round_id = :round', ['round' => OfficialResultsFixture::ROUND_GROUP_B]);

        // "Hugo Slow", second in Group B - a pick-one round where everybody chose its one puzzle - is the blocked player
        $database->executeStatement(
            "UPDATE competition_round SET puzzle_format = 'pick', puzzles_to_solve = 1, results_published_at = " . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => OfficialResultsFixture::ROUND_GROUP_B],
        );
        $database->executeStatement(
            'UPDATE competition_participant_round SET result_puzzles = :puzzles WHERE round_id = :round',
            ['puzzles' => json_encode([['roundPuzzleId' => $roundPuzzleId, 'done' => true]], JSON_THROW_ON_ERROR), 'round' => OfficialResultsFixture::ROUND_GROUP_B],
        );
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_HUGO],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED, $content, 'No canary: the official results do not link the player.');
        self::assertStringContainsString('Hugo Slow', $content);
        self::assertCount(3, $crawler->filter('[data-official-results] [data-official-entry-puzzles]'), 'No canary: the rows show no chosen puzzles.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString('Hugo Slow', $content, 'The blocker is shown a player they blocked.');
        self::assertSame(['1', '3'], $crawler->filter('[data-official-results] tbody tr')->each(
            static fn (Crawler $row): string => (string) $row->attr('data-official-rank'),
        ));
        self::assertCount(2, $crawler->filter('[data-official-results] [data-official-entry-puzzles]'));
        self::assertSame([['', ''], ['18:20', '18:20']], self::gaps($crawler->filter('[data-official-results]')), 'A gap gives away the time of a player they blocked.');
    }

    /**
     * Behind the fastest and behind the one above, row by row
     *
     * @return list<list<string>>
     */
    private static function gaps(Crawler $list): array
    {
        return $list->filter('tbody tr')->each(static fn (Crawler $row): array => $row->filter('.times-gap')->each(static fn (Crawler $gap): string => $gap->text()));
    }

    /**
     * A challenge's ranking of a back-to-back block (real events W4, `?challenge=`): "Hugo Slow" - first in challenge 1
     * (SolveAllBlockSetup) - is the blocked player; he is not there for the blocker, everybody else keeps the
     * challenge's places (ranked over every entry, the hidden row dropped after).
     */
    public function testBlockedPlayerIsNowhereInAChallengeRanking(): void
    {
        $browser = self::createClient();
        $url = '/en/events/results-cup/results/group-b?challenge=1';
        $database = self::getContainer()->get(Connection::class);
        SolveAllBlockSetup::seed($database);
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_HUGO],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $ranks = static fn (Crawler $crawler): array => $crawler->filter('[data-official-challenge] tbody tr')->each(
            static fn (Crawler $row): string => (string) $row->attr('data-official-challenge-rank'),
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED, $content, 'No canary: the challenge ranking does not link the player.');
        self::assertStringContainsString('Hugo Slow', $content);
        self::assertSame(['1', '2', '3'], $ranks($crawler), 'No canary: no challenge ranking.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString('Hugo Slow', $content, 'The blocker is shown a player they blocked.');
        self::assertSame(['2', '3'], $ranks($crawler));
        // Nobody they see is faster: a gap would tell them the hidden time
        self::assertSame([['', ''], ['5:00', '5:00']], self::gaps($crawler->filter('[data-official-challenge]')), 'A gap gives away the time of a player they blocked.');
    }

    /**
     * The public standings (competition toolkit A7): the blocked player's row - solo, or a pair with them - is not there
     * for the blocker, and everybody else keeps the standing's places (ranked over every entrant, hidden rows dropped
     * after that, like the round page). Group B (not published) counts for nobody.
     */
    public function testBlockedPlayerIsNowhereInAPublicStanding(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        PublishedStanding::insert($database, $cup, 'overall-solo', 'Overall solo', 'solo', [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B]);
        PublishedStanding::insert($database, $cup, 'overall-pairs', 'Overall pairs', 'duo', [OfficialResultsFixture::ROUND_PAIRS]);
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_PAIRS]);
        // "Ben Steady", tied second in Group A and half of the Puzzle Sharks, is the blocked player
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_BEN],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $solo = '/en/events/results-cup/standings/overall-solo';
        $pairs = '/en/events/results-cup/standings/overall-pairs';

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $crawler = $browser->request('GET', $solo);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED, $content, 'No canary: the standing does not link the player.');
        self::assertStringContainsString('Ben Steady', $content);
        self::assertSame(['1', '2', '2', '4'], $crawler->filter('[data-standing-row]')->each(static fn (Crawler $row): string => (string) $row->attr('data-standing-rank')));
        $browser->request('GET', $pairs);
        self::assertStringContainsString('Puzzle Sharks', (string) $browser->getResponse()->getContent(), 'No canary: the pairs standing does not list the pair.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $solo);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString('Ben Steady', $content, 'The blocker is shown a player they blocked.');
        self::assertSame(['1', '2', '4'], $crawler->filter('[data-standing-row]')->each(static fn (Crawler $row): string => (string) $row->attr('data-standing-rank')));
        $browser->request('GET', $pairs);
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('Puzzle Sharks', $content, 'The blocker is shown a pair with a player they blocked.');
        self::assertStringNotContainsString('Ben Steady', $content);
    }

    /**
     * The final classification across the bracket (`stages`, competition toolkit v2 S5): the blocked player's row is not
     * there for the blocker - neither among the qualified nor in the groups - and everybody else keeps the number across
     * the stages (hidden after numbering).
     */
    public function testBlockedPlayerIsNowhereInAStagesStanding(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        DeclaredAdvancementStep::insert($database, $cup, [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B], [OfficialResultsFixture::ROUND_FINAL], qualifyCount: 2);
        PublishedStanding::insert($database, $cup, 'classification', 'Classification', 'solo', [], mode: 'stages', numberedAcrossStages: true);
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_GROUP_B]);
        // "Ben Steady", qualified from Group A, and "Cara Tied", out there - the blocked player is Cara
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_CARA],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $url = '/en/events/results-cup/standings/classification';
        $ranks = static fn (Crawler $crawler): array => $crawler->filter('[data-standing-row]')->each(static fn (Crawler $row): string => (string) $row->attr('data-standing-rank'));

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED, $content, 'No canary: the classification does not link the player.');
        // Anna, Ben, Gina, Hugo qualified for the final (no number yet), then Cara 5, Ivan 6, Dan 7
        self::assertSame(['', '', '', '', '5', '6', '7'], $ranks($crawler));

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString('Cara Tied', $content, 'The blocker is shown a player they blocked.');
        self::assertSame(['', '', '', '', '6', '7'], $ranks($crawler));
    }

    /**
     * The table fragment of the public standing page (`public_standing_table`, competition toolkit v2 S4) - what an open
     * page swaps in after a standings signal: the page's own rules per signed-in viewer, while guests share one cached
     * render. The blocker asking first must not leave his view for the guests, nor the guests' for him.
     */
    public function testTheStandingTableFragmentAppliesTheBlocklistLikeThePage(): void
    {
        $browser = self::createClient();
        // The guests' render is cached per generation: one kernel and a pool a reset does not empty, as on production
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('s4_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/standing-table-canary')));
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $standingId = PublishedStanding::insert($database, $cup, 'overall-solo', 'Overall solo', 'solo', [OfficialResultsFixture::ROUND_GROUP_A]);
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_BEN],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $fragment = '/en/standing-table/' . $standingId;

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $fragment);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('Ben Steady', $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertSame(['1', '2', '4'], $crawler->filter('[data-standing-row]')->each(static fn (Crawler $row): string => (string) $row->attr('data-standing-rank')));

        $browser->restart();
        $browser->request('GET', $fragment);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ben Steady', (string) $browser->getResponse()->getContent(), 'No canary (or the blocker\'s view was cached for the guests): the fragment does not list him.');

        // The guests' cached render never reaches him
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $fragment);
        self::assertStringNotContainsString('Ben Steady', (string) $browser->getResponse()->getContent(), 'The blocker is given the guests\' cached fragment.');
    }

    /**
     * **Documented exemption: the public standing JSON** (`public_standing_state`, competition toolkit v2 S1,
     * displays-standings.md §6). It is the guest snapshot, shared by everybody - overlays, big screens, stream tools - on
     * the stateless firewall, so no viewer's blocklist can apply; the guest snapshot ignores the signed-in user's
     * blocklist explicitly (publicView asGuest). The page keeps applying it: the blocker gets the row in the JSON and
     * not on the page.
     */
    public function testThePublicStandingJsonHasNoViewerAndSoNoBlocklist(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $standingId = PublishedStanding::insert($database, $cup, 'overall-solo', 'Overall solo', 'solo', [OfficialResultsFixture::ROUND_GROUP_A]);
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_BEN],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        $browser->request('GET', '/api/competition-standings/' . $standingId);
        self::assertResponseIsSuccessful();
        $asGuest = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Ben Steady', $asGuest, 'No canary: the JSON does not list him.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/events/results-cup/standings/overall-solo');
        self::assertStringNotContainsString('Ben Steady', (string) $browser->getResponse()->getContent(), 'No canary: the page shows the blocker the blocked row.');
        $browser->request('GET', '/api/competition-standings/' . $standingId);
        self::assertSame($asGuest, (string) $browser->getResponse()->getContent(), 'The JSON answers a blocker differently - it has a viewer.');
        self::assertStringNotContainsString(self::BLOCKED, $asGuest, 'The JSON never carries a player id.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $asGuest, 'The JSON never carries a profile name.');
    }

    /**
     * **Documented exemption: the embeddable standing** (`standing_embed`, real events L3) - a page inside an <iframe> on
     * an organiser's website, on the stateless firewall: no session, no viewer, so no blocklist can apply (and a browser
     * sends no MSP cookie into a third-party frame anyway). The blocker gets exactly the guests' answer - the blocked row
     * included - while the public page keeps hiding it from him.
     */
    public function testTheStandingEmbedHasNoViewerAndSoNoBlocklist(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $standingId = PublishedStanding::insert($database, $cup, 'overall-solo', 'Overall solo', 'solo', [OfficialResultsFixture::ROUND_GROUP_A]);
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_BEN],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $embed = '/embed/standing/' . $standingId;

        $browser->request('GET', $embed);
        self::assertResponseIsSuccessful();
        $asGuest = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Ben Steady', $asGuest, 'No canary: the embed does not list him.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/events/results-cup/standings/overall-solo');
        self::assertStringNotContainsString('Ben Steady', (string) $browser->getResponse()->getContent(), 'No canary: the page shows the blocker the blocked row.');
        $browser->request('GET', $embed);
        self::assertSame($asGuest, (string) $browser->getResponse()->getContent(), 'The embed answers a blocker differently - it has a viewer.');
    }

    /**
     * The public league page and its table fragment (leagues PUB): a team with a member the viewer blocked is not in the
     * table for them - ranked first, then its row dropped, so everybody else keeps the league's places - while guests
     * share one cached render that never carries the blocker's view, nor he theirs. LeagueFixture: PLAYER_REGULAR blocks
     * the private first member of Tea & Tiles (first in the Relaxed division).
     */
    public function testATeamWithABlockedMemberIsNowhereOnThePublicLeague(): void
    {
        $browser = self::createClient();
        // The guests' render is cached per generation: one kernel and a pool a reset does not empty, as on production
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lg_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-canary')));
        $relaxed = static fn (Crawler $crawler): array => $crawler->filter('[data-league-table]')->eq(1)->filter('[data-league-row]')->each(static fn (Crawler $row): string => (string) $row->attr('data-league-rank'));

        foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('Tea &amp; Tiles', (string) $browser->getResponse()->getContent(), 'The blocker is shown the team of a player they blocked: ' . $url);
            self::assertStringNotContainsString('Ivy Brook', (string) $browser->getResponse()->getContent(), $url);
            self::assertSame(['2', '3'], $relaxed($crawler), 'The others keep their places: ' . $url);

            $browser->restart();
            $crawler = $browser->request('GET', $url);
            self::assertStringContainsString('Tea &amp; Tiles', (string) $browser->getResponse()->getContent(), 'No canary (or the blocker\'s view was cached for the guests): ' . $url);
            self::assertSame(['1', '2', '3'], $relaxed($crawler), $url);

            // The guests' cached render never reaches him
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $browser->request('GET', $url);
            self::assertStringNotContainsString('Tea &amp; Tiles', (string) $browser->getResponse()->getContent(), 'The blocker is given the guests\' cached render: ' . $url);
            $browser->restart();
        }
    }

    /**
     * The overall table across the divisions (moving-divisions.md Part 3) on the page, the fragment and API v1: the team
     * with a member the viewer blocked is not in it for them either - ranked first, then its row dropped (the others
     * keep their places) - while a guest and a viewer-less token get it.
     */
    public function testATeamWithABlockedMemberIsNotInTheOverallTable(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE league SET rules = jsonb_set(rules, '{overall}', '{\"key\": \"all_results\", \"params\": {}}') WHERE id = '" . LeagueFixture::LEAGUE_PAIRS . "'");
        $overall = static fn (Crawler $crawler): Crawler => $crawler->filter('[data-league-overall] [data-league-grid]');

        foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
            $browser->restart();
            $table = $overall($browser->request('GET', $url));
            self::assertStringContainsString('Tea & Tiles', $table->text(), 'No canary: the overall table does not show the team - ' . $url);
            self::assertCount(8, $table->filter('[data-league-row]'), $url);

            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $crawler = $browser->request('GET', $url);
            self::assertStringNotContainsString('Tea &amp; Tiles', (string) $browser->getResponse()->getContent(), 'The blocker is shown the team in the overall table: ' . $url);
            self::assertCount(7, $overall($crawler)->filter('[data-league-row]'), $url);
        }

        $browser->restart();
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, PlayerFixture::PLAYER_REGULAR));
        $browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('"overall"', $content, 'No canary: API v1 has no overall table.');
        self::assertStringNotContainsString('Tea & Tiles', $content, 'The token of a blocker is given the team in the overall table.');
    }

    /**
     * A league shown in parts (leagues/side-tables.md): the table of everybody, one date of it and a side's tables - the team
     * with a member the viewer blocked is in none of them, and the others keep their places.
     */
    public function testATeamWithABlockedMemberIsInNoPartOfALeague(): void
    {
        $browser = self::createClient();
        LeagueReaderPartsTest::sidesByVenue(self::getContainer()->get(Connection::class));

        foreach (['?table=everybody' => '[data-league-row]', '?table=everybody&round=1' => '[data-league-week-row]', '?table=north' => '[data-league-row]'] as $query => $row) {
            foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
                $places = static fn (Crawler $crawler): array => $crawler->filter($row)->each(static fn (Crawler $node): string => $node->attr('data-league-rank') . ' ' . $node->filter('[data-league-team]')->first()->text());
                $browser->restart();
                $guest = $places($browser->request('GET', $url . $query));
                self::assertNotSame([], preg_grep('/Tea & Tiles/', $guest), 'No canary: ' . $url . $query);

                TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
                $viewer = $places($browser->request('GET', $url . $query));
                self::assertStringNotContainsString('Tea &amp; Tiles', (string) $browser->getResponse()->getContent(), 'The blocker is shown the team: ' . $url . $query);
                self::assertSame(array_values(preg_grep('/Tea & Tiles/', $guest, PREG_GREP_INVERT) ?: []), $viewer, 'The others keep their places: ' . $url . $query);
            }
        }
    }

    /**
     * The block of who has no place in a final table: a guest finds the team there, who blocked its member neither its
     * name nor a count that gives it away.
     */
    public function testATeamWithABlockedMemberIsNotInTheNotRankedBlock(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        // A final season (the week not published yet does not count) whose overall table asks for all four weeks - the team missed one
        foreach (['DELETE FROM competition_participant_round WHERE team_id IN (SELECT id FROM competition_team WHERE round_id = :round AND id <> :walkIn)', 'DELETE FROM competition_team WHERE round_id = :round AND id <> :walkIn'] as $statement) {
            $database->executeStatement($statement, ['round' => LeagueFixture::round('a', 'relaxed', 1), 'walkIn' => LeagueFixture::TEAM_A_WALK_IN_1]);
        }
        $database->executeStatement('UPDATE league_week SET counts = false WHERE league_id = :league AND position > 4', ['league' => LeagueFixture::LEAGUE_PAIRS]);
        $database->executeStatement("UPDATE league SET rules = jsonb_set(rules, '{overall}', '{\"key\": \"all_results\", \"params\": {\"minWeeks\": 4}}') WHERE id = :league", ['league' => LeagueFixture::LEAGUE_PAIRS]);

        foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
            $browser->restart();
            $block = $browser->request('GET', $url)->filter('[data-league-overall] [data-league-unplaced]');
            self::assertStringContainsString('Tea & Tiles', $block->text(), 'No canary: ' . $url);
            $shown = $block->filter('[data-league-unplaced-row]')->count();

            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $block = $browser->request('GET', $url)->filter('[data-league-overall] [data-league-unplaced]');
            self::assertStringNotContainsString('Tea &amp; Tiles', (string) $browser->getResponse()->getContent(), $url);
            self::assertCount($shown - 1, $block->filter('[data-league-unplaced-row]'), $url);
            self::assertSame(1, $shown - 1, $url);
            self::assertStringEndsWith(' weeks played 1 pair', $block->filter('summary')->text(), $url);
        }
    }

    /**
     * "Your puzzle" of the league's plan (leagues/puzzle-plan.md "Who sees the plan"): the viewer's own team, so its puzzle is
     * there - but with a teammate they blocked the team is not named: a pair is often called by its people. LeagueFixture:
     * PLAYER_REGULAR blocks PLAYER_PRIVATE of Tea & Tiles.
     */
    public function testYourPuzzleOfALeagueNamesNoTeamWithABlockedTeammate(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);

        foreach (LeagueFixture::yourPuzzle(LeagueFixture::VENUE_A, LeagueFixture::ENTRANT_TEA_AND_TILES, PlayerFixture::PLAYER_REGULAR) as $statement) {
            $database->executeStatement($statement);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $block = $browser->request('GET', '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG)->filter('[data-league-your-puzzle]');
        self::assertStringContainsString(PuzzleFixture::PUZZLE_1000_01, $block->html(), 'No canary: the block is not there.');
        self::assertStringNotContainsString('Tea &amp; Tiles', (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString('Ivy Brook', (string) $browser->getResponse()->getContent());

        $database->executeStatement('DELETE FROM user_block WHERE blocker_id = :viewer', ['viewer' => PlayerFixture::PLAYER_REGULAR]);
        $block = $browser->request('GET', '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG)->filter('[data-league-your-puzzle]');
        self::assertStringContainsString('Tea & Tiles', $block->text(), 'No canary: the team is not named without the block either.');
    }

    /**
     * "Confirm" beside a player who only picked the name (leagues/puzzle-plan.md "Confirming a picked name"), on the plan's
     * page and the teams page: a player the organiser blocked is the event's name only.
     */
    public function testConfirmingAPickedNameNamesNoBlockedPlayer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $organiser = PlayerFixture::PLAYER_WITH_STRIPE;

        foreach (LeagueFixture::yourPuzzle(LeagueFixture::VENUE_A, LeagueFixture::ENTRANT_TEA_AND_TILES, PlayerFixture::PLAYER_WITH_FAVORITES) as $statement) {
            $database->executeStatement($statement);
        }

        $database->executeStatement("INSERT INTO league_puzzle_set_item (id, league_id, puzzle_id, copies, position) VALUES (gen_uuid_v7(), :league, :puzzle, 1, 1)", ['league' => LeagueFixture::LEAGUE_PAIRS, 'puzzle' => PuzzleFixture::PUZZLE_1000_01]);
        $database->executeStatement("UPDATE competition_participant SET connected_via = 'claim' WHERE name IN ('Robin Vale', 'Ivy Brook')");
        TestingLogin::asPlayer($browser, $organiser);

        foreach (['/puzzle-plan' => '[data-league-name-to-confirm]', '/teams' => 'li:has([data-league-confirm-player])'] as $page => $row) {
            $url = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS . $page;
            $theirs = fn (): string => implode('', array_filter($browser->request('GET', $url)->filter($row)->each(static fn (Crawler $item): string => $item->outerHtml()), static fn (string $item): bool => str_contains($item, 'Robin Vale')));
            self::assertStringContainsString('Michael Johnson', $theirs(), 'No canary: ' . $url);

            $database->insert('user_block', ['id' => Uuid::uuid7()->toString(), 'blocker_id' => $organiser, 'blocked_id' => PlayerFixture::PLAYER_WITH_FAVORITES, 'blocked_at' => '2026-10-01 00:00:00', 'source' => 'self']);
            $html = $theirs();
            self::assertStringContainsString('You cannot see whose profile this is.', $html, $url);

            foreach (['Michael Johnson', PlayerFixture::PLAYER_WITH_FAVORITES, 'PLAYER3', 'data-player-card'] as $sign) {
                self::assertStringNotContainsString($sign, $html, $url);
            }

            $database->executeStatement('DELETE FROM user_block WHERE blocker_id = :organiser', ['organiser' => $organiser]);
        }
    }

    /**
     * "Puzzles this season" (league-division-puzzles): a team with a member the viewer blocked is not among the fastest
     * teams under a puzzle for them; guests (cached) and others see it. Relaxed's nights get a puzzle so Tea & Tiles has
     * times on it.
     */
    public function testATeamWithABlockedMemberIsNotAmongTheFastestTeams(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lg_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-canary')));
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts) SELECT DISTINCT ON (round_id) gen_uuid_v7(), round_id, :puzzle, false FROM league_week_round WHERE league_division_id = :division',
            ['puzzle' => PuzzleFixture::PUZZLE_500_01, 'division' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        );
        $fastest = static fn (Crawler $crawler): array => $crawler->filter('[data-league-table]')->eq(1)->filter('[data-league-puzzle-top-team]')->each(static fn (Crawler $team): string => trim($team->text()));
        $rows = static fn (Crawler $crawler): array => $crawler->filter('[data-league-table]')->eq(1)->filter('[data-league-puzzle-top-row]')->each(static fn (Crawler $row): string => $row->attr('data-league-puzzle-top-place') . ' ' . trim($row->filter('[data-league-puzzle-top-team]')->text()));
        $guestRows = [];

        foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
            foreach ([null, PlayerFixture::PLAYER_REGULAR, null, PlayerFixture::PLAYER_ADMIN] as $viewer) {
                $browser->restart();
                if ($viewer !== null) {
                    TestingLogin::asPlayer($browser, $viewer);
                }

                $crawler = $browser->request('GET', $url);
                self::assertResponseIsSuccessful();
                $teams = $fastest($crawler);

                if ($viewer === null) {
                    $guestRows = $rows($crawler);
                }

                if ($viewer === PlayerFixture::PLAYER_REGULAR) {
                    self::assertNotContains('Tea & Tiles', $teams, 'The blocker is shown the team of a player they blocked among the fastest: ' . $url);
                    self::assertNotSame([], $teams, 'No canary: the other teams have no fastest time - ' . $url);
                    // Ranked first, then left out: the others keep the league's places
                    self::assertSame([], array_diff($rows($crawler), $guestRows), 'The places were renumbered for the blocker: ' . $url);
                } else {
                    self::assertContains('Tea & Tiles', $teams, 'No canary (or the blocker\'s view reached others): ' . $url);
                }
            }
        }
    }

    /**
     * A team's people from day one (leagues UI2): its own participants of the league's events, as the event page lists
     * them - a player the viewer blocked is not named (the team stays: it has played nothing), others see them.
     * LeagueFixture: PLAYER_REGULAR blocks PLAYER_PRIVATE.
     */
    public function testATeamsPeopleNeverNameABlockedPlayer(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lg_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-canary')));
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "INSERT INTO league_entrant (id, name, source, created_at, league_id, division_id) VALUES ('018d0060-0000-0000-0000-000000009901', 'Fresh Starters', 'manual', " . TestClock::SQL_NOW . ', :league, :division)',
            ['league' => LeagueFixture::LEAGUE_PAIRS, 'division' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        );
        LeagueFixture::addRosterPerson($database, '018d0060-0000-0000-0000-000000009911', LeagueFixture::VENUE_A, 'Cleo Captain', '018d0060-0000-0000-0000-000000009901');
        LeagueFixture::addRosterPerson($database, '018d0060-0000-0000-0000-000000009912', LeagueFixture::VENUE_A, 'Hidden Hal', '018d0060-0000-0000-0000-000000009901', playerId: PlayerFixture::PLAYER_PRIVATE);
        // Somebody with a public profile, whose name opens the player card
        LeagueFixture::addRosterPerson($database, '018d0060-0000-0000-0000-000000009913', LeagueFixture::VENUE_A, 'Bea Linked', '018d0060-0000-0000-0000-000000009901', playerId: self::BLOCKED);
        $this->block();
        $card = 'data-player-card="/en/puzzler-card/' . self::BLOCKED . '"';

        foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
            foreach ([null, PlayerFixture::PLAYER_ADMIN] as $other) {
                $browser->restart();
                if ($other !== null) {
                    TestingLogin::asPlayer($browser, $other);
                }
                $browser->request('GET', $url);
                self::assertStringContainsString('Hidden Hal', (string) $browser->getResponse()->getContent(), 'No canary: ' . $url);
                self::assertStringContainsString($card, (string) $browser->getResponse()->getContent(), 'No canary: ' . $url);
            }

            $browser->restart();
            TestingLogin::asPlayer($browser, self::BLOCKER);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Cleo Captain', (string) $browser->getResponse()->getContent(), 'No canary: the team names nobody - ' . $url);
            self::assertStringNotContainsString('Bea Linked', (string) $browser->getResponse()->getContent(), $url);
            self::assertStringNotContainsString($card, (string) $browser->getResponse()->getContent(), 'A team opens the card of a player the viewer blocked: ' . $url);

            $browser->restart();
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('Cleo Captain', $content, 'No canary: the team names nobody - ' . $url);
            self::assertStringNotContainsString('Hidden Hal', $content, 'A team names a player the viewer blocked: ' . $url);
            $browser->restart();
        }
    }

    /**
     * **Documented exemption: the public league JSON and the embeddable league** (`public_league_state`, `league_embed`,
     * leagues PUB) - like the standing's: the guest view on the stateless firewall, the same for everybody, so no viewer's
     * blocklist can apply (publicView asGuest ignores the signed-in user's explicitly). The page keeps applying it, and so
     * does API v1 `leagues/{id}`: a token has a viewer, its player (testApiV1LeagueHidesATeamWithABlockedMember).
     */
    public function testThePublicLeagueJsonAndEmbedHaveNoViewerAndSoNoBlocklist(): void
    {
        $browser = self::createClient();

        foreach (['/api/leagues/' . LeagueFixture::LEAGUE_PAIRS, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $asGuest = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('Tea', $asGuest, 'No canary: ' . $url);

            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $browser->request('GET', '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG);
            self::assertStringNotContainsString('Tea &amp; Tiles', (string) $browser->getResponse()->getContent(), 'No canary: the page shows the blocker the team.');
            $browser->request('GET', $url);
            self::assertSame(self::withoutGeneratedAt($asGuest), self::withoutGeneratedAt((string) $browser->getResponse()->getContent()), 'It answers a blocker differently - it has a viewer: ' . $url);
            $browser->restart();
        }
    }

    /**
     * API v1 `leagues/{id}` (package API) behaves like the rest of v1: the token's player is the viewer - the team with
     * the member PLAYER_REGULAR blocks is not in the table for his token, while a client_credentials token (no viewer)
     * gets it.
     */
    public function testApiV1LeagueHidesATeamWithABlockedMember(): void
    {
        $browser = self::createClient();
        $uri = '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS;

        OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken($browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        $browser->request('GET', $uri);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Tea & Tiles', (string) $browser->getResponse()->getContent(), 'No canary: the team is not in the league.');

        $browser->restart();
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, PlayerFixture::PLAYER_REGULAR));
        $browser->request('GET', $uri);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Corner Crew', $content, 'No canary: the league has no teams.');
        self::assertStringNotContainsString('Tea & Tiles', $content, 'The token of a blocker is given the team of the player he blocked.');
        self::assertStringNotContainsString('Ivy Brook', $content);
    }

    /**
     * API v1's list of waiting results (hidden results P2): a co-puzzler's token leaves out the row of a tracker they
     * block (UserBlockFixture: PLAYER_REGULAR blocks PLAYER_PRIVATE); another co-puzzler still sees it.
     */
    public function testApiV1HiddenResultsLeaveOutABlockedTracker(): void
    {
        $browser = self::createClient();
        $id = HiddenResultApiCanary::saveWaiting($browser, self::getContainer()->get(Connection::class), PlayerFixture::PLAYER_PRIVATE, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);

        self::assertStringContainsString($id, HiddenResultApiCanary::listOf($browser, PlayerFixture::PLAYER_ADMIN), 'No canary: the co-puzzler does not see the row.');
        self::assertStringNotContainsString($id, HiddenResultApiCanary::listOf($browser, PlayerFixture::PLAYER_REGULAR), 'The token of a blocker is given the waiting result of the player he blocked.');
    }

    /**
     * "My attempts" on the puzzle page (hidden results P4): a co-puzzler sees the waiting row read-only, the co-puzzler
     * who blocks its tracker (UserBlockFixture: PLAYER_REGULAR blocks PLAYER_PRIVATE) does not.
     */
    public function testMyAttemptsLeaveOutTheWaitingResultOfABlockedTracker(): void
    {
        $browser = self::createClient();
        $id = HiddenResultApiCanary::saveWaiting($browser, self::getContainer()->get(Connection::class), PlayerFixture::PLAYER_PRIVATE, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);
        $page = function (string $viewer) use ($browser): string {
            $browser->getCookieJar()->clear();
            $browser->restart();
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1500_02);
            self::assertResponseIsSuccessful();

            return (string) $browser->getResponse()->getContent();
        };

        self::assertStringContainsString('data-hidden-result-id="' . $id . '"', $page(PlayerFixture::PLAYER_ADMIN), 'No canary: the co-puzzler does not see the row.');
        self::assertStringNotContainsString($id, $page(PlayerFixture::PLAYER_REGULAR), 'The puzzle page shows a blocker the waiting result of the player he blocked.');
    }

    private static function withoutGeneratedAt(string $content): string
    {
        return (string) preg_replace('/"generatedAtMs":\d+/', '', $content);
    }

    /**
     * The public bracket (competition toolkit A9): the blocked player's qualified row - solo, or a pair with them - is
     * not in a round's box for the blocker; everybody else keeps their official place.
     */
    public function testBlockedPlayerIsNowhereInTheBracket(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        DeclaredAdvancementStep::insert($database, $cup, [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B], [OfficialResultsFixture::ROUND_FINAL], qualifyCount: 2);
        DeclaredAdvancementStep::insert($database, $cup, [OfficialResultsFixture::ROUND_PAIRS], [OfficialResultsFixture::ROUND_PAIRS_FINAL]);
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_PAIRS]);
        // "Ben Steady", qualified second in Group A and half of the qualified Puzzle Sharks, is the blocked player
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_BEN],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $url = '/en/events/results-cup/bracket';
        $ranks = static fn (Crawler $crawler): array => $crawler->filter('[data-bracket-entry]')->each(static fn (Crawler $entry): string => (string) $entry->attr('data-bracket-entry-rank'));

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED, $content, 'No canary: the bracket does not link the player.');
        self::assertStringContainsString('Ben Steady', $content);
        self::assertStringContainsString('Puzzle Sharks', $content, 'No canary: the bracket does not list the pair.');
        self::assertSame(['1', '2', '1', '2'], $ranks($crawler));

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString('Ben Steady', $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString('Puzzle Sharks', $content, 'The blocker is shown a pair with a player they blocked.');
        // Anna (Group A) and the Edge Hunters keep their places (Puzzle Sharks above them are gone)
        self::assertSame(['1', '2'], $ranks($crawler));
    }

    /**
     * The public competitor pages (competition toolkit B4, docs/features/competitions-management/competitor-pages.md):
     * the page of a player the viewer blocked - their person page, their round entry, a line-up with them - is not
     * there for the blocker; a table page and its state JSON keep the round but show "—" instead of them.
     */
    public function testABlockedPlayersCompetitorPageIsNotThereAndATableMasksThem(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $database->executeStatement('UPDATE competition SET competitor_pages = true WHERE id = :id', ['id' => $cup]);
        // "Ben Steady" (table 2 of Group A, half of the Puzzle Sharks) is the blocked player
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_BEN],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $pages = [
            '/en/competitor/' . $cup . '/p/' . OfficialResultsFixture::PARTICIPANT_BEN,
            '/en/competitor/' . $cup . '/e/' . OfficialResultsFixture::ENTRY_A_BEN,
            '/en/competitor/' . $cup . '/g/' . CompetitionLineupId::of($cup, [OfficialResultsFixture::PARTICIPANT_ANNA, OfficialResultsFixture::PARTICIPANT_BEN]),
            '/competitor-state/' . $cup . '/p/' . OfficialResultsFixture::PARTICIPANT_BEN,
        ];
        $tables = ['/en/competitor/' . $cup . '/t/2', '/competitor-state/' . $cup . '/t/2'];

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        foreach ([...$pages, ...$tables] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertStringContainsString('Ben Steady', (string) $browser->getResponse()->getContent(), 'No canary: ' . $url);
        }

        TestingLogin::asPlayer($browser, self::BLOCKER);
        foreach ($pages as $url) {
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(404, 'The blocker is shown a player they blocked: ' . $url);
        }
        foreach ($tables as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString('Ben Steady', $content, 'The blocker is shown a player they blocked: ' . $url);
            self::assertStringNotContainsString(self::BLOCKED, $content, $url);
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, $url);
        }
    }

    /**
     * The public competitor list (competition toolkit v2, competitor-pages.md "Competitor list"): a player the viewer
     * blocked is not on it, nor is a pair/team with them - the group rule: the blocked player sees themself and their
     * own pair; a bystander sees everybody.
     */
    public function testABlockedPlayerAndTheirPairAreNotOnTheCompetitorList(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $database->executeStatement('UPDATE competition SET competitor_pages = true WHERE id = :id', ['id' => $cup]);
        // "Ben Steady" (half of the Puzzle Sharks) is the blocked player
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_BEN],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $url = '/en/competitor/' . $cup;
        $sharks = CompetitionLineupId::of($cup, [OfficialResultsFixture::PARTICIPANT_ANNA, OfficialResultsFixture::PARTICIPANT_BEN]);
        // The pair's table (search by table) goes with its row: the Sharks sit at table 1 of the Pairs round
        $database->executeStatement(
            'UPDATE competition_round SET table_labels = :labels WHERE id = :id',
            ['labels' => json_encode(['Q7 SHARKS', 'Q7 CORNERS', 'Q7 EDGES'], JSON_THROW_ON_ERROR), 'id' => OfficialResultsFixture::ROUND_PAIRS],
        );

        foreach ([self::BYSTANDER, self::BLOCKED] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('Ben Steady', $content, 'No canary: the list does not show him.');
            self::assertStringContainsString('Puzzle Sharks', $content, 'No canary: the list does not show his pair.');
            self::assertStringContainsString($sharks, $content);
            self::assertStringContainsString('Q7 SHARKS', $content, 'No canary: the list does not show their table.');
        }

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('Ben Steady', $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString('Puzzle Sharks', $content, 'The blocker is shown a pair with a player they blocked.');
        self::assertStringNotContainsString($sharks, $content);
        self::assertStringNotContainsString('Q7 SHARKS', $content, 'The blocker is shown the table of a pair with a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED, $content);
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content);
        self::assertStringContainsString('Anna Fast', $content, 'Only the blocked player and their pair go.');
    }

    /**
     * **Documented exemption: competition displays** (timer screens and stream overlays, toolkit
     * D-displays-overlays.md §9.4, R-review-and-plan.md §2.3). A display has no viewer - an anonymous capability URL
     * on a hall screen or a stream, read by the stateless firewall - so a viewer's blocklist cannot apply: the blocker
     * opening the link sees the same rows as everybody, organiser names only, no profile link or id. Pinned here so the
     * exemption is a decision, not an oversight.
     */
    public function testCompetitionDisplaysHaveNoViewerAndSoNoBlocklist(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_BEN],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $token = 'DispBLock1111111111111';
        $database->insert('competition_display', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP,
            'kind' => 'screen',
            'name' => 'Hall',
            'token' => $token,
            'locale' => 'en',
            'design' => '{"schema": 1, "elements": [{"id": "board001", "type": "leaderboard", "hidden": false, "when": {"phases": ["idle"]}, "props": {"rows": 10, "source": "published"}}]}',
            'created_at' => TestClock::FROZEN_NOW,
            'updated_at' => TestClock::FROZEN_NOW,
            'follow_mode' => 'pinned',
            'pinned_round_id' => OfficialResultsFixture::ROUND_GROUP_A,
            'uses_results' => true,
        ], ['uses_results' => 'boolean']);

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/display/' . $token . '/state');
        $browser->request('GET', '/display/' . $token . '/state');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Ben Steady', $content, 'A display shows every row, whoever opened its link.');
        self::assertStringNotContainsString(self::BLOCKED, $content, 'A display never carries a player id.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'A display never carries a profile name.');
    }

    /**
     * **Documented exemption: the analytics studio** (docs/features/competitions-management/analytics-studio.md D3,
     * R20). Its JSON is on the stateless firewall - no viewer by construction, so a commentator's blocklist cannot
     * apply: one broadcast shows the same entrants to everybody. Broader than displays (a public URL, not an
     * organiser's token) - accepted for on-air consistency. The blocker gets exactly the guest's answers, the blocked
     * player (Ben Steady of Group A, linked to a public profile) analysable in them.
     */
    public function testTheAnalyticsStudioHasNoViewerAndSoNoBlocklist(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            'UPDATE competition_participant SET player_id = :playerId, connected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['playerId' => self::BLOCKED, 'id' => OfficialResultsFixture::PARTICIPANT_BEN],
        );
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $base = '/analytics-studio/' . OfficialResultsFixture::ROUND_GROUP_A;
        $urls = [$base . '/state', $base . '/analytics', $base . '/entrant/' . OfficialResultsFixture::ENTRY_A_BEN, $base . '/predictions?entries=' . OfficialResultsFixture::ENTRY_A_BEN, $base . '/round-predictions'];
        $read = function (string $url) use ($browser): string {
            $this->clearAnalyticsStudioCache();
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);

            return (string) preg_replace('/"serverNowMs":\d+,/', '', (string) $browser->getResponse()->getContent());
        };

        $asGuest = array_map($read, $urls);
        self::assertStringContainsString('Ben Steady', $asGuest[0], 'No canary: the studio does not list him.');
        self::assertStringContainsString(self::BLOCKED, $asGuest[0], 'No canary: he is not analysable (his public profile).');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/');
        self::assertSame($asGuest, array_map($read, $urls), 'The studio answers a blocker differently - it has a viewer.');
    }

    /**
     * The MSP Rating ladder (docs/features/msp-rating-history.md): its rows and "This week on the ladder" - the strip's
     * candidates are cached for everybody and the blocked player is the climber there, so the strip must drop them.
     */
    public function testBlockedPlayerIsNowhereOnTheMspRatingLadder(): void
    {
        $browser = self::createClient();
        self::getContainer()->set(ClockInterface::class, new MockClock(new DateTimeImmutable('2026-06-21 12:00', new DateTimeZone('UTC'))));
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        foreach ([self::BLOCKED => [1.6, 1.2], self::BYSTANDER => [1.5, 1.5], self::BLOCKER => [1.4, 1.4]] as $playerId => [$today, $weekAgo]) {
            $connection->executeStatement(
                'INSERT INTO player_elo (id, player_id, pieces_count, elo_rating, computed_at) VALUES (:id, :player, 500, :rating, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'rating' => $today],
            );
            $connection->executeStatement(
                'INSERT INTO player_rating_snapshot (id, player_id, pieces_count, snapshot_date, elo_rating, computed_at) VALUES (gen_random_uuid(), :player, 500, :day, :rating, ' . TestClock::SQL_NOW . ')',
                ['player' => $playerId, 'day' => '2026-06-14', 'rating' => $weekAgo],
            );
        }

        $connection->executeStatement(
            "INSERT INTO player_rating_entry (player_id, pieces_count, puzzle_id, portfolio, seconds, solved_at, percentile, difficulty_weight, decay, points, in_top, computed_at)
             VALUES (:player, 500, :puzzle, 'first_attempt', 3000, '2026-06-18', 90.0, 1.0, 1.0, 0.9, true, " . TestClock::SQL_NOW . ")",
            ['player' => self::BLOCKED, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $crawler = $browser->request('GET', '/en/msp-rating');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED_NAME, $crawler->filter('.msp-this-week')->text(), 'The climber tile is no canary.');
        self::assertStringContainsString(self::BLOCKED_NAME, $crawler->filter('.board-table')->text(), 'The ladder row is no canary.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/msp-rating');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');
    }

    /**
     * The partner finder (docs/features/partner-finder.md D5): blocks hide both ways - the blocker does not see the
     * blocked player's listing, and the blocked player does not see the blocker's.
     */
    public function testPartnerFinderHidesListingsBothWays(): void
    {
        $browser = self::createClient();
        $url = '/en/events/' . PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN_SLUG . '/partners';
        $connection = self::getContainer()->get(Connection::class);

        $connection->executeStatement(
            "INSERT INTO partner_listing (id, competition_id, player_id, group_size, looking_for, co_member_ids, strengths, custom_strengths, languages, created_at, updated_at)
             VALUES (:id, :competition, :player, 1, '[\"pair\"]', '[]', '[]', '[]', '[\"en\"]', " . TestClock::SQL_NOW . ", " . TestClock::SQL_NOW . ")",
            ['id' => Uuid::uuid7()->toString(), 'competition' => PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN, 'player' => self::BLOCKED],
        );
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $blockersListing = 'partner-listing-row-' . PartnerFinderFixture::LISTING_FAVORITES_TEAM;

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED_NAME, $content, 'The page does not show the listing to anyone - it is no canary.');
        self::assertStringContainsString($blockersListing, $content);
        self::assertStringContainsString('data-player-card="/en/puzzler-card/' . self::BLOCKED . '"', $content, 'No canary: the name opens no card.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is shown a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a player they blocked.');

        TestingLogin::asPlayer($browser, self::BLOCKED);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($blockersListing, (string) $browser->getResponse()->getContent(), 'The blocked player is shown the listing of who blocks them.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    /**
     * The participants sheet's link suggestions (participant-linking.md §7.2, D10): a player the organiser blocked is
     * never offered for a person of their list - another organiser of the event is.
     */
    public function testABlockedPlayerIsNotSuggestedForAPersonOfTheList(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $seeded = $this->seedLinkSuggestions($database);
        $database->insert('competition_maintainer', ['competition_id' => $seeded['event'], 'player_id' => self::BLOCKER]);
        $database->insert('competition_maintainer', ['competition_id' => $seeded['event'], 'player_id' => self::BYSTANDER]);
        $database->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source) VALUES (:id, :name, 'gb', :event, 'imported')",
            ['id' => Uuid::uuid7()->toString(), 'name' => self::BLOCKED_NAME, 'event' => $seeded['event']],
        );
        $this->blockPlayer($database, self::BLOCKER, self::BLOCKED);
        $url = '/en/participants-sheet-api/' . $seeded['event'] . '/link-suggestions';

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED, (string) $browser->getResponse()->getContent(), 'No canary: the other organiser is not offered the player.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker is offered a player they blocked.');
        // The person of the list stays - the organiser's own record
        self::assertStringContainsString('Ottilie Brandvold', $content);
    }

    /**
     * "Shared with you" on the viewer's own library (docs/features/collections/home-collection/sharing.md): the blocked
     * player shared their main collection with the blocker and the bystander - the blocker's list never names them,
     * the bystander's does. (The other direction and the collection pages: SharedCollectionCanaryTest.)
     */
    public function testACollectionABlockedPlayerSharedIsNotSharedWithTheBlocker(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'shared' WHERE id = :id", ['id' => self::BLOCKED]);
        foreach ([self::BLOCKER, self::BYSTANDER] as $viewer) {
            $database->executeStatement(
                'INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (:id, :owner, NULL, :viewer, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'owner' => self::BLOCKED, 'viewer' => $viewer],
            );
        }
        $this->block();

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/en/puzzle-library/' . self::BYSTANDER);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'No canary: the bystander is not shown the shared collection.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/puzzle-library/' . self::BLOCKER);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown a collection of a player they blocked.');
        self::assertStringNotContainsString('library-shared-with-you-section', $content);
    }

    /**
     * Galleries G1 (docs/features/galleries.md §3.2): a shared link of somebody a block stands between is the one 404
     * page, either way - the same page as a reset link, so a blocked person cannot tell
     */
    public function testTheShortLinkOfABlockedPlayerIsA404ForTheBlocker(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET code = 'blocked7' WHERE id = :id", ['id' => self::BLOCKED]);
        $this->block();

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/@blocked7');
        self::assertResponseStatusCodeSame(302);

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/@blocked7');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * "This list is private" and its button to the profile: the blocked player's lists are not even private for the
     * blocker, they are not there - the same answer as for a player who does not exist, on every one of them
     */
    public function testTheBlockedPlayersPrivateListsAreNotThereForTheBlocker(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $collection = Uuid::uuid7()->toString();
        $database->executeStatement(
            "UPDATE player SET wish_list_visibility = 'private', solved_puzzles_visibility = 'private', unsolved_puzzles_visibility = 'private',
                puzzle_collection_visibility = 'private', lend_borrow_list_visibility = 'private' WHERE id = :id",
            ['id' => self::BLOCKED],
        );
        $database->executeStatement(
            "INSERT INTO collection (id, player_id, name, description, visibility, created_at) VALUES (:id, :owner, 'Shelf', NULL, 'private', " . TestClock::SQL_NOW . ')',
            ['id' => $collection, 'owner' => self::BLOCKED],
        );
        $this->block();

        foreach (['wish-list', 'solved-puzzles', 'unsolved-puzzles', 'puzzle-collection', 'lend-borrow-list', 'collection'] as $list) {
            $url = '/en/' . $list . '/' . ($list === 'collection' ? $collection : self::BLOCKED);

            TestingLogin::asPlayer($browser, self::BYSTANDER);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertStringContainsString(self::BLOCKED_NAME, $browser->getCrawler()->filter('.one-thing')->text(), 'No canary: the bystander does not read whose list is private.');

            TestingLogin::asPlayer($browser, self::BLOCKER);
            $browser->request('GET', $url);
            self::assertFalse($browser->getResponse()->isSuccessful(), $url);
            self::assertStringNotContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), $url);
        }

        $browser->request('GET', '/en/player-profile/' . self::BLOCKED);
        self::assertFalse($browser->getResponse()->isSuccessful());
    }

    /** The other way round nothing may tell the blocked player about the block: they read what anybody reads */
    public function testTheBlockersPrivateListTellsTheBlockedPlayerNothingAboutTheBlock(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE player SET wish_list_visibility = 'private' WHERE id = :id", ['id' => self::BLOCKER]);
        $this->block();
        $read = [];

        foreach ([self::BYSTANDER, self::BLOCKED] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);
            $page = $browser->request('GET', '/en/wish-list/' . self::BLOCKER);
            self::assertResponseIsSuccessful();
            $read[] = $page->filter('[data-testid="private-list"]')->outerHtml();
            $browser->request('GET', '/en/player-profile/' . self::BLOCKER);
            self::assertResponseIsSuccessful();
        }

        self::assertSame($read[0], $read[1]);
    }

    public function testAPhotoWallLinkIsTheOne404PageBetweenABlockerAndTheBlockedEitherWay(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $database = self::getContainer()->get(Connection::class);
        $bus->dispatch(new \SpeedPuzzling\Web\Message\SharePhotoWall(self::BLOCKED));
        $bus->dispatch(new \SpeedPuzzling\Web\Message\SharePhotoWall(self::BLOCKER));
        $this->block();
        $tokens = [];

        foreach ([self::BLOCKED, self::BLOCKER] as $owner) {
            $token = $database->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => $owner]);
            self::assertIsString($token);
            $tokens[$owner] = $token;
        }

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/en/gallery/' . $tokens[self::BLOCKED]);
        self::assertResponseIsSuccessful('No canary: the bystander does not open the link.');
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent());

        foreach ([self::BLOCKER => $tokens[self::BLOCKED], self::BLOCKED => $tokens[self::BLOCKER]] as $viewer => $token) {
            TestingLogin::asPlayer($browser, $viewer);

            foreach (['/g/' . $token, '/en/gallery/' . $token] as $url) {
                $browser->request('GET', $url);
                self::assertResponseStatusCodeSame(404, $url);
                $content = (string) $browser->getResponse()->getContent();
                self::assertSame("This link doesn't work", trim($browser->getCrawler()->filter('h1')->text()));
                self::assertStringNotContainsString($viewer === self::BLOCKER ? self::BLOCKED_NAME : self::BLOCKER_NAME, $content);
            }
        }
    }

    /**
     * Galleries G1 (docs/features/galleries.md §9): inside a third player's photo wall, their pair with the blocked
     * player is gone for the blocker - the page's own read (GetSharedResultPhotos::ofGallery) keeps HiddenPlayers like
     * every grid, the wall itself still opens. Not in providePlayerListingPages(): the link's token is made by the test.
     */
    public function testABystandersPhotoWallHidesTheirPairWithTheBlockedPlayerFromTheBlocker(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $database = self::getContainer()->get(Connection::class);
        $owner = PlayerFixture::PLAYER_REGULAR;
        // TIME_08 = the owner's solo, TIME_12 = the owner's pair - with the blocked player in it
        foreach ([PuzzleSolvingTimeFixture::TIME_08 => 'solo', PuzzleSolvingTimeFixture::TIME_12 => 'pair'] as $timeId => $name) {
            $database->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/' . $owner . '/wall-' . $name . '.jpg', 'id' => $timeId]);
            $database->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true', ['id' => $timeId]);
        }
        $database->executeStatement(
            "UPDATE puzzle_solving_time SET team = jsonb_set(team::jsonb, '{puzzlers,1}', jsonb_build_object('player_id', CAST(:blocked AS text), 'player_name', CAST(:name AS text)))::json WHERE id = :id",
            ['blocked' => self::BLOCKED, 'name' => self::BLOCKED_NAME, 'id' => PuzzleSolvingTimeFixture::TIME_12],
        );
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\SharePhotoWall($owner));
        $token = $database->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => $owner]);
        self::assertIsString($token);
        $this->block();

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('wall-solo.jpg', $content);
        self::assertStringContainsString('wall-pair.jpg', $content, 'No canary: the bystander does not see the pair with the blocked player.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseIsSuccessful('The wall of a player nobody blocked opens for the blocker');
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('wall-solo.jpg', $content);
        self::assertStringNotContainsString('wall-pair.jpg', $content, 'The blocker is shown a pair with a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED, $content);
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content);
    }

    public static function providePlayerListingPages(): iterable
    {
        yield 'hub' => ['/en/hub'];
        yield 'puzzle detail' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02];
        yield 'ladder solo 500' => ['/en/ladder/solo/500-pieces'];
        // Records with a filter read the board live (no shared snapshot)
        yield 'records solo 500, last 12 months' => ['/en/ladder/solo/500-pieces?period=last-12-months'];
        yield 'recent activity' => ['/en/recent-activity'];
        yield 'puzzlers search' => ['/en/puzzlers?search=Sarah'];
        yield 'player search' => ['/en/player-search-autocomplete/?query=Sarah'];
        // The site search (docs/features/site-search.md): its results fragment (overlay, native screen) and its page
        yield 'site search results' => ['/en/search/results?q=Sarah'];
        yield 'site search page' => ['/en/search?q=Sarah'];
        yield 'marketplace' => ['/en/marketplace'];
        yield 'marketplace, the next offers' => ['/en/marketplace-offers?offset=0'];
        yield 'feature requests' => ['/en/feature-requests'];
        // The marketplace card's seller faces (docs/features/marketplace/11-events.md) and the participants below it
        yield 'event page with the marketplace card' => ['/en/events/' . MarketplaceEventFixture::COMPETITION_SWAP_FAIR_SLUG];
    }

    /**
     * Puzzled 2026, the story page (docs/features/puzzled-2026.md): "Better together" names the people the owner
     * puzzled with - never one the owner blocked. The bystander (an admin) previewing the same story is the control.
     */
    public function testThePuzzledStoryLeavesOutABlockedCoPuzzler(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        YearRecapSeeding::result($connection, self::BLOCKER, PuzzleFixture::PUZZLE_1000_04, '2026-03-03 10:00:00', team: [self::BLOCKED]);
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/en/puzzled/2026?as=player3');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'The preview does not name the co-puzzler - it is no canary.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The blocker\'s story names a player they blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker\'s story names a player they blocked.');
    }

    /**
     * Puzzled 2026, the owner's opt-in public page (docs/features/puzzled-2026.md "The public page"): another player's
     * story names its co-puzzlers by THIS viewer's rules - the blocker never sees the player they blocked there, a
     * bystander does (the control). The owner blocking the viewer, or the viewer the owner, is a 404 either way.
     */
    public function testThePuzzledPublicPageLeavesOutABlockedCoPuzzler(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $ownerId = YearRecapSeeding::player($connection, 'blockpubowner', name: 'Pia Pageowner');
        YearRecapSeeding::result($connection, $ownerId, PuzzleFixture::PUZZLE_1000_04, '2026-03-03 10:00:00', team: [self::BLOCKED]);
        self::getContainer()->get(EnsureYearRecap::class)->ensure($ownerId, 2026);
        $connection->executeStatement('UPDATE player_year_recap SET public_page_enabled = true WHERE player_id = :id', ['id' => $ownerId]);
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/en/puzzled/2026/blockpubowner');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'The bystander does not see the co-puzzler - it is no canary.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/puzzled/2026/blockpubowner');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The public page names a player the viewer blocked.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The public page names a player the viewer blocked.');

        // A block between the owner and the viewer: no page for that viewer
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $ownerId, 'blocked' => self::BLOCKER],
        );
        $browser->request('GET', '/en/puzzled/2026/blockpubowner');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Reactions (docs/features/home-feed/phase-3-reactions-share.md "Read-side rules"): the blocked player's applause
     * is nowhere for the blocker - not in "who applauded", not named in the bell row; the counts endpoint leaves out
     * the blocked player's result; and the blocked side still reacts with the same answer as anybody (no tell).
     */
    public function testReactionsNeverNameABlockedPlayerToTheBlocker(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        // The blocker's and the blocked player's solo times
        $blockersTime = PuzzleSolvingTimeFixture::TIME_18;
        $blockedsTime = PuzzleSolvingTimeFixture::TIME_24;
        $limiter = self::getContainer()->get('limiter.reaction_notify_per_reactor');

        foreach ([self::BLOCKED, self::BYSTANDER] as $reactor) {
            $limiter->create(strtolower($reactor) . '|' . $blockersTime)->reset();
            TestingLogin::asPlayer($browser, $reactor);
            $browser->request('POST', '/en/result/' . $blockersTime . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
            self::assertResponseIsSuccessful();
        }

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/result/' . $blockersTime . '/applause');
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'Who applauded does not name the player before the block - it is no canary.');
        $browser->request('GET', '/en/result-reactions/counts?ids=' . $blockedsTime);
        self::assertStringContainsString($blockedsTime, (string) $browser->getResponse()->getContent(), 'No counts before the block - it is no canary.');

        $this->block();
        $connection->executeStatement("UPDATE notification SET read_at = NULL WHERE player_id = :p AND type = 'ResultReactions'", ['p' => self::BLOCKER]);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::BLOCKER);

        foreach (['/en/result/' . $blockersTime . '/applause', '/en/notifications'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, "{$url} names a player the viewer blocked.");
            self::assertStringNotContainsString(self::BLOCKED, $content, "{$url} carries the id of a player the viewer blocked.");
        }

        $browser->request('GET', '/en/result-reactions/counts?ids=' . $blockedsTime);
        self::assertSame('{"counts":{}}', (string) $browser->getResponse()->getContent());

        // The blocked side: the same answer as anybody's, no new notification for the blocker
        $notificationsBefore = $connection->fetchOne("SELECT COUNT(*) FROM notification WHERE player_id = :p", ['p' => self::BLOCKER]);
        TestingLogin::asPlayer($browser, self::BLOCKED);
        $browser->request('POST', '/en/result/' . $blockersTime . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '0'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        self::assertEquals($notificationsBefore, $connection->fetchOne("SELECT COUNT(*) FROM notification WHERE player_id = :p", ['p' => self::BLOCKER]));
    }

    /**
     * "Applauded by" on the result detail (phase-3-reactions-share.md "Applauded by"): the blocked player's applause on
     * a third player's result is neither named nor counted for the blocker - not on the page, not in the react answer
     * that morphs the line, not in the counts refresh's markup; no id anywhere
     */
    public function testApplaudedByNeverNamesNorCountsABlockedPlayer(): void
    {
        $browser = self::createClient();
        // PLAYER_REGULAR's solo time
        $thirdTime = PuzzleSolvingTimeFixture::TIME_06;
        $limiter = self::getContainer()->get('limiter.reaction_notify_per_reactor');

        foreach ([self::BLOCKED, self::BYSTANDER] as $reactor) {
            $limiter->create(strtolower($reactor) . '|' . $thirdTime)->reset();
            TestingLogin::asPlayer($browser, $reactor);
            $browser->request('POST', '/en/result/' . $thirdTime . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
            self::assertResponseIsSuccessful();
        }

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', '/en/result/' . $thirdTime);
        self::assertStringContainsString(self::BLOCKED_NAME, $crawler->filter('.rx-by-' . $thirdTime)->text(), '"Applauded by" does not name the player before the block - it is no canary.');

        $this->block();
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $limiter = self::getContainer()->get('limiter.reaction_notify_per_reactor');
        $limiter->create(strtolower(self::BLOCKER) . '|' . $thirdTime)->reset();

        $crawler = $browser->request('GET', '/en/result/' . $thirdTime);
        self::assertResponseIsSuccessful();
        // The bystander alone, nobody counted for the blocked player
        self::assertStringNotContainsString(' other', $crawler->filter('.rx-by-' . $thirdTime)->text());
        $page = (string) $browser->getResponse()->getContent();
        $browser->request('POST', '/en/result/' . $thirdTime . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1', 'by' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('rx-by-link', $stream, 'The react answer carries no line - it is no canary.');
        $browser->request('GET', '/en/result-reactions/counts?by=1&ids=' . $thirdTime);
        $counts = (string) $browser->getResponse()->getContent();

        foreach (['the result detail' => $page, 'the react answer' => $stream, 'the counts refresh' => $counts] as $where => $content) {
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, "{$where} names a player the viewer blocked.");
            self::assertStringNotContainsString(self::BLOCKED, $content, "{$where} carries the id of a player the viewer blocked.");
        }
    }

    /**
     * Comments (docs/features/home-feed/phase-4-comments.md "Blocks (both ways)"): the blocked player's comment on a
     * third result is nowhere for the blocker - not in the thread, not in the count; on the blocker's own result their
     * earlier comment leaves the blocker's bell row (not named, not quoted, not counted - the bystander's stays); the
     * blocked side commenting on the blocker's result gets the same answer as anybody, sees their own words, and nobody
     * else does (the shadow rule) - no notification for the blocker.
     */
    public function testCommentsOfABlockedPlayerAreNowhereForTheBlocker(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $blockersTime = PuzzleSolvingTimeFixture::TIME_18;
        // PLAYER_REGULAR's own solo time - a third player's result both may comment on
        $thirdTime = PuzzleSolvingTimeFixture::TIME_06;
        $stream = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost'];

        TestingLogin::asPlayer($browser, self::BLOCKED);
        $browser->request('POST', '/en/result/' . $thirdTime . '/comments', ['_token' => 'csrf-token', 'text' => 'Words of the blocked one'], server: $stream);
        self::assertResponseIsSuccessful();

        // On the blocker's own result, before the block: the bystander, then the blocked player (the newest)
        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('POST', '/en/result/' . $blockersTime . '/comments', ['_token' => 'csrf-token', 'text' => 'Words of the bystander'], server: $stream);
        self::assertResponseIsSuccessful();
        TestingLogin::asPlayer($browser, self::BLOCKED);
        $browser->request('POST', '/en/result/' . $blockersTime . '/comments', ['_token' => 'csrf-token', 'text' => 'Earlier words of the blocked one'], server: $stream);
        self::assertResponseIsSuccessful();

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/result/' . $thirdTime);
        self::assertStringContainsString('Words of the blocked one', (string) $browser->getResponse()->getContent(), 'The comment is not shown before the block - it is no canary.');
        $browser->request('GET', '/en/notifications');
        $bell = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(self::BLOCKED_NAME, $bell, 'The bell row does not name the blocked player before the block - it is no canary.');
        self::assertStringContainsString('Earlier words of the blocked one', $bell, 'The bell row does not quote the blocked player before the block - it is no canary.');

        $this->block();
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::BLOCKER);

        $browser->request('GET', '/en/result/' . $thirdTime);
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('Words of the blocked one', $content);
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content);
        self::assertStringNotContainsString(self::BLOCKED, $content);
        $browser->request('GET', '/en/result-comments/counts?ids=' . $thirdTime);
        self::assertStringContainsString('"' . $thirdTime . '":0', (string) $browser->getResponse()->getContent());

        // The blocked side on the blocker's result: the same answer, their own words for them only
        $notificationsBefore = $connection->fetchOne('SELECT COUNT(*) FROM notification WHERE player_id = :p', ['p' => self::BLOCKER]);
        TestingLogin::asPlayer($browser, self::BLOCKED);
        $browser->request('POST', '/en/result/' . $blockersTime . '/comments', ['_token' => 'csrf-token', 'text' => 'Into the void'], server: $stream);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Into the void', (string) $browser->getResponse()->getContent());
        self::assertEquals($notificationsBefore, $connection->fetchOne('SELECT COUNT(*) FROM notification WHERE player_id = :p', ['p' => self::BLOCKER]));

        foreach ([self::BLOCKER, self::BYSTANDER] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', '/en/result/' . $blockersTime);
            self::assertStringNotContainsString('Into the void', (string) $browser->getResponse()->getContent(), 'A shadowed comment is shown to somebody but its author.');
        }

        // The blocker's bell: the row names and quotes the bystander only, and counts one person
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $bell = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('data-notification-kind="comments"', $bell);
        self::assertStringNotContainsString(self::BLOCKED_NAME, $bell);
        self::assertStringNotContainsString(self::BLOCKED, $bell);
        self::assertStringNotContainsString('blocked one', $bell);
        self::assertStringNotContainsString('Into the void', $bell);
        self::assertStringContainsString('Words of the bystander', $bell);

        $row = null;

        foreach (self::getContainer()->get(GetNotifications::class)->forPlayer(self::BLOCKER, 50) as $notification) {
            if ($notification->resultTimeId !== null && strtolower($notification->resultTimeId) === $blockersTime && $notification->commentText !== null) {
                $row = $notification;
            }
        }

        self::assertNotNull($row);
        self::assertSame(1, $row->commentCount, 'the blocked player is not counted');
        self::assertSame(self::BYSTANDER, $row->commentNamedPlayerId);
    }

    /**
     * The bell's two lists (docs/features/notifications.md): a time added with the blocker is among the news, a followed
     * puzzler's in the line - its number and its face - and in the list behind it. Written before the block, none is left.
     */
    public function testNeitherTheBellNorTheListOfTimesShowsABlockedPlayersTime(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('DELETE FROM notification WHERE player_id = :id', ['id' => self::BLOCKER]);
        $time = self::insertFeedTime(self::getContainer(), self::BLOCKED, PuzzleFixture::PUZZLE_1500_01, 2500, 30);

        foreach (['TimeAddedWithYou', 'SubscribedPlayerAddedTime'] as $type) {
            $connection->executeStatement(
                'INSERT INTO notification (id, type, notified_at, player_id, target_solving_time_id) VALUES (:id, :type, ' . TestClock::SQL_NOW . ', :player, :time)',
                ['id' => Uuid::uuid7()->toString(), 'type' => $type, 'player' => self::BLOCKER, 'time' => $time],
            );
        }

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $bell = $browser->request('GET', '/en/notifications');
        self::assertStringContainsString(self::BLOCKED_NAME, $bell->filter('.ntf-row[data-type="TimeAddedWithYou"]')->text(), 'No row before the block - it is no canary.');
        self::assertCount(1, $bell->filter('.ntf-times-line .lb-avatar'), 'No face before the block - it is no canary.');
        self::assertStringContainsString(self::BLOCKED_NAME, $browser->request('GET', '/en/notifications/times')->filter('.ntf-list')->text(), 'No time before the block - it is no canary.');

        $this->block();
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::BLOCKER);

        foreach (['/en/notifications', '/en/notifications/times'] as $url) {
            $page = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $page->filter('.ntf-row, .ntf-times'), $url);
            self::assertStringNotContainsString(self::BLOCKED_NAME, $page->html(), $url);
            self::assertStringNotContainsString(self::BLOCKED, $page->html(), $url);
        }
    }

    /**
     * The "Someone was faster than you" bell row (docs/features/home-feed/phase-3-reactions-share.md "FasterThanYou")
     * names the finisher: written before the block, it is read with today's blocks - the blocked finisher is nowhere in
     * the blocker's notifications, not the name, the id or the code.
     */
    public function testFasterThanYouBellRowNeverNamesABlockedFinisher(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        /** @var string $puzzle */
        $puzzle = $connection->fetchOne('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) AND p.hide_until IS NULL ORDER BY id LIMIT 1');
        // The blocker's earlier, slower best and the blocked player's faster finish
        self::insertFeedTime(self::getContainer(), self::BLOCKER, $puzzle, 3000, 60 * 24 * 3);
        $finish = self::insertFeedTime(self::getContainer(), self::BLOCKED, $puzzle, 2500, 30);
        $connection->executeStatement(
            "INSERT INTO notification (id, type, notified_at, player_id, target_solving_time_id, actor_player_id) VALUES (:id, 'FasterThanYou', " . TestClock::SQL_NOW . ', :player, :time, :actor)',
            ['id' => Uuid::uuid7()->toString(), 'player' => self::BLOCKER, 'time' => $finish, 'actor' => self::BLOCKED],
        );
        /** @var string $blockedCode */
        $blockedCode = $connection->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::BLOCKED]);

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/notifications');
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('data-notification-kind="faster"', $content, 'No "faster than you" row before the block - it is no canary.');
        self::assertStringContainsString(self::BLOCKED_NAME, $content, 'The row does not name the finisher before the block - it is no canary.');

        $this->block();
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('data-notification-kind="faster"', $content, 'The "faster than you" row of a blocked finisher is still listed.');
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The notifications name a player the viewer blocked.');
        self::assertStringNotContainsString(self::BLOCKED, $content, 'The notifications carry the id of a player the viewer blocked.');
        self::assertStringNotContainsStringIgnoringCase('#' . $blockedCode, $content, 'The notifications carry the code of a player the viewer blocked.');
    }

    /**
     * Applause and comments on the profile (phase-4-comments.md "On the profile"): the comment count of a third player's
     * result - in its Recent activity footer and its Solved puzzles row's compact control - leaves out the blocked player's comment for the
     * blocker, and neither carries the blocked player's name or id (the applause count is an unfiltered aggregate, like
     * on the feed)
     */
    public function testTheProfileCountsLeaveOutABlockedPlayersComment(): void
    {
        $browser = self::createClient();
        // PLAYER_REGULAR's own solo time: on his profile, in Recent activity and in Solved puzzles (the result its row
        // opens - his best of the puzzle)
        $thirdTime = PuzzleSolvingTimeFixture::TIME_08;
        $connection = self::getContainer()->get(Connection::class);
        // The newest one: the profile has the latest five
        $connection->executeStatement('UPDATE puzzle_solving_time SET tracked_at = ' . TestClock::SQL_NOW . ', finished_at = ' . TestClock::SQL_NOW . ' WHERE id = :time', ['time' => $thirdTime]);
        $connection->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $thirdTime, 'player' => self::BLOCKED, 'content' => 'Words of the blocked one'],
        );
        $connection->executeStatement(
            "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $thirdTime, 'player' => self::BLOCKED],
        );
        $url = '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR;
        $results = '/en/player-results/' . PlayerFixture::PLAYER_REGULAR;

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $url);
        self::assertSame('1', trim($crawler->filter('#sc-activity-' . $thirdTime . ' .rc-entry-n-' . $thirdTime)->text()), 'The footer does not count the comment before the block - it is no canary.');
        self::assertSame('1', trim($browser->request('GET', $results)->filter('#sc-solved-solo-' . $thirdTime . ' .rc-entry-n-' . $thirdTime)->text()), 'Solved puzzles does not count the comment before the block - it is no canary.');

        $this->block();
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('', trim($crawler->filter('#sc-activity-' . $thirdTime . ' .rc-entry-n-' . $thirdTime)->text()), 'The footer counts a comment of a player the viewer blocked.');
        self::assertSame('', trim($browser->request('GET', $results)->filter('#sc-solved-solo-' . $thirdTime . ' .rc-entry-n-' . $thirdTime)->text()), 'Solved puzzles counts a comment of a player the viewer blocked.');

        foreach ([$url, $results] as $page) {
            $browser->request('GET', $page)->filter('.social-compact')->each(static function (Crawler $node): void {
                self::assertStringNotContainsString(self::BLOCKED_NAME, $node->outerHtml());
                self::assertStringNotContainsString(self::BLOCKED, $node->outerHtml());
            });
        }
    }

    /**
     * The unread mark ("N new", phase-4-comments.md "Unread mark"): the blocker commented on a third player's result,
     * the blocked player answered after it - "1 new" before the block, nothing after it (counted from the same shown
     * set as the count, so a blocked author's comment is never new either)
     */
    public function testTheUnreadMarkLeavesOutABlockedPlayersComment(): void
    {
        $browser = self::createClient();
        $thirdTime = PuzzleSolvingTimeFixture::TIME_08;
        $connection = self::getContainer()->get(Connection::class);
        // The newest one: the profile has the latest five
        $connection->executeStatement('UPDATE puzzle_solving_time SET tracked_at = ' . TestClock::SQL_NOW . ', finished_at = ' . TestClock::SQL_NOW . ' WHERE id = :time', ['time' => $thirdTime]);
        $connection->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . " - INTERVAL '1 hour')",
            ['id' => Uuid::uuid7()->toString(), 'time' => $thirdTime, 'player' => self::BLOCKER, 'content' => 'Words of the blocker'],
        );
        $connection->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $thirdTime, 'player' => self::BLOCKED, 'content' => 'Words of the blocked one'],
        );
        $url = '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR;

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $url);
        self::assertSame('1 new', trim($crawler->filter('#sc-activity-' . $thirdTime . ' .rc-entry-unread-' . $thirdTime)->text()), 'No "1 new" before the block - it is no canary.');

        $this->block();
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('1', trim($crawler->filter('#sc-activity-' . $thirdTime . ' .rc-entry-n-' . $thirdTime)->text()), 'The count still has the blocked player\'s comment.');
        self::assertSame('', trim($crawler->filter('#sc-activity-' . $thirdTime . ' .rc-entry-unread-' . $thirdTime)->text()), 'A comment of a player the viewer blocked is "new".');
        $entry = $crawler->filter('#sc-activity-' . $thirdTime . ' a.post-comments');
        self::assertStringNotContainsString(self::BLOCKED, $entry->outerHtml());
        self::assertSame('Comments, 1', $entry->attr('aria-label'));
    }

    /**
     * The result page's board names the people the viewer follows (docs/features/result-page.md) - a follow kept from
     * before the block must not bring the blocked player back
     */
    public function testBlockedPlayerIsNotOnTheBoardOfTheResultPage(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET favorite_players = :people WHERE id = :id', ['people' => json_encode([self::BLOCKED]), 'id' => self::BLOCKER]);
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $board = '/en/result/' . PuzzleSolvingTimeFixture::TIME_04 . '/board';

        $browser->request('GET', $board);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'No canary: the followed player is not on the board.');

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        $browser->request('GET', $board);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString(self::BLOCKED, (string) $browser->getResponse()->getContent());
    }

    /**
     * Puzzles people bring to an event (docs/features/collections/event-collections.md): the blocked player's puzzle is on
     * the event's page, the whole list and "Pick one for us" for a bystander, on none of them for a player in a block
     * relation with him - either way -, and the event's team sees it without a name or an id. (The picker shows three
     * puzzles at most, so his is the only one there.)
     */
    public function testABlockedPlayersPuzzlesAtAnEventAreNowhereEitherWayAndMaskedForTheTeam(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $collectionId = EventCollectionSeeding::ofEvent($connection, MarketplaceEventFixture::COMPETITION_SWAP_FAIR);
        EventCollectionSeeding::entry($connection, $collectionId, self::BLOCKED, PuzzleFixture::PUZZLE_9000);
        $parts = [
            '/en/events/' . MarketplaceEventFixture::COMPETITION_SWAP_FAIR_SLUG => '[data-event-collection]',
            '/en/event-puzzles/' . $collectionId => '[data-event-collection-page]',
            '/en/what-to-solve-next?event_collection=' . $collectionId . '&seed=abcd1234' => '.puzzle-picker-card, .card',
        ];
        $read = function (string $url, string $part) use ($browser): string {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);

            return implode('', $crawler->filter($part)->each(static fn (Crawler $node): string => $node->outerHtml()));
        };

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        foreach ($parts as $url => $part) {
            $content = $read($url, $part);
            self::assertStringContainsString(PuzzleFixture::PUZZLE_9000, $content, 'No canary: ' . $url);
            self::assertStringContainsString(self::BLOCKED_NAME, $content, 'No canary: ' . $url);
            self::assertStringContainsString('data-player-card="/en/puzzler-card/' . self::BLOCKED . '"', $content, 'No canary, no card: ' . $url);
        }

        TestingLogin::asPlayer($browser, self::BLOCKER);
        foreach ([[self::BLOCKER, self::BLOCKED], [self::BLOCKED, self::BLOCKER]] as [$who, $whom]) {
            $connection->executeStatement('DELETE FROM user_block');
            EventPhotoSeeding::block($connection, $who, $whom);

            foreach ($parts as $url => $part) {
                $content = $read($url, $part);
                self::assertStringNotContainsString(PuzzleFixture::PUZZLE_9000, $content, $url);
                self::assertStringNotContainsString(self::BLOCKED_NAME, $content, $url);
            }
        }

        EventPhotoSeeding::block($connection, self::BYSTANDER, self::BLOCKED);
        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $content = $read('/en/event-puzzles/' . $collectionId, '[data-event-collection-page]');
        self::assertStringContainsString('data-masked-bringer', $content);
        self::assertStringNotContainsString(self::BLOCKED, $content);
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content);
    }

    /**
     * The live video rooms of an online round (docs/features/online-competitions/venue-parts.md §0, §1): a camera is a
     * number, who it is says the `people` answer - the blocked one is missing there, so the page draws no camera, voice
     * or name of theirs (assets/online/live_session.js). For the blocker only: the blocked one is never told.
     */
    public function testThePeopleOfAnOnlineRoundLeaveTheBlockedOneOutForTheBlockerOnly(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE online_round SET video_enabled = true, participants_see_each_other = true WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $connection->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', [
            'player' => self::BLOCKED,
            'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS,
        ]);
        // The fixture participant with the link is PLAYER_REGULAR
        $people = function () use ($browser): string {
            $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people');
            self::assertResponseIsSuccessful();

            return (string) $browser->getResponse()->getContent();
        };

        $connection->executeStatement('DELETE FROM user_block');
        EventPhotoSeeding::block($connection, self::BLOCKED, PlayerFixture::PLAYER_REGULAR);
        self::assertStringContainsString('Arthur Anonymous', $people(), 'the blocked one is never told');

        $card = function () use ($browser): string {
            $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people/' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS . '/card');

            return (string) $browser->getResponse()->getContent();
        };
        // The card (part B, venue-parts.md §1) opens while only the other one blocks - no canary otherwise
        self::assertStringContainsString('profileUrl', $card());
        self::assertResponseIsSuccessful();

        EventPhotoSeeding::block($connection, PlayerFixture::PLAYER_REGULAR, self::BLOCKED);
        $content = $people();
        self::assertStringNotContainsString('Arthur Anonymous', $content);
        self::assertStringNotContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $content);
        $content = $card();
        self::assertResponseStatusCodeSame(404, 'the card of somebody the viewer blocked');
        self::assertStringNotContainsString(self::BLOCKED, $content);
    }

    /**
     * A ranking over time (leagues/ranking.md): somebody the viewer blocked is neither in the table nor behind an address
     * of their lines, and the places of the others stay. PLAYER_REGULAR blocks PLAYER_PRIVATE. The JSON and the embed have
     * no viewer, like every league's.
     */
    public function testABlockedPersonIsNowhereInARankingOverTime(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $data = $this->rankingData();
        $data->event('Spring', '2026-03-07 10:00:00', ['Hidden Hal' => ['seconds' => 1700, 'player' => PlayerFixture::PLAYER_PRIVATE], 'Robin Vale' => 1800]);
        $page = $data->published($data->ranking());
        $places = static fn (Crawler $crawler): array => $crawler->filter('[data-ranking-rows] .rk-place')->each(static fn (Crawler $place): string => trim($place->text()));
        $crawler = $browser->request('GET', $page);
        self::assertStringContainsString('Hidden Hal', $crawler->filter('[data-ranking-rows]')->text(), 'No canary');
        self::assertSame(['1', '2'], $places($crawler));
        $lines = (string) $crawler->filter('[data-ranking-rows] turbo-frame')->first()->attr('src');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', $page);
        self::assertStringNotContainsString('Hidden Hal', (string) $browser->getResponse()->getContent());
        self::assertSame(['2'], $places($crawler));
        $browser->request('GET', $lines);
        self::assertResponseStatusCodeSame(404, 'the lines of somebody the viewer blocked open by their address');
    }

    /**
     * A time-lapse video its owner lets others watch (venue.md §5 "Watching"): on the round's results page and its watch
     * page for a bystander; for whoever blocked the owner - and for whomever the owner blocked - neither the link nor
     * the page (404)
     */
    public function testATimelapseVideoOfTheBlockedPlayerIsNotThere(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition_participant SET player_id = :blocked WHERE id = :id', ['blocked' => self::BLOCKED, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $videoId = OnlineTimelapseScene::seed(self::getContainer());

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', OnlineTimelapseScene::RESULTS_PAGE);
        self::assertStringContainsString(OnlineTimelapseScene::watchPage($videoId), (string) $browser->getResponse()->getContent(), 'The results page shows no video to anyone - it is no canary.');
        $browser->request('GET', OnlineTimelapseScene::watchPage($videoId));
        self::assertResponseIsSuccessful();

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', OnlineTimelapseScene::RESULTS_PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($videoId, (string) $browser->getResponse()->getContent(), 'The blocker is shown the time-lapse of a player they blocked.');
        $browser->request('GET', OnlineTimelapseScene::watchPage($videoId));
        self::assertResponseStatusCodeSame(404);

        // The other way: the owner blocked the viewer
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKED, 'blocked' => self::BYSTANDER],
        );
        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', OnlineTimelapseScene::RESULTS_PAGE);
        self::assertStringNotContainsString($videoId, (string) $browser->getResponse()->getContent(), 'A player sees the time-lapse of somebody who blocked them.');
        $browser->request('GET', OnlineTimelapseScene::watchPage($videoId));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * An unofficial result on the round's results page (venue-parts.md §5): the blocked player's accepted time is not
     * there for the blocker
     */
    public function testAnUnofficialResultOfTheBlockedPlayerIsNotThere(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        UnofficialResultsScene::seed($database, ['Sent Under Another Name'], playerId: self::BLOCKED);

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', UnofficialResultsScene::RESULTS_PAGE);
        self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'The unofficial results name nobody - it is no canary.');
        self::assertStringContainsString('data-player-card="/en/puzzler-card/' . self::BLOCKED . '"', (string) $browser->getResponse()->getContent(), 'No canary: the name opens no card.');

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', UnofficialResultsScene::RESULTS_PAGE);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content, 'The blocker is shown the unofficial result of a player they blocked.');
        self::assertStringNotContainsString('Sent Under Another Name', $content);
        self::assertStringNotContainsString(self::BLOCKED, $content);
    }

    /**
     * Who's going on the event page: the name opens the player card - for the blocker neither the row nor the card
     */
    public function testWhosGoingOnTheEventPageLeavesOutTheBlockedPlayer(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->insert('competition_participant', [
            'id' => Uuid::uuid7()->toString(),
            'name' => 'Going Under Another Name',
            'source' => 'imported',
            'player_id' => self::BLOCKED,
            'competition_id' => CompetitionFixture::COMPETITION_WJPC_2024,
        ]);
        $this->block();

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        $browser->request('GET', '/en/events/wjpc-2024');
        self::assertStringContainsString('data-player-card="/en/puzzler-card/' . self::BLOCKED . '"', (string) $browser->getResponse()->getContent(), 'No canary: the name opens no card.');

        TestingLogin::asPlayer($browser, self::BLOCKER);
        $browser->request('GET', '/en/events/wjpc-2024');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Going Under Another Name', (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString(self::BLOCKED, (string) $browser->getResponse()->getContent());
    }

    /**
     * Giveaways of an online event (venue-parts.md §6): a winner the viewer blocked is left out of the event page's and
     * the round results page's list for them
     */
    public function testAGiveawayWinnerTheViewerBlockedIsNotThere(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $participant = OnlineGiveawaysScene::person($database, 'Gwen Giveaway', self::BLOCKED);
        OnlineGiveawaysScene::seed($database, participantId: $participant);
        $database->executeStatement("UPDATE competition_participant SET connected_via = 'organiser' WHERE id = :id", ['id' => $participant]);

        TestingLogin::asPlayer($browser, self::BYSTANDER);
        foreach ([OnlineGiveawaysScene::EVENT_PAGE, OnlineGiveawaysScene::RESULTS_PAGE] as $page) {
            $browser->request('GET', $page);
            self::assertStringContainsString('Gwen Giveaway', (string) $browser->getResponse()->getContent(), "{$page}: the winner is not listed - it is no canary.");
            self::assertStringContainsString('data-player-card="/en/puzzler-card/' . self::BLOCKED . '"', $browser->getCrawler()->filter('[data-online-giveaways]')->outerHtml(), "{$page}: the winner's name opens no card.");
        }

        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKER, 'blocked' => self::BLOCKED],
        );
        TestingLogin::asPlayer($browser, self::BLOCKER);
        foreach ([OnlineGiveawaysScene::EVENT_PAGE, OnlineGiveawaysScene::RESULTS_PAGE] as $page) {
            $browser->request('GET', $page);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('Gwen Giveaway', (string) $browser->getResponse()->getContent(), "{$page}: the blocker is shown a giveaway winner they blocked.");
        }
    }

    /**
     * The online venue's stage (venue-parts.md §3) names nobody - a host is their random hall id - but a host the link's
     * player blocked keeps no picture: `hidden`, no camera. The personal link is PLAYER_REGULAR's, so they block here.
     */
    public function testTheStageShowsNoPictureOfABlockedHost(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        OnlineStageScene::seed(self::getContainer(), self::BLOCKED);

        foreach ([OnlineStageScene::READ, OnlineStageScene::READ_GUEST] as $read) {
            $browser->request('GET', $read);
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('"speaker":{"kind":"host"', $content, "{$read}: no host on the stage - it is no canary.");
            self::assertStringNotContainsString('"hidden"', $content, $read);
        }

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => self::BLOCKED],
        );
        $browser->request('GET', OnlineStageScene::READ);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('"speaker":{"kind":"host","video":null,"hidden":true}', $content, 'the blocker is shown a host they blocked');
        self::assertStringContainsString('"cameras":[{"kind":"host","video":null,"hidden":true}]', $content);
        self::assertStringNotContainsStringIgnoringCase(self::BLOCKED, $content);
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content);
    }

    /**
     * The Stage has no Live scene since A0 (venue-parts.md §3 "As built: A0"): its answer carries no puzzle camera for
     * anybody, a blocked player's least of all - the lounge's Puzzle wall (`venue`) is where a finisher watches others
     * solve (next test). The Broadcast's Live (B) brings its own case
     */
    public function testTheStageShowsNoPuzzleCameraOfABlockedPlayer(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        OnlineStageScene::seed(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        OnlineStageScene::live(self::getContainer(), PlayerFixture::PLAYER_ADMIN, self::BLOCKED);

        $browser->request('GET', OnlineStageScene::READ);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('"live":true', $content, 'the host is not on the stage - it is no canary.');
        self::assertStringNotContainsString('"wall"', $content);

        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => self::BLOCKED],
        );
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(OnlineStageScene::COMPETITION);
        OnlineStageScene::forget(self::getContainer());
        $browser->request('GET', OnlineStageScene::READ);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('"wall"', $content, 'the blocker is shown puzzle cameras on the stage');
        self::assertStringNotContainsStringIgnoringCase(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $content);
        self::assertStringNotContainsStringIgnoringCase(self::BLOCKED, $content);
        self::assertStringNotContainsString(self::BLOCKED_NAME, $content);
    }

    /**
     * A puzzle camera never crosses a block - either way, like a lounge camera (the coordinator's decision, 2026-12-21): on
     * the stage (which shows none since A0), the lounge's Puzzle wall (`venue` → `wall`) and the round's strip of "other participants"
     * (`people` → `strip`). The finisher (PLAYER_REGULAR) and the solver (BLOCKED) - first the finisher blocks, then the
     * solver blocks the finisher.
     */
    public function testAPuzzleCameraNeverCrossesABlockEitherWay(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        OnlineStageScene::seed($container, PlayerFixture::PLAYER_ADMIN);
        OnlineStageScene::live($container, PlayerFixture::PLAYER_ADMIN, self::BLOCKED);
        $arthur = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
        $database = $container->get(Connection::class);
        /** @return array{stage: string, venue: string, strip: null|bool} */
        $read = static function () use ($browser, $container, $arthur): array {
            $container->get(OnlinePeopleDirectory::class)->forget(OnlineStageScene::COMPETITION);
            $container->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
            OnlineStageScene::forget($container);
            $answers = [];

            foreach (['stage', 'venue', 'people'] as $endpoint) {
                $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/' . $endpoint);
                self::assertResponseIsSuccessful($endpoint);
                $answers[$endpoint] = (string) $browser->getResponse()->getContent();
            }

            $people = json_decode($answers['people'], true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($people);
            self::assertIsArray($people['people'] ?? null);
            $strip = null;

            foreach ($people['people'] as $person) {
                if (is_array($person) && ($person['id'] ?? null) === $arthur) {
                    $strip = ($person['strip'] ?? false) === true;
                }
            }

            return ['stage' => $answers['stage'], 'venue' => $answers['venue'], 'strip' => $strip];
        };
        $onWall = '"wall":[{"kind":"participant","id":"' . $arthur . '"}]';

        $before = $read();
        self::assertStringNotContainsString('"wall"', $before['stage'], 'The Stage shows no puzzle camera (venue-parts.md §3 "As built: A0").');
        self::assertStringContainsString($onWall, $before['venue'], 'The solver is not on the lounge\'s wall - no canary.');
        self::assertTrue($before['strip'], 'The solver is not on the strip - no canary.');

        // The finisher blocked the solver
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => self::BLOCKED],
        );
        $blocked = $read();
        self::assertStringNotContainsStringIgnoringCase($arthur, $blocked['stage'], 'The stage shows the blocker the camera of whom they blocked.');
        self::assertStringContainsString('"wall":[]', $blocked['venue'], 'The lounge shows the blocker the camera of whom they blocked.');
        self::assertNull($blocked['strip'], 'Whom the viewer blocked is in their `people`.');

        // The solver blocked the finisher
        $database->executeStatement('DELETE FROM user_block WHERE blocker_id = :blocker AND blocked_id = :blocked', ['blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => self::BLOCKED]);
        $lifted = $read();
        self::assertTrue($lifted['strip'], 'The block lifted - no canary.');
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::BLOCKED, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );
        $blocker = $read();
        self::assertStringNotContainsStringIgnoringCase($arthur, $blocker['stage'], 'The stage shows the blocked player the camera of who blocked them.');
        self::assertStringContainsString('"wall":[]', $blocker['venue'], 'The lounge shows the blocked player the camera of who blocked them.');
        self::assertNotTrue($blocker['strip'], 'The strip shows the blocked player who blocked them.');
    }

    /**
     * A person on the stage (venue-parts.md §3 "People on the stage") is not on the stage of somebody who blocked them,
     * nor of somebody they blocked (as the lounge hides a camera from its blockers): no picture, no id
     */
    public function testAStageGuestIsNotOnTheStageEitherWayOfABlock(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        OnlineStageScene::seed(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        OnlineStageScene::standGuest(self::getContainer(), PlayerFixture::PLAYER_ADMIN, self::BLOCKED);
        $connection = self::getContainer()->get(Connection::class);

        foreach ([OnlineStageScene::READ, OnlineStageScene::READ_GUEST] as $read) {
            $browser->request('GET', $read);
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString(OnlineStageScene::GUEST_VIDEO, $content, "{$read}: nobody on the stage - it is no canary.");
            self::assertStringContainsString(OnlineStageScene::GUEST, $content, $read);
        }

        foreach ([[PlayerFixture::PLAYER_REGULAR, self::BLOCKED], [self::BLOCKED, PlayerFixture::PLAYER_REGULAR]] as [$blocker, $blocked]) {
            $connection->executeStatement('DELETE FROM user_block WHERE blocker_id IN (:a, :b)', ['a' => PlayerFixture::PLAYER_REGULAR, 'b' => self::BLOCKED]);
            $connection->executeStatement(
                "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
                ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
            );

            $browser->request('GET', OnlineStageScene::READ);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('"speaker":{"kind":"host"', $content, 'the stage itself stays');
            self::assertStringNotContainsString(OnlineStageScene::GUEST_VIDEO, $content, "{$blocker} blocked {$blocked}");
            self::assertStringNotContainsString(OnlineStageScene::GUEST, $content, "{$blocker} blocked {$blocked}");
            self::assertStringNotContainsStringIgnoringCase(self::BLOCKED, $content);

            // Somebody outside the block still sees the guest
            $browser->request('GET', OnlineStageScene::READ_GUEST);
            self::assertStringContainsString(OnlineStageScene::GUEST_VIDEO, (string) $browser->getResponse()->getContent());
        }
    }

    /**
     * The stage's voices alone (decided 2026-12-29: every link of a draft's test run hears its hosts, and everybody hears
     * them while solving): a guest standing there is not heard either way of a block
     */
    public function testAStageGuestIsNotHeardEitherWayOfABlockInADraftNorWhileSolving(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        OnlineStageScene::seed(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        OnlineStageScene::standGuest(self::getContainer(), PlayerFixture::PLAYER_ADMIN, self::BLOCKED);
        $connection = self::getContainer()->get(Connection::class);
        // The guest is done with the round: a solver never stands on the stage
        $connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 900 WHERE participant_id = :id', ['id' => OnlineStageScene::GUEST]);
        $voices = static function (string $read) use ($browser): array {
            OnlineStageScene::forget(self::getContainer());
            $browser->request('GET', $read);
            self::assertResponseIsSuccessful($read);
            $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($answer);
            self::assertNull($answer['stage'], "{$read}: the voices alone");
            self::assertIsArray($answer['voices']);

            return $answer['voices'];
        };
        $scenes = [
            'a draft' => ['', 'UPDATE competition SET is_draft = true WHERE id = :id', OnlineStageScene::COMPETITION],
            'solving' => ['?hear=1', "UPDATE competition_round SET starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id", OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        ];

        foreach ($scenes as $scene => [$query, $sql, $id]) {
            $connection->executeStatement('DELETE FROM user_block WHERE blocker_id IN (:a, :b)', ['a' => PlayerFixture::PLAYER_REGULAR, 'b' => self::BLOCKED]);
            $connection->executeStatement($sql, ['id' => $id]);
            self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();

            self::assertContains(OnlineStageScene::GUEST_VIDEO, $voices(OnlineStageScene::READ . $query), "{$scene}: the guest is not heard before the block - it is no canary.");

            foreach ([[PlayerFixture::PLAYER_REGULAR, self::BLOCKED], [self::BLOCKED, PlayerFixture::PLAYER_REGULAR]] as [$blocker, $blocked]) {
                $connection->executeStatement('DELETE FROM user_block WHERE blocker_id IN (:a, :b)', ['a' => PlayerFixture::PLAYER_REGULAR, 'b' => self::BLOCKED]);
                $connection->executeStatement(
                    "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
                    ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
                );
                self::assertNotContains(OnlineStageScene::GUEST_VIDEO, $voices(OnlineStageScene::READ . $query), "{$scene}: {$blocker} blocked {$blocked}");
                self::assertContains(OnlineStageScene::GUEST_VIDEO, $voices(OnlineStageScene::READ_GUEST . $query), "{$scene}: somebody outside the block hears the guest");
            }
        }
    }

    /**
     * "Watch the stage" (venue-parts.md §3 "As built: S"), signed in: a host the viewer blocked keeps the voice but no
     * picture, id or name - `hidden`, as on the compete pages - in the state and in its people
     */
    public function testWatchTheStageShowsNoPictureOfABlockedHost(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        StageWatchScene::open(self::getContainer(), self::BLOCKED);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $before = $this->stageWatch($browser);
        self::assertStringContainsString('"speaker":{"kind":"host","video":"' . StageWatchScene::HOST_VIDEO . '"', $before, 'No host on the stage - it is no canary.');

        $this->blockBetween(PlayerFixture::PLAYER_REGULAR, self::BLOCKED);
        $after = $this->stageWatch($browser);
        self::assertStringContainsString('"speaker":{"kind":"host","video":null,"hidden":true}', $after, 'the blocker is shown a host they blocked');
        self::assertStringNotContainsString(StageWatchScene::HOST_VIDEO, $after);
        self::assertStringNotContainsStringIgnoringCase(self::BLOCKED, $after);
        self::assertStringNotContainsString(self::BLOCKED_NAME, $after);
    }

    /**
     * A person standing on the stage is not on "Watch the stage" of somebody who blocked them, nor of somebody they
     * blocked: no picture, no name - a guest of the page still sees them
     */
    public function testWatchTheStageLeavesOutAGuestEitherWayOfABlock(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        StageWatchScene::open($container, PlayerFixture::PLAYER_ADMIN);
        OnlineStageScene::standGuest($container, PlayerFixture::PLAYER_ADMIN, self::BLOCKED);

        $guest = $this->stageWatch($browser);
        self::assertStringContainsString(OnlineStageScene::GUEST_VIDEO, $guest, 'Nobody stands on the stage - it is no canary.');
        self::assertStringNotContainsStringIgnoringCase(OnlineStageScene::GUEST, $guest, 'never a participant id');

        foreach ([[PlayerFixture::PLAYER_REGULAR, self::BLOCKED], [self::BLOCKED, PlayerFixture::PLAYER_REGULAR]] as [$blocker, $blocked]) {
            $this->blockBetween($blocker, $blocked);
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $content = $this->stageWatch($browser);
            self::assertStringContainsString('"speaker":{"kind":"host"', $content, 'the stage itself stays');
            self::assertStringNotContainsString(OnlineStageScene::GUEST_VIDEO, $content, "{$blocker} blocked {$blocked}");
            self::assertStringNotContainsStringIgnoringCase(self::BLOCKED, $content);
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content);
            $browser->getCookieJar()->clear();
        }
    }

    /**
     * The results beside "Watch the stage": a result of somebody the viewer blocked (or who blocked them) is left out
     */
    public function testWatchTheStageResultsLeaveOutABlockedPlayer(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        StageWatchScene::open($container, PlayerFixture::PLAYER_ADMIN);
        // Olivia (PLAYER_REGULAR) finished with an official result
        OnlineStageScene::live($container, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_ADMIN);
        $results = function () use ($browser): array {
            $this->stageWatch($browser);
            $browser->request('GET', StageWatchScene::STATE);
            $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($answer);
            self::assertIsArray($answer['results'] ?? null);

            return $answer['results'];
        };

        TestingLogin::asPlayer($browser, self::BLOCKED);
        self::assertCount(1, $results(), 'No result on the board - it is no canary.');

        foreach ([[self::BLOCKED, PlayerFixture::PLAYER_REGULAR], [PlayerFixture::PLAYER_REGULAR, self::BLOCKED]] as [$blocker, $blocked]) {
            $this->blockBetween($blocker, $blocked);
            self::assertSame([], $results(), "{$blocker} blocked {$blocked}");
            self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $this->stageWatch($browser));
        }
    }

    /**
     * `…/stage/watch/state` + `…/people` of the Online Test Cup, read again at once (the people and the stage forgotten)
     */
    private function stageWatch(KernelBrowser $browser): string
    {
        $container = self::getContainer();
        $container->get(OnlinePeopleDirectory::class)->forget(OnlineStageScene::COMPETITION);
        OnlineStageScene::forget($container);
        $content = '';

        foreach ([StageWatchScene::STATE, StageWatchScene::PEOPLE] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            $content .= (string) $browser->getResponse()->getContent();
        }

        return $content;
    }

    private function blockBetween(string $blocker, string $blocked): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('DELETE FROM user_block WHERE blocker_id IN (:a, :b) AND blocked_id IN (:a, :b)', ['a' => $blocker, 'b' => $blocked]);
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
        );
    }

    /**
     * "Watch the broadcast" (venue-parts.md §3 "As built: B"), signed in: a result of somebody the viewer blocked (or
     * who blocked them) is not in its live results - neither in the page's first answer nor in its state
     */
    public function testWatchTheBroadcastResultsLeaveOutABlockedPlayer(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        BroadcastWatchScene::open($container, PlayerFixture::PLAYER_ADMIN);
        // Olivia (PLAYER_REGULAR) finished with an official result
        OnlineStageScene::live($container, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_ADMIN);
        $read = function () use ($browser, $container): array {
            $container->get(OnlinePeopleDirectory::class)->forget(OnlineStageScene::COMPETITION);
            OnlineStageScene::forget($container);
            $browser->request('GET', BroadcastWatchScene::PAGE);
            self::assertResponseIsSuccessful();
            $page = (string) $browser->getResponse()->getContent();
            $browser->request('GET', BroadcastWatchScene::STATE);
            self::assertResponseIsSuccessful();
            $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($answer);
            self::assertIsArray($answer['results'] ?? null);

            return [$page, $answer['results']];
        };

        TestingLogin::asPlayer($browser, self::BLOCKED);
        [$page, $results] = $read();
        self::assertCount(1, $results, 'No result on the board - it is no canary.');
        // Her result carries the name she is entered with (Olivia's participant row)
        self::assertStringContainsString('Olivia Online', $page, 'No result in the page - it is no canary.');

        foreach ([[self::BLOCKED, PlayerFixture::PLAYER_REGULAR], [PlayerFixture::PLAYER_REGULAR, self::BLOCKED]] as [$blocker, $blocked]) {
            $this->blockBetween($blocker, $blocked);
            [$page, $results] = $read();
            self::assertSame([], $results, "{$blocker} blocked {$blocked}");
            self::assertStringNotContainsString('Olivia Online', $page, "{$blocker} blocked {$blocked}");
            self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $page, "{$blocker} blocked {$blocked}");
        }
    }

    /**
     * What waits for a moderator on a puzzle: the suggestion stays (its field waits for everybody), who sent it is not
     * told to a viewer who blocked them - a moderator sees everybody, whomever they blocked for themselves.
     */
    public function testTheWaitingListNeverNamesABlockedPlayerToTheBlocker(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        foreach (['puzzle_change_request' => PuzzleReportFixture::CHANGE_REQUEST_PENDING, 'puzzle_merge_request' => PuzzleReportFixture::MERGE_REQUEST_PENDING] as $table => $id) {
            $database->executeStatement("UPDATE {$table} SET reporter_id = :blocked WHERE id = :id", ['blocked' => self::BLOCKED, 'id' => $id]);
        }
        $this->block();

        $list = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '/pending-proposals';
        $window = ['HTTP_TURBO_FRAME' => 'modal-frame'];
        $surfaces = [
            'page' => [$list, []],
            'window' => [$list, $window],
        ];
        $ask = static function (string $viewer, string $url, array $server) use ($browser): string {
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', $url, server: $server);
            self::assertResponseIsSuccessful();

            return (string) $browser->getResponse()->getContent();
        };

        foreach ($surfaces as $surface => [$url, $server]) {
            self::assertSame(2, substr_count($ask(PlayerFixture::PLAYER_REGULAR, $url, $server), self::BLOCKED_NAME), "The {$surface} names them to nobody - no canary.");

            $content = $ask(self::BLOCKER, $url, $server);
            self::assertStringContainsString('Merge 2 puzzles', $content, "The {$surface} does not list the suggestion.");
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, "The {$surface} names a player the viewer blocked.");
            self::assertStringNotContainsString(self::BLOCKED, $content, "The {$surface} carries the id of a player the viewer blocked.");
        }

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(self::BLOCKER));
        self::assertSame(2, substr_count($ask(self::BLOCKER, $list, $window), self::BLOCKED_NAME), 'A moderator does not see who sent it.');
    }

    /**
     * Whom a player lent a puzzle to and borrowed one from (docs/features/collections/loan-names.md): for whoever blocked that person
     * the puzzle stays and the name goes. The player whose loans they are reads them as ever (bilateral history), and so does
     * the blocked side - one row, one direction, and nothing on a page tells of it
     */
    public function testSomebodyElsesLoansDoNotNameABlockedPlayerToTheBlocker(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $lender = PlayerFixture::PLAYER_REGULAR;
        $database->update('player', ['lend_borrow_list_visibility' => 'public', 'unsolved_puzzles_visibility' => 'public'], ['id' => $lender]);
        $database->update('collection', ['visibility' => 'public'], ['id' => CollectionFixture::COLLECTION_PRIVATE]);
        // One they have not solved, so it stands among their unsolved puzzles
        $database->update('lent_puzzle', ['puzzle_id' => PuzzleFixture::PUZZLE_9000], ['owner_player_id' => self::BLOCKED, 'current_holder_player_id' => $lender]);
        $pages = [
            '/en/collection/' . CollectionFixture::COLLECTION_PRIVATE => ['Lent to ' . self::BLOCKED_NAME],
            '/en/unsolved-puzzles/' . $lender => ['From ' . self::BLOCKED_NAME],
            '/en/lend-borrow-list/' . $lender => ['Lent to ' . self::BLOCKED_NAME, 'From ' . self::BLOCKED_NAME],
        ];
        $named = static function (string $viewer) use ($browser, $pages): void {
            TestingLogin::asPlayer($browser, $viewer);

            foreach ($pages as $url => $labels) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful();

                foreach ($labels as $label) {
                    self::assertStringContainsString($label, (string) $browser->getResponse()->getContent(), $viewer . ' reads no name on ' . $url);
                }

                if (CollectionListAnswers::areFetchedBy($url)) {
                    $browser->request('GET', CollectionListAnswers::address($url) . '/data.json');
                    self::assertStringContainsStringIgnoringCase(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), $viewer . ' finds no name on ' . $url);
                }
            }
        };

        $this->blockBetween(self::BLOCKER, self::BLOCKED);
        $named(self::BYSTANDER);
        $named($lender);
        TestingLogin::asPlayer($browser, self::BLOCKER);

        foreach (array_keys($pages) as $url) {
            $page = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content, $url);
            self::assertStringNotContainsString(self::BLOCKED, $content, $url);
            [$puzzle, $label] = str_contains($url, 'unsolved') ? [PuzzleFixture::PUZZLE_9000, 'Borrowed'] : [PuzzleFixture::PUZZLE_1500_02, 'Lent'];
            self::assertContains($label, $page->filter('[data-puzzle-id="' . $puzzle . '"] .label-pill')->each(static fn (Crawler $pill): string => $pill->text()), $url);

            if (CollectionListAnswers::areFetchedBy($url)) {
                $answers = CollectionListAnswers::everything($browser, $url, [$puzzle]);
                self::assertStringContainsString($puzzle, $answers, $url);
                self::assertStringNotContainsStringIgnoringCase(self::BLOCKED_NAME, $answers, "What {$url} fetches");
                self::assertStringNotContainsString(self::BLOCKED, $answers, "What {$url} fetches");
            }
        }

        $this->blockBetween(self::BLOCKED, self::BLOCKER);
        $named(self::BLOCKER);
    }

    /**
     * The card of a round on the lock screen is read by whoever holds the phone: it says nothing of the partner at all
     */
    public function testTheCardOfARoundNeverNamesABlockedPartner(): void
    {
        self::createClient();
        $this->pairInARound(self::BLOCKER, self::BLOCKED, self::BLOCKED_NAME);
        $said = $this->everythingTheRoundCardSaysTo(self::BLOCKER);

        self::assertStringNotContainsString(self::BLOCKED_NAME, $said);
        self::assertStringNotContainsString(self::BLOCKED, $said);
    }

    /**
     * The people of a stopwatch (docs/features/stopwatch.md "Together"): the window does not offer a blocked player. Who was put on
     * the list before stays there, as in the form of a result - the owner did it themselves
     */
    public function testAStopwatchOffersNoBlockedPlayer(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $database = self::getContainer()->get(Connection::class);
            $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::BLOCKED]);
            self::assertIsString($code);
            $database->executeStatement('UPDATE player SET favorite_players = :people WHERE id = :id', ['people' => json_encode([self::BLOCKED]), 'id' => self::BLOCKER]);
            $stopwatchId = Uuid::uuid7();
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new PrepareStopwatch($stopwatchId, PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, null, ['#' . $code]));
            TestingLogin::asPlayer($browser, self::BLOCKER);

            $browser->request('GET', '/en/stopwatch-people/new');
            self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent(), 'Not offered before the block either - no canary.');

            $this->block();
            $browser->request('GET', '/en/stopwatch-people/new');
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent());
            self::assertStringNotContainsString('#' . strtoupper($code), (string) $browser->getResponse()->getContent());

            $browser->request('GET', '/en/stopwatch-people/' . $stopwatchId->toString());
            self::assertStringContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent());
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * A stopwatch to join (docs "Joining"): a block between its owner and who came with the code closes it for them, with the words of
     * a code that never was. Somebody they blocked among the others is not named, only said to be there - and nobody hears of a block
     * against themselves
     */
    public function testAStopwatchToJoinNamesNobodyBlocked(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $browser->disableReboot();
            $code = self::getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::BLOCKED]);
            self::assertIsString($code);
            [, $theirs] = $this->stopwatchToJoin(self::BLOCKED);
            [, $amongOthers] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR, ['#' . $code]);
            [, $ofTheBlocker] = $this->stopwatchToJoin(self::BLOCKER);
            TestingLogin::asPlayer($browser, self::BLOCKER);
            self::assertStringContainsString(self::BLOCKED_NAME, $browser->request('GET', '/s/' . $theirs)->filter('[data-testid="stopwatch-join"]')->text(), 'Not named before the block - no canary.');

            $this->block();
            $page = $browser->request('GET', '/s/' . $theirs);
            self::assertCount(1, $page->filter('[data-testid="stopwatch-code-dead"]'));
            self::assertStringNotContainsString(self::BLOCKED_NAME, $page->html());

            $page = $browser->request('GET', '/s/' . $amongOthers);
            self::assertStringContainsString('Somebody you blocked is in this stopwatch.', $page->filter('[data-testid="stopwatch-join"]')->text());
            self::assertStringNotContainsString(self::BLOCKED_NAME, $page->html());

            TestingLogin::asPlayer($browser, self::BLOCKED);
            self::assertCount(1, $browser->request('GET', '/s/' . $ofTheBlocker)->filter('[data-testid="stopwatch-code-dead"]'));
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * Everybody at their own pace (docs "Own pace"): somebody they blocked is another puzzler in the list, for them alone
     */
    public function testTheOthersAtTheirPaceNameNobodyBlocked(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $browser->disableReboot();
            $id = $this->stopwatchForEach(PlayerFixture::PLAYER_REGULAR, [self::BLOCKED, self::BLOCKER]);
            TestingLogin::asPlayer($browser, self::BLOCKER);
            self::assertStringContainsString(self::BLOCKED_NAME, $this->othersOnTheirPace($browser, $id), 'Not named before the block - no canary.');

            $this->block();
            $content = $this->othersOnTheirPace($browser, $id);
            self::assertStringNotContainsString(self::BLOCKED_NAME, $content);
            self::assertStringNotContainsString(self::BLOCKED, $content);
            self::assertStringContainsString('another puzzler', $content);

            TestingLogin::asPlayer($browser, self::BLOCKED);
            self::assertStringNotContainsString('another puzzler', $this->othersOnTheirPace($browser, $id));
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * One clock on several phones (docs "The same clock"): who joined saves the result for all. Once it would name somebody they
     * blocked they get no form, and the page they are led to names nobody
     */
    public function testTheFormOfASharedClockHasNobodyBlocked(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'everybody');

        try {
            $browser = self::createClient();
            $browser->disableReboot();
            $id = $this->stopwatchOnPhones(PlayerFixture::PLAYER_REGULAR, [self::BLOCKED, self::BLOCKER]);
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new StartStopwatch(Uuid::fromString($id), PlayerFixture::PLAYER_REGULAR_USER_ID, null, 60_000));
            TestingLogin::asPlayer($browser, self::BLOCKER);
            $form = $browser->request('GET', '/en/save-stopwatch/' . $id);
            self::assertStringContainsString(self::BLOCKED_NAME, $form->filter('[data-controller~="copuzzler-picker"]')->html(), 'Not named before the block - no canary.');

            // No form without them either, that would be a wrong result: the owner saves, and nothing says why
            $this->block();
            $browser->request('GET', '/en/save-stopwatch/' . $id);
            self::assertResponseRedirects('/en/stopwatch/' . $id);
            $browser->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString(self::BLOCKED_NAME, (string) $browser->getResponse()->getContent());

            // Stopped and saved by whom they blocked: in the row, in what the script is given, in the window, in the list of stopwatches and in the message
            foreach ($this->pagesAfterStopAndSavingBy($browser, self::BLOCKED, $id) as $address => $content) {
                self::assertStringNotContainsString(self::BLOCKED_NAME, $content, $address);
            }
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * "Eva wants to puzzle with you" (docs "The invitation"): a block after it went out takes the line in the bell and the row on the
     * shelf away, whoever of the two made it
     */
    public function testAnInvitationOfABlockedPlayerIsGone(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $browser->disableReboot();
            $database = self::getContainer()->get(Connection::class);

            foreach ([[self::BLOCKED, self::BLOCKER], [self::BLOCKER, self::BLOCKED]] as [$owner, $invited]) {
                $database->executeStatement('DELETE FROM user_block');
                $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $invited]);
                self::assertIsString($code);
                $this->stopwatchToJoin($owner, ['#' . $code]);
                $this->sendInvitations();
                TestingLogin::asPlayer($browser, $invited);

                foreach (['/en/notifications' => 'stopwatch-invitation-notification', '/en/stopwatch?new=1' => 'stopwatch-invitation'] as $address => $mark) {
                    self::assertCount(1, $browser->request('GET', $address)->filter('[data-testid="' . $mark . '"]'), "{$address}: not there before the block - no canary.");
                }

                $this->block();

                foreach (['/en/notifications' => 'stopwatch-invitation-notification', '/en/stopwatch?new=1' => 'stopwatch-invitation'] as $address => $mark) {
                    self::assertCount(0, $browser->request('GET', $address)->filter('[data-testid="' . $mark . '"]'), $address);
                }
            }
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }
}

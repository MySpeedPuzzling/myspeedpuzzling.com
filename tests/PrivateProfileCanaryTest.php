<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Tests\LiveCard\SaysRoundCards;
use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\LeagueReaderPartsTest;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\WithRankingData;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use SpeedPuzzling\Web\Message\AddPuzzleTracking;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\InviteToStudio;
use SpeedPuzzling\Web\Message\JoinOnlineRound;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Value\EstimatesLineUpPeople;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Events\RegistrationPlacesChanged;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\MessageBusInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\DeclaredAdvancementStep;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\PublishedStanding;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\SolveAllBlockSetup;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PartnerFinderFixture;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use SpeedPuzzling\Web\Tests\HiddenResults\HiddenResultApiCanary;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\UnofficialResults\UnofficialResultsScene;
use SpeedPuzzling\Web\Tests\OnlineGiveaways\OnlineGiveawaysScene;
use SpeedPuzzling\Web\Tests\OnlineStage\OnlineStageScene;
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\OnlineBroadcast\BroadcastWatchScene;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SuspiciousTimesFixture;
use SpeedPuzzling\Web\Message\GrantModeratorRole;

/**
 * A private player is shown to the players on their allow list and to NOBODY else
 * (docs/features/private-profile-allow-list.md). The read side has no chokepoint - every query is
 * hand-written SQL - so nothing but a test can notice a page that gives a private player away.
 *
 * PrivateProfileViewerFixture: PLAYER_PRIVATE ("Jane Smith") allows PLAYER_WITH_FAVORITES only.
 * Every page is fetched as a guest, as signed-in strangers (a member, an admin outside /admin) and
 * as the friend. **Add every new page that lists players here.**
 */
final class PrivateProfileCanaryTest extends WebTestCase
{
    use SaysRoundCards;
    use WithRankingData;

    use InteractsWithLiveComponents;
    use SpotlightSeeding;

    use AnalyticsStudioTesting;
    use UnfinishedResultSeeding;
    use RelaxSolveSeeding;
    use TrackerlessTimeSeeding;
    use ParticipantLinkSuggestionsSeeding;
    use TimesBoardSnapshotSwitch;
    use LeaderboardSeeding;
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;
    use InsightsLadderSeeding;
    use HomeFeedSeeding;
    use LiveVideoTesting;
    use ClonesSolvingTimes;

    private const string OWNER = PlayerFixture::PLAYER_PRIVATE;
    private const string OWNER_NAME = 'Jane Smith';
    private const string HER_CARD = '/en/puzzler-card/' . self::OWNER;
    private const string FRIEND = PlayerFixture::PLAYER_WITH_FAVORITES;

    /** Signed-in viewers the owner never allowed: a paying member and an admin */
    private const array STRANGERS = [
        'member' => PlayerFixture::PLAYER_WITH_STRIPE,
        'admin' => PlayerFixture::PLAYER_ADMIN,
    ];

    /**
     * The other people's times beside a time raised as too slow: hers are for admins only, like her own cases
     * (TimeVerificationPrivacy) - a moderator gets neither her line nor a count she is in, not even a friend of hers.
     */
    public function testTheTimeVerificationPageShowsHerTimesToAdminsOnly(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(self::FRIEND));
        $this->cloneSolvingTime(SuspiciousTimesFixture::TIME_STEADY_TYPO, ['player_id' => self::OWNER, 'seconds_to_solve' => 7200]);
        $others = static function (string $viewer) use ($browser): Crawler {
            TestingLogin::asPlayer($browser, $viewer);

            return $browser->request('GET', '/admin/time-verification?tab=slow')->filter('#case-' . SuspiciousTimesFixture::CASE_PENDING_SLOW . ' [data-testid="slow-comparison"]');
        };

        $moderator = $others(self::FRIEND);
        self::assertSame("Nobody else's time here to compare with yet.", $moderator->text());
        self::assertStringNotContainsString(self::OWNER, (string) $browser->getResponse()->getContent());

        $admin = $others(PlayerFixture::PLAYER_ADMIN);
        self::assertStringContainsString(self::OWNER_NAME, $admin->text());
        self::assertStringContainsString('(private profile)', $admin->text());
        self::assertStringContainsString('0 of 1 other person', $admin->text());
    }

    /**
     * Messages of an online round (venue-parts.md §2): the hosts' list names a private player who wrote to them by the
     * organiser's name only - no profile name, player id or code -, and a host's message to everybody carries no name
     */
    public function testRoundMessagesCarryNothingOfAPrivatePlayer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition_participant SET player_id = :owner WHERE id = :id', ['owner' => self::OWNER, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $database->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, author_id, text, received_at, seq)
             VALUES (gen_uuid_v7(), :competition, :round, 'to_hosts', 'problem', :participant, NULL, NULL, " . TestClock::SQL_NOW . ", NULL),
                    (gen_uuid_v7(), :competition, :round, 'to_all', 'text', NULL, :owner, 'Restart in 2 minutes', " . TestClock::SQL_NOW . ', 1)',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'owner' => self::OWNER],
        );
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);

        TestingLogin::asPlayer($browser, self::STRANGERS['admin']);
        $browser->request('GET', '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/messages');
        self::assertResponseIsSuccessful();
        $hosts = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Arthur Anonymous', $hosts, 'The message is not listed - no canary.');

        $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/messages');
        self::assertResponseIsSuccessful();
        $phone = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Restart in 2 minutes', $phone, 'The host\'s message is not read - no canary.');

        foreach (['hosts' => $hosts, 'phone' => $phone] as $surface => $content) {
            self::assertStringNotContainsString(self::OWNER_NAME, $content, $surface);
            self::assertStringNotContainsString(self::OWNER, $content, $surface);
            self::assertStringNotContainsStringIgnoringCase('#' . $code, $content, $surface);
        }
    }

    /**
     * The lounge (venue-parts.md §4): its chat lines and the venue answer (voices, hands, cameras) carry participant ids only - no
     * name, player id or code of a private player who wrote or speaks -, and the hosts' moderation page names her by the
     * organiser's name only
     */
    public function testTheLoungeCarriesNothingOfAPrivatePlayer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition_participant SET player_id = :owner WHERE id = :id', ['owner' => self::OWNER, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $database->executeStatement('DELETE FROM user_block WHERE (blocker_id = :owner AND blocked_id = :viewer) OR (blocker_id = :viewer AND blocked_id = :owner)', ['owner' => self::OWNER, 'viewer' => PlayerFixture::PLAYER_REGULAR]);
        // The lounge is open: the round began half an hour ago, its clock not running - nobody is still solving
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $round = self::getContainer()->get(\SpeedPuzzling\Web\Repository\CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $scope = \SpeedPuzzling\Web\Value\LiveVideoScope::hall($round)->value;
        $database->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, author_id, text, received_at, seq, scope, scope_seq)
             VALUES (gen_uuid_v7(), :competition, :round, 'lounge', 'text', :participant, NULL, 'Hello from the lounge', " . TestClock::SQL_NOW . ', NULL, :scope, 1)',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'scope' => $scope],
        );
        $database->executeStatement(
            "INSERT INTO live_video_voice (id, competition_id, scope, custom_participant_id, allowed_by_id, allowed_at, participant_id)
             VALUES (gen_uuid_v7(), :competition, :scope, :identity, NULL, " . TestClock::SQL_NOW . ', :participant)',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'scope' => $scope, 'identity' => 'p:' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS],
        );
        // Her camera in the lounge (F2)
        $database->executeStatement(
            "INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at)
             VALUES (gen_uuid_v7(), :competition, :scope, :participant, :identity, " . TestClock::SQL_NOW . ')',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'scope' => $scope, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'identity' => 'p:' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS],
        );
        // Her table (F3): she opened it and wrote there, the viewer sat down with her (no other round calls the tables back)
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-01 10:00:00' WHERE competition_id = :competition AND id <> :id", ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $tableId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\OpenOnlineTable($tableId, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'Her table', false));
        $bus->dispatch(new \SpeedPuzzling\Web\Message\JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $tableId));
        $bus->dispatch(new \SpeedPuzzling\Web\Message\SendLoungeMessage(\Ramsey\Uuid\Uuid::uuid7()->toString(), OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, null, 'Hello from her table', $tableId));
        self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($scope);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);

        $surfaces = [];

        foreach (['lounge', 'venue', 'lounge?table=' . $tableId] as $endpoint) {
            $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/' . $endpoint);
            self::assertResponseIsSuccessful($endpoint);
            $surfaces[$endpoint] = (string) $browser->getResponse()->getContent();
        }

        self::assertStringContainsString('Hello from the lounge', $surfaces['lounge'], 'Her line is not read - no canary.');
        self::assertStringContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $surfaces['venue'], 'Her microphone is not listed - no canary.');
        self::assertStringContainsString('"cameras":[{"kind":"participant","id":"' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS . '"', $surfaces['venue'], 'Her camera is not listed - no canary.');
        self::assertStringContainsString('Hello from her table', $surfaces['lounge?table=' . $tableId], 'Her line at the table is not read - no canary.');
        self::assertStringContainsString('"seats":["' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $surfaces['venue'], 'Her seat is not listed - no canary.');

        TestingLogin::asPlayer($browser, self::STRANGERS['admin']);
        $browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation');
        self::assertResponseIsSuccessful();
        $surfaces['moderation'] = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Arthur Anonymous', $surfaces['moderation'], 'She is not listed for the hosts - no canary.');
        self::assertStringContainsString('data-moderation-table="' . $tableId . '"', $surfaces['moderation'], 'Her table is not listed for the hosts - no canary.');

        foreach ($surfaces as $surface => $content) {
            self::assertStringNotContainsString(self::OWNER_NAME, $content, $surface);
            self::assertStringNotContainsString(self::OWNER, $content, $surface);
            self::assertStringNotContainsStringIgnoringCase('"' . $code . '"', $content, $surface);
            self::assertStringNotContainsStringIgnoringCase('#' . $code, $content, $surface);
        }
    }

    /**
     * A lounge camera (F2) makes its person known to a viewer (`people`, with the video id a tile needs) only while the
     * viewer may be in the lounge and the camera may show them nothing they still have to solve - and then a private
     * player under the event's name only. Nora (the private player here) is not in the viewer's round, so nothing else
     * makes her known to the viewer.
     */
    public function testALoungeCameraNamesAPrivatePersonOnlyToWhomMayBeInTheLounge(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $nora = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
        $database->executeStatement('UPDATE competition_participant SET player_id = :owner WHERE id = :id', ['owner' => self::OWNER, 'id' => $nora]);
        $database->executeStatement('DELETE FROM user_block WHERE (blocker_id = :owner AND blocked_id = :viewer) OR (blocker_id = :viewer AND blocked_id = :owner)', ['owner' => self::OWNER, 'viewer' => PlayerFixture::PLAYER_REGULAR]);
        $database->executeStatement("UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $round = self::getContainer()->get(\SpeedPuzzling\Web\Repository\CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $scope = \SpeedPuzzling\Web\Value\LiveVideoScope::hall($round)->value;
        $database->executeStatement(
            "INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at)
             VALUES (gen_uuid_v7(), :competition, :scope, :participant, :identity, " . TestClock::SQL_NOW . ')',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'scope' => $scope, 'participant' => $nora, 'identity' => 'p:0a1b2c3d4e5f6a7b'],
        );
        self::giveVideoNumber($database, $round, $nora, 'p:0a1b2c3d4e5f6a7b');
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        $people = static function () use ($browser, $scope): array {
            self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($scope);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
            $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people');
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            $json = json_decode($content, true);
            self::assertIsArray($json);

            return ['content' => $content, 'people' => is_array($json['people'] ?? null) ? $json['people'] : []];
        };
        $noraOf = static function (array $people) use ($nora): null|array {
            foreach ($people as $row) {
                if (is_array($row) && ($row['id'] ?? null) === $nora) {
                    return $row;
                }
            }

            return null;
        };

        // The viewer may be in the lounge: Nora is named - by the event's name - with her camera's id, nothing of her account
        $answer = $people();
        $row = $noraOf($answer['people']);
        self::assertNotNull($row, 'Her lounge camera does not make her known - no canary.');
        self::assertSame('Nora Notoken', $row['name'] ?? null);
        self::assertSame('p:0a1b2c3d4e5f6a7b', $row['video'] ?? null);
        self::assertStringNotContainsString(self::OWNER_NAME, $answer['content']);
        self::assertStringNotContainsString(self::OWNER, $answer['content']);
        self::assertStringNotContainsStringIgnoringCase('"' . $code . '"', $answer['content']);

        // The viewer still solves: nobody new by a lounge camera
        $database->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertNull($noraOf($people()['people']), 'A viewer still solving meets her by the lounge.');

        // Her camera might show the puzzle the viewer still has to solve: Nora solved it in an earlier round of the day
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 13:00:00', stopwatch_status = NULL, stopwatch_started_at = NULL WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $earlier = '018d0050-0000-0000-0000-0000000009c1';
        $database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category, stopwatch_status, stopwatch_started_at, stopwatch_stopped_at)
             SELECT :id, competition_id, 'Prelude', 30, '2026-10-14 11:00:00', 'prelude', category, 'stopped', '2026-10-14 11:00:00', '2026-10-14 11:30:00' FROM competition_round WHERE id = :round",
            ['id' => $earlier, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $database->executeStatement(
            'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts) SELECT gen_uuid_v7(), :earlier, puzzle_id, false FROM competition_round_puzzle WHERE round_id = :round',
            ['earlier' => $earlier, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $database->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             VALUES (gen_uuid_v7(), :round, '2026-10-14 10:00:00', 'off', true, false, false, false, 'left', 'complete_required')",
            ['round' => $earlier],
        );
        $database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => $nora, 'round' => $earlier]);
        // Entered in a round of the day she is named for the lounge's chat (`loungeOnly`, F1) - never with her camera's id
        $row = $noraOf($people()['people']);
        self::assertNull($row['video'] ?? null, 'A camera that might show the viewer\'s puzzle reaches the viewer\'s page.');
        self::assertSame('Nora Notoken', $row['name'] ?? 'Nora Notoken');
    }

    /**
     * The live board of an online round (venue-parts.md §2, `/api/compete/{token}/board`): the shared answer holds
     * participant ids only - no name, player id, code or picture of the private player; the viewer's `people` names
     * them by the organiser's name with no picture, as every online page does
     */
    public function testTheLiveBoardAndItsPeopleCarryNothingOfAPrivatePlayer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition_participant SET player_id = :owner WHERE id = :id', ['owner' => self::OWNER, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $database->executeStatement("UPDATE player SET avatar = 'avatars/private-owner.jpg' WHERE id = :id", ['id' => self::OWNER]);
        // A block between the two would leave her out altogether (BlocklistCanaryTest's case) - here she is only private
        $database->executeStatement('DELETE FROM user_block WHERE (blocker_id = :owner AND blocked_id = :viewer) OR (blocker_id = :viewer AND blocked_id = :owner)', ['owner' => self::OWNER, 'viewer' => PlayerFixture::PLAYER_REGULAR]);
        $database->executeStatement('UPDATE competition_participant_round SET result_seconds = 900 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);

        $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/board');
        self::assertResponseIsSuccessful();
        $board = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $board, 'No row of the private player - no canary.');
        $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people');
        self::assertResponseIsSuccessful();
        $people = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $people, 'Not named for the board - no canary.');

        // Her card (part B, venue-parts.md §1): no card on her row, and asking for it is the 404 of anybody without one
        $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people/' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS . '/card');
        self::assertResponseStatusCodeSame(404);
        $card = (string) $browser->getResponse()->getContent();
        $answer = json_decode($people, true);
        self::assertIsArray($answer);
        self::assertIsArray($answer['people'] ?? null);

        foreach ($answer['people'] as $person) {
            self::assertIsArray($person);

            if ($person['id'] === OnlineRoundsFixture::PARTICIPANT_ANONYMOUS) {
                self::assertFalse($person['card'], 'a masked row opens no card');
                self::assertFalse($person['following'], 'a masked row never says that the viewer follows her');
            }
        }

        foreach (['board' => $board, 'people' => $people, 'card' => $card] as $surface => $content) {
            self::assertStringNotContainsString(self::OWNER_NAME, $content, $surface);
            self::assertStringNotContainsString(self::OWNER, $content, $surface);
            self::assertStringNotContainsStringIgnoringCase('"' . $code . '"', $content, $surface);
            self::assertStringNotContainsString('private-owner.jpg', $content, $surface);
        }
    }

    /**
     * A team request from the join link (docs/features/online-competitions/join-link.md D5): the private player who
     * picked is named - the reader puzzled with them - but neither the bell row nor the answer page carries their
     * picture, profile link, id or code
     */
    public function testATeamRequestOfAPrivatePlayerCarriesNoIdNorPicture(): void
    {
        $browser = self::createClient(server: ['HTTPS' => 'on']);
        $database = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $receiver = PlayerFixture::PLAYER_WITH_STRIPE;
        $competitionId = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
        $pairsRound = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category)
             VALUES (:id, :competition, 'Pairs round', 60, " . TestClock::SQL_NOW . " + INTERVAL '30 days', 'pairs-round', 'duo')",
            ['id' => $pairsRound, 'competition' => $competitionId],
        );
        $bus->dispatch(new EnableOnlineRound($competitionId, $pairsRound, PlayerFixture::PLAYER_ADMIN));
        $teamId = Uuid::uuid7()->toString();
        $database->executeStatement('INSERT INTO puzzling_team (id, composition_key, size, created_at, name) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ", 'Old pair')", ['id' => $teamId, 'key' => sha1($teamId)]);
        foreach ([self::OWNER, $receiver] as $position => $playerId) {
            $database->executeStatement(
                'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, guest_name, position) VALUES (:id, :team, :key, :player, NULL, :position)',
                ['id' => Uuid::uuid7()->toString(), 'team' => $teamId, 'key' => $playerId, 'player' => $playerId, 'position' => $position],
                ['position' => ParameterType::INTEGER],
            );
        }
        $bus->dispatch(new EnableOnlineJoin($competitionId));
        $token = $database->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => $competitionId]);
        self::assertIsString($token);
        $bus->dispatch(new JoinOnlineRound($competitionId, $pairsRound, $token, self::OWNER, null, null, [new OnlineJoinMember('Sarah', $receiver)], null, null, null));
        $memberId = $database->fetchOne(
            'SELECT entry.participant_id FROM competition_join_invite invite INNER JOIN competition_participant_round entry ON entry.id = invite.participant_round_id WHERE invite.invited_player_id = :player',
            ['player' => $receiver],
        );
        self::assertIsString($memberId);
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);

        TestingLogin::asPlayer($browser, $receiver);
        $crawler = $browser->request('GET', '/en/notifications');
        $row = $crawler->filter('[data-testid="join-invite-notification"]');
        self::assertCount(1, $row, 'No request in the bell - no canary.');
        $rowHtml = $row->outerHtml();
        $crawler = $browser->request('GET', '/en/team-invite/' . $memberId);
        self::assertResponseIsSuccessful();
        $pageHtml = $crawler->filter('[data-join-invite]')->outerHtml();

        foreach (['bell row' => $rowHtml, 'answer page' => $pageHtml] as $surface => $html) {
            self::assertStringContainsString(self::OWNER_NAME, $html, "The $surface does not name who picked - no canary.");
            self::assertStringNotContainsString(self::OWNER, $html, "The $surface carries the private player's id.");
            self::assertStringNotContainsStringIgnoringCase($code, $html, "The $surface carries the private player's code.");
            self::assertStringNotContainsString('<img', $html, "The $surface shows a picture of the private player.");
        }
    }

    /**
     * A kept game of puzzle chess: whoever played with her sees "another puzzler", her friend her name
     */
    public function testAKeptGameOfPuzzleChessNamesHerForTheFriendOnly(): void
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', 'everybody');
        $browser = self::createClient();

        PuzzleChessGameSeeding::withoutTheBlockOfThePrivatePlayer(self::getContainer()->get(Connection::class));

        foreach ([[PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_REGULAR_USER_ID, false], [self::FRIEND, PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, true]] as [$reader, $userId, $isNamed]) {
            TestingLogin::asPlayer($browser, $reader);
            $game = PuzzleChessGameSeeding::kept(self::getContainer()->get(MessageBusInterface::class), $userId, [$reader], [self::OWNER]);

            foreach (['', '/' . $game] as $page) {
                $content = $browser->request('GET', '/en/puzzle-chess/games' . $page)->filter('.chess-kept')->html();
                self::assertSame($isNamed, str_contains($content, self::OWNER_NAME), $reader . $page);
                self::assertStringNotContainsString(self::OWNER, $content);
            }
        }
    }

    /**
     * Who is offered under the names of puzzle chess. The stopwatch offers her by the code alone; a game would need her id
     */
    public function testPuzzleChessOffersHerToTheFriendOnly(): void
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', 'everybody');
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        PuzzleChessGameSeeding::withoutTheBlockOfThePrivatePlayer($database);

        foreach ([PlayerFixture::PLAYER_REGULAR => false, self::FRIEND => true] as $reader => $isOffered) {
            $database->executeStatement('UPDATE player SET favorite_players = ? WHERE id = ?', [json_encode([self::OWNER], JSON_THROW_ON_ERROR), $reader]);
            TestingLogin::asPlayer($browser, $reader);
            $browser->request('GET', '/en/puzzle-chess-people');
            self::assertResponseIsSuccessful();
            $list = (string) $browser->getResponse()->getContent();
            self::assertSame([$isOffered, $isOffered], [str_contains($list, self::OWNER_NAME), str_contains($list, self::OWNER)], $reader);
        }
    }

    #[DataProvider('providePagesWhereFriendsSeeThePrivatePlayer')]
    public function testOnlyTheAllowedFriendSeesThePrivatePlayer(string $url, string $needle = self::OWNER_NAME): void
    {
        $this->assertOnlyTheFriendSees(self::createClient(), $url, $needle);
    }

    /**
     * The lists' applause + comments control (phase-3-reactions-share.md "Everywhere", 2026-12-11) - the puzzle page's
     * leaderboard (her solo row and her pair's row), the pairs board, the Recent activity page: a stranger gets controls on
     * the rows but none on her masked row and nothing of her in any of them (the hands' label names the people shown
     * only); her friend's label names her
     */
    /**
     * API v1's list of waiting results (hidden results P2): a co-puzzler the private tracker never allowed gets the row
     * without her name, code or id; the friend on her allow list is told who added it.
     */
    public function testApiV1HiddenResultsUnnameAPrivateTracker(): void
    {
        $browser = self::createClient();
        $code = self::getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        $id = HiddenResultApiCanary::saveWaiting($browser, self::getContainer()->get(Connection::class), self::OWNER, [self::STRANGERS['admin'], self::FRIEND]);

        $content = HiddenResultApiCanary::listOf($browser, self::STRANGERS['admin']);
        self::assertStringContainsString($id, $content, 'No canary: the co-puzzler does not see the row.');
        self::assertStringNotContainsString(self::OWNER_NAME, $content);
        self::assertStringNotContainsString(self::OWNER, $content);
        self::assertStringNotContainsStringIgnoringCase($code, $content);

        self::assertStringContainsString(self::OWNER_NAME, HiddenResultApiCanary::listOf($browser, self::FRIEND));
    }

    /**
     * "My attempts" on the puzzle page (hidden results P4): a co-puzzler the private tracker never allowed sees the
     * waiting row without her name, code or id; the friend on her allow list is told who added it.
     */
    public function testMyAttemptsUnnameAPrivateTracker(): void
    {
        $browser = self::createClient();
        $code = self::getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        $id = HiddenResultApiCanary::saveWaiting($browser, self::getContainer()->get(Connection::class), self::OWNER, [self::STRANGERS['admin'], self::FRIEND]);
        $rowOf = function (string $viewer) use ($browser, $id): string {
            $browser->getCookieJar()->clear();
            $browser->restart();
            TestingLogin::asPlayer($browser, $viewer);
            $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1500_02);
            self::assertResponseIsSuccessful();
            $row = $crawler->filter('[data-testid="my-hidden-attempt"][data-hidden-result-id="' . $id . '"]');
            self::assertCount(1, $row, 'No canary: the co-puzzler does not see the row.');

            return (string) $row->outerHtml();
        };

        $row = $rowOf(self::STRANGERS['admin']);
        self::assertStringNotContainsString(self::OWNER_NAME, $row);
        self::assertStringNotContainsString(self::OWNER, $row);
        self::assertStringNotContainsStringIgnoringCase($code, $row);
        self::assertStringContainsString('a private player', $row);

        self::assertStringContainsString(self::OWNER_NAME, $rowOf(self::FRIEND));
    }

    public function testTheListControlsNameHerForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $pages = [
            '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01 => '.social-compact',
            '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_01 => '.social-compact',
            '/en/ladder/pairs/1000-pieces' => '.social-compact',
            '/en/recent-activity' => '[id^="sc-activity-"]',
        ];
        $friendSees = false;

        foreach ([...array_values(self::STRANGERS), self::FRIEND] as $viewerId) {
            TestingLogin::asPlayer($browser, $viewerId);

            foreach ($pages as $url => $selector) {
                $crawler = new Crawler($this->get($browser, $url));
                $controls = $crawler->filter($selector);
                self::assertGreaterThan(0, $controls->count(), "{$url}: no applause + comments control - it is no canary.");

                // A row whose every person is masked ("Hidden Puzzler") carries no control at all
                $crawler->filter('tr')->each(static function (Crawler $row) use ($url): void {
                    $names = $row->filter('.lb-name');

                    if ($names->count() > 0 && $names->count() === $row->filter('.lb-name.text-muted')->count()) {
                        self::assertCount(0, $row->filter('.social-compact'), "{$url}: a masked row carries the applause + comments control.");
                    }
                });

                $controls->each(function (Crawler $control) use ($viewerId, $url, &$friendSees): void {
                    if ($viewerId === self::FRIEND) {
                        $friendSees = $friendSees || str_contains($control->outerHtml(), self::OWNER_NAME);

                        return;
                    }

                    self::assertStringNotContainsString(self::OWNER_NAME, $control->outerHtml(), "{$url}: a control names her.");
                    self::assertStringNotContainsString(self::OWNER, $control->outerHtml(), "{$url}: a control carries her id.");
                    self::assertStringNotContainsStringIgnoringCase('player2', $control->outerHtml(), "{$url}: a control carries her code.");
                });
            }
        }

        self::assertTrue($friendSees, 'No control names her to her friend - the label is no canary.');
    }

    /**
     * An unfinished result (docs/features/competitions-management/unfinished-results-plan.md) is a bottom row of the
     * puzzle page - on a puzzle she has no time of, so the bottom row is the only place that could name her
     */
    /**
     * A relay team she claimed (docs/features/event-results-import/solo-and-relays.md §2) - its row on the round page is
     * read by the round's own statement: her name for the friend only
     */
    public function testHerRelayTeamOnTheRoundPageNamesHerForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $round = $this->seedTrackerlessEvent(PuzzleFixture::PUZZLE_1500_01, secondPuzzleId: PuzzleFixture::PUZZLE_1500_02);
        [$first] = $this->seedTrackerlessRelay($round, [PuzzleFixture::PUZZLE_1500_01, PuzzleFixture::PUZZLE_1500_02], 'Relay Rockets', 5025, size: 3);
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\ClaimEventResultSlot($first->id->toString(), self::OWNER));

        $url = '/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG;
        $this->assertOnlyTheFriendSees($browser, $url, self::OWNER_NAME);

        // A tap on a name opens the card, one for each linked player of the team: hers for the friend only
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\ClaimEventResultSlot($first->id->toString(), PlayerFixture::PLAYER_WITH_STRIPE));
        $cards = static fn (): array => $browser->getCrawler()->filter('[data-round-result-status] a[data-player-card]')->each(static fn (Crawler $link): string => (string) $link->attr('data-player-card'));
        $partnersCard = '/en/puzzler-card/' . PlayerFixture::PLAYER_WITH_STRIPE;
        $browser->request('GET', $url);
        self::assertEqualsCanonicalizing([self::HER_CARD, $partnersCard], $cards());

        foreach ([null, self::STRANGERS['member']] as $viewer) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            self::assertStringNotContainsString(self::OWNER, $this->get($browser, $url), 'Her masked place on the team carries her id.');
            self::assertSame([$partnersCard], $cards());
        }
    }

    /**
     * "Not on our team" on an imported result she claimed (docs/features/event-results-import/README.md "Gates"): on the
     * result's page, in the round page's menu and in the question itself - her name for the friend only, for anybody else
     * nothing of her
     */
    public function testRemovingHerClaimOfAnImportedResultNamesHerForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $round = $this->seedTrackerlessEvent(PuzzleFixture::PUZZLE_1500_01);
        $timeId = $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_1500_01, 'Puzzle Pals', 3600)->id->toString();
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);

        foreach ([self::OWNER, self::STRANGERS['member'], self::FRIEND] as $claimer) {
            $bus->dispatch(new \SpeedPuzzling\Web\Message\ClaimEventResultSlot($timeId, $claimer));
        }

        // The stranger is the event's team too, so the round page has the menu for them
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET added_by_player_id = :player WHERE id = :id',
            ['player' => self::STRANGERS['member'], 'id' => $round->competition->id->toString()],
        );
        $code = self::getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);

        $links = [
            'the result page' => ['/en/result/' . $timeId, '[data-testid="event-result-remove-link"]'],
            'the round page' => ['/en/events/' . self::TRACKERLESS_EVENT_SLUG . '/results/' . self::TRACKERLESS_ROUND_SLUG, '[data-testid="round-result-organizer-menu"] [data-testid="event-result-remove-link"]'],
        ];

        foreach (self::STRANGERS as $who => $stranger) {
            TestingLogin::asPlayer($browser, $stranger);

            foreach ($links as $place => [$url, $selector]) {
                $html = $this->get($browser, $url);
                $hers = $browser->getCrawler()->filter($selector)->reduce(static fn (Crawler $link): bool => str_contains($link->text(), 'Hidden Puzzler'));
                self::assertCount(1, $hers, "{$who}, {$place}: her claim is not offered - no canary.");
                self::assertStringNotContainsString(self::OWNER, $html, "{$who}, {$place}");
                self::assertStringNotContainsString(self::OWNER_NAME, $html, "{$who}, {$place}");

                foreach ([[], ['HTTP_TURBO_FRAME' => 'modal-frame']] as $server) {
                    $question = $this->get($browser, (string) $hers->attr('href'), $server);
                    self::assertSelectorTextContains('[data-testid="event-result-claimers"]', 'Hidden Puzzler');
                    self::assertSelectorExists('[data-testid="event-result-remove-form"]');

                    foreach ([self::OWNER, self::OWNER_NAME, '#' . strtoupper($code)] as $needle) {
                        self::assertStringNotContainsString($needle, $question, "{$who}, the question from {$place}");
                    }
                }
            }
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, $links['the result page'][0]));
        $hers = $browser->getCrawler()->filter($links['the result page'][1])->reduce(static fn (Crawler $link): bool => str_contains($link->text(), self::OWNER_NAME));
        self::assertCount(1, $hers);
        self::assertStringNotContainsString(self::OWNER, (string) $hers->attr('href'), 'The address names the claim, for everybody');
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, (string) $hers->attr('href')));
    }

    /**
     * The event page shows a single round's results inline, and an event of several rounds the latest one's top 3
     * (docs/features/events-page/detail-pages.md "Results on the event page") - from the round page's own statement and
     * partials: her name for the friend only, on both
     */
    public function testTheEventPagesResultsNameHerForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $round = $this->seedTrackerlessEvent(PuzzleFixture::PUZZLE_1500_01);
        $time = $this->seedTrackerlessTime($round, PuzzleFixture::PUZZLE_1500_01, 'Quiet Corners', 3000, size: 2);
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\ClaimEventResultSlot($time->id->toString(), self::OWNER));
        $eventUrl = '/en/events/' . self::TRACKERLESS_EVENT_SLUG;

        $this->assertOnlyTheFriendSees($browser, $eventUrl, self::OWNER_NAME);
        self::assertSelectorExists('[data-event-results-inline]');

        // A second round, without results: the page shows the top 3 of the first one instead
        $browser->getCookieJar()->clear();
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug) SELECT :id, competition_id, 'Encore', 30, starts_at + INTERVAL '2 hours', 'encore' FROM competition_round WHERE id = :round",
            ['id' => Uuid::uuid7()->toString(), 'round' => $round->id->toString()],
        );

        $this->assertOnlyTheFriendSees($browser, $eventUrl, self::OWNER_NAME);
        self::assertSelectorExists('[data-results-preview]');
    }

    /**
     * Who's going on the event page (and the edition page - the same CompetitionParticipants component;
     * docs/features/competitions-management/participant-names-privacy.md): she is "Secret Player" on the WJPC 2024 list.
     * A guest and strangers see that name from the event's list only - no profile name, code, id or profile link, on the
     * page and in the component's re-render (the round chips and filters). She herself and the friend she allowed see
     * her profile as before.
     */
    public function testWhosGoingOnTheEventPageNamesHerForTheFriendAndHerselfOnly(): void
    {
        $browser = self::createClient();
        $url = '/en/events/wjpc-2024';
        $profileUrl = '/en/player-profile/' . self::OWNER;
        $render = fn (): string => $this->createLiveComponent('CompetitionParticipants', ['competitionId' => CompetitionFixture::COMPETITION_WJPC_2024], $browser)->render()->toString();

        foreach ([null, ...array_values(self::STRANGERS)] as $viewerId) {
            $browser->getCookieJar()->clear();
            if ($viewerId !== null) {
                TestingLogin::asPlayer($browser, $viewerId);
            }
            $label = $viewerId ?? 'guest';

            foreach (['page' => $this->get($browser, $url), 'component' => $render()] as $surface => $html) {
                self::assertStringContainsString('Secret Player', $html, "No canary: the {$surface} for {$label} does not list her.");
                self::assertStringNotContainsString(self::OWNER_NAME, $html, "The who's-going {$surface} names her for {$label}.");
                self::assertStringNotContainsString(self::OWNER, $html, "The who's-going {$surface} carries her id for {$label}.");
                self::assertStringNotContainsString($profileUrl, $html, "The who's-going {$surface} links her profile for {$label}.");
                self::assertStringNotContainsStringIgnoringCase('#PLAYER2', $html, "The who's-going {$surface} shows her code for {$label}.");
                self::assertStringNotContainsStringIgnoringCase('/@player2', $html, "The who's-going {$surface} links her short profile address for {$label}.");
            }
        }

        foreach (['friend' => self::FRIEND, 'herself' => self::OWNER] as $who => $viewerId) {
            $browser->getCookieJar()->clear();
            TestingLogin::asPlayer($browser, $viewerId);

            foreach (['page' => $this->get($browser, $url), 'component' => $render()] as $surface => $html) {
                self::assertStringContainsString(self::OWNER_NAME, $html, "The {$surface} does not name her for {$who}.");
                self::assertStringContainsString($profileUrl, $html, "The {$surface} does not link her profile for {$who}.");
                self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $html, "Her name on the {$surface} opens no card for {$who}.");
            }
        }
    }

    /**
     * "Your registration" names a partner as the event's list does, for the friend too - nothing of her profile
     */
    public function testYourRegistrationCarriesNothingOfAPrivatePartner(): void
    {
        $browser = self::createClient();
        $stranger = array_values(self::STRANGERS)[0];
        $event = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
        $round = CompetitionRoundFixture::ROUND_CZECH_FINAL;
        $team = '018d0005-0000-0000-0000-0000000000d3';
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE competition SET registration_managed = true, date_from = '2026-12-13', date_to = NULL WHERE id = ?", [$event]);
        $database->executeStatement('INSERT INTO competition_team (id, round_id, name) VALUES (?, ?, ?)', [$team, $round, null]);

        foreach ([$stranger => 'Stranger', self::FRIEND => 'Friend', self::OWNER => 'Name on the list'] as $playerId => $name) {
            $participant = Uuid::uuid7()->toString();
            $database->executeStatement(
                "INSERT INTO competition_participant (id, competition_id, player_id, name, source, registration_status, connected_at) VALUES (?, ?, ?, ?, 'self_joined', 'reserved', " . TestClock::SQL_NOW . ')',
                [$participant, $event, $playerId, $name],
            );
            $database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id, team_id) VALUES (?, ?, ?, ?)', [Uuid::uuid7()->toString(), $participant, $round, $team]);
        }

        foreach ([$stranger, self::FRIEND] as $viewer) {
            $browser->getCookieJar()->clear();
            TestingLogin::asPlayer($browser, $viewer);
            $html = $this->get($browser, '/en/my-registration/' . $event);
            self::assertStringContainsString('Name on the list', $html, 'No canary: the page does not name her.');
            self::assertStringNotContainsString(self::OWNER_NAME, $html);
            self::assertStringNotContainsString(self::OWNER, $html);
            self::assertStringNotContainsStringIgnoringCase('player2', $html);
        }

        // She named the stranger as a teammate: the line in the bell and the page say the same name, whoever reads it
        $participantOf = static fn (string $playerId): mixed => $database->fetchOne('SELECT id FROM competition_participant WHERE competition_id = ? AND player_id = ?', [$event, $playerId]);
        $question = Uuid::uuid7()->toString();
        $answer = Uuid::uuid7()->toString();
        $database->executeStatement('UPDATE competition SET registration_has_own_questions = true WHERE id = ?', [$event]);
        $database->executeStatement('UPDATE competition_participant_round SET team_id = NULL WHERE participant_id = ?', [$participantOf($stranger)]);
        $database->executeStatement("INSERT INTO competition_registration_question (id, competition_id, kind, position, created_at, asks_people) VALUES (?, ?, 'pair_or_team', 1, " . TestClock::SQL_NOW . ', true)', [$question, $event]);
        $database->insert('competition_registration_question_round', ['id' => Uuid::uuid7()->toString(), 'question_id' => $question, 'round_id' => $round]);
        $database->executeStatement('INSERT INTO competition_registration_answer (id, question_id, participant_id, answered_at) VALUES (?, ?, ?, ' . TestClock::SQL_NOW . ')', [$answer, $question, $participantOf(self::OWNER)]);
        $database->insert('competition_registration_named_puzzler', ['id' => Uuid::uuid7()->toString(), 'answer_id' => $answer, 'position' => 0, 'name' => 'Stranger', 'player_id' => $stranger]);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope(new RegistrationPlacesChanged($event), [new ReceivedStamp('async')]));
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, $stranger);
        $this->get($browser, '/en/notifications');
        $line = $browser->getCrawler()->filter('[data-type="NamedAsTeammate"]')->outerHtml();
        $this->get($browser, '/en/my-registration/' . $event);

        foreach ([$line, $browser->getCrawler()->filter('[data-named-as-teammate]')->outerHtml()] as $html) {
            self::assertStringContainsString('Name on the list', $html);
            self::assertStringNotContainsString(self::OWNER_NAME, $html);
            self::assertStringNotContainsString(self::OWNER, $html);
            self::assertStringNotContainsStringIgnoringCase('player2', $html);
        }

        // The page of a personal link, for somebody without an account in the same team
        $guest = Uuid::uuid7()->toString();
        $token = 'WaterCakeToken23456789';
        $database->executeStatement("INSERT INTO competition_participant (id, competition_id, name, source, registration_status, registered_at) VALUES (?, ?, 'Gia Green', 'self_joined', 'reserved', " . TestClock::SQL_NOW . ')', [$guest, $event]);
        $database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id, team_id) VALUES (?, ?, ?, ?)', [Uuid::uuid7()->toString(), $guest, $round, $team]);
        $database->insert('guest_registration', ['id' => Uuid::uuid7()->toString(), 'competition_id' => $event, 'participant_id' => $guest, 'name' => 'Gia Green', 'email' => 'gia@example.com', 'locale' => 'en', 'round_ids' => '[]', 'requested_at' => '2026-10-14 12:00:00', 'confirmed_at' => '2026-10-14 12:00:00', 'token_hash' => \SpeedPuzzling\Web\Services\GuestRegistrationLinks::hash($token)]);
        $browser->getCookieJar()->clear();
        $html = $this->get($browser, '/en/registration/' . $token);
        self::assertSelectorTextContains('[data-my-team]', 'Name on the list');
        self::assertStringNotContainsString(self::OWNER_NAME, $html);
        self::assertStringNotContainsString(self::OWNER, $html);
        self::assertStringNotContainsStringIgnoringCase('player2', $html);
        self::assertCount(0, $browser->getCrawler()->filter('[data-my-team] a'));

        // An online event without questions of its own stays as it is until March 2027
        $database->executeStatement('UPDATE competition SET is_online = true, registration_has_own_questions = false WHERE id = ?', [$event]);
        $this->get($browser, '/en/registration/' . $token);
        self::assertSelectorNotExists('[data-my-team]');
    }

    /**
     * Artist pages (docs/features/artists/README.md "P6"): she looks after Clara Brushwood's page - "On MySpeedPuzzling:"
     * names her for the friend only, and her profile's "Artist" link is there for the friend only
     */
    public function testHerArtistPageNamesHerForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $this->makeHerAnArtist();

        $this->assertOnlyTheFriendSees($browser, '/en/puzzle/artist/' . ArtistFixture::ARTIST_CLARA_SLUG, self::OWNER_NAME);
        $browser->getCookieJar()->clear();
        $this->assertOnlyTheFriendSees($browser, '/en/puzzle/artist/' . ArtistFixture::ARTIST_CLARA_SLUG, 'data-player-card="' . self::HER_CARD . '"');
    }

    public function testHerProfileLinksHerArtistPageForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $this->makeHerAnArtist();

        $this->assertOnlyTheFriendSees($browser, '/en/player-profile/' . self::OWNER, 'data-player-artist-pages');
    }

    public function testHerUnfinishedResultOnThePuzzlePageNamesHerForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $this->seedUnfinishedResult(self::OWNER, PuzzleFixture::PUZZLE_1500_01, 1234);

        $this->assertOnlyTheFriendSees($browser, '/en/puzzle/' . PuzzleFixture::PUZZLE_1500_01, self::OWNER_NAME);
        self::assertStringContainsString('data-testid="unfinished-row"', (string) $browser->getResponse()->getContent());
    }

    /**
     * "Solved in relax mode" (docs/features/relax-solves.md) - on a puzzle she has no time of, so the relax list is the
     * only place that could name her
     */
    public function testHerRelaxSolveOnThePuzzlePageNamesHerForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $this->seedRelaxSolve(self::OWNER, PuzzleFixture::PUZZLE_1500_01);

        $this->assertOnlyTheFriendSees($browser, '/en/puzzle/' . PuzzleFixture::PUZZLE_1500_01, self::OWNER_NAME);
        self::assertStringContainsString('data-testid="relax-row"', (string) $browser->getResponse()->getContent());
    }

    /**
     * Insights' pairs & teams frame (InsightsPairsFrameController, the player's own page): a private partner who has not
     * let the viewer see them is "Hidden Puzzler" - no name, no player id, in the lists, "How you do together" (the pair/team
     * model's synergy, LineUpSynergies) and the takeaway (printed with
     * |raw); once the partner puts the viewer on their allow list, the viewer is a friend and sees the name. Self-only:
     * the stranger and the friend are the same viewer before and after the allow list.
     */
    public function testInsightsPairsFrameMasksAPrivatePartnerForAllButFriends(): void
    {
        try {
            $viewer = PlayerFixture::PLAYER_WITH_STRIPE; // a member: the frame names pairs only for members
            $browser = self::createClient();
            TestingLogin::asPlayer($browser, $viewer);
            $partner = self::ladderPlayer(2);
            $this->joinInsightsLadder($browser, $viewer, 'Canary private pair', function (Connection $connection) use ($partner): void {
                $connection->executeStatement('UPDATE puzzling_team SET name = NULL');
                $connection->executeStatement("UPDATE player SET name = 'Canary Private Partner', is_private = true WHERE id = :id", ['id' => $partner]);
            }, fitGroupModel: true);
            $url = '/en/insights/pairs-and-teams?period=all';

            // A stranger to the partner
            $crawler = $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'insights-frame']);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString('Canary Private Partner', $content, 'The pairs frame names a private partner to a stranger.');
            self::assertStringNotContainsString($partner, $content, 'The pairs frame carries a private partner\'s id.');
            self::assertStringContainsString('Hidden Puzzler', $crawler->filter('[data-testid="insights-pairs-takeaway"]')->text(), 'No canary: the takeaway does not name the pair.');
            self::assertStringContainsString('Hidden Puzzler', $crawler->filter('[data-testid="insights-together-pairs"]')->text(), 'No canary: "How you do together" does not list the pair.');

            // A friend: on the partner's allow list
            self::getContainer()->get(Connection::class)->executeStatement(
                'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'owner' => $partner, 'viewer' => $viewer],
            );

            $crawler = $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'insights-frame']);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Canary Private Partner', $crawler->filter('[data-testid="insights-pairs-takeaway"]')->text(), 'The friend sees the name.');
            self::assertStringContainsString('Canary Private Partner', $crawler->filter('[data-testid="insights-together-pairs"]')->text(), 'The friend sees the name in "How you do together".');
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * Pair/team estimates (docs/features/pair-team-predictions/README.md D7): a member's pair with the private player is
     * listed (they puzzled together) but masked - code only, no name, picture or id - on the card, the chooser (web and
     * the apps' sheet), "Estimates for" and a list with the pair stored; the member on her allow list sees her name.
     */
    public function testTheLineUpsMaskAPrivatePartnerForAllButFriends(): void
    {
        $viewer = PlayerFixture::PLAYER_WITH_STRIPE; // a member: line-ups are members-only
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $teamId = Uuid::uuid7()->toString();
        $database->executeStatement('INSERT INTO puzzling_team (id, composition_key, size, created_at) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ')', ['id' => $teamId, 'key' => sha1($teamId)]);

        foreach ([$viewer, self::OWNER] as $position => $playerId) {
            $database->executeStatement(
                'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, guest_name, position) VALUES (:id, :team, :key, :player, NULL, :position)',
                ['id' => Uuid::uuid7()->toString(), 'team' => $teamId, 'key' => $playerId, 'player' => $playerId, 'position' => $position],
                ['position' => ParameterType::INTEGER],
            );
        }

        $database->executeStatement(
            "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, team, puzzling_team_id, puzzling_type, puzzlers_count) VALUES (:id, :player, :puzzle, 2400, " . TestClock::SQL_NOW . " - INTERVAL '1 day', " . TestClock::SQL_NOW . " - INTERVAL '1 day', true, false, NULL, :team, 'duo', 2)",
            ['id' => Uuid::uuid7()->toString(), 'player' => $viewer, 'puzzle' => PuzzleFixture::PUZZLE_500_03, 'team' => $teamId],
        );
        $database->executeStatement('UPDATE player SET estimates_line_up_team_id = :team WHERE id = :id', ['team' => $teamId, 'id' => $viewer]);
        TestingLogin::asPlayer($browser, $viewer);

        $pages = [
            'card' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '?estimates=pair', []],
            'chooser' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/line-ups?kind=pair', ['HTTP_TURBO_FRAME' => 'line-up-chooser']],
            'chooser in the apps' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/line-ups?kind=pair', ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: []']],
            'choose people, pairs' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/line-ups?kind=pair&people=1', ['HTTP_TURBO_FRAME' => 'line-up-chooser']],
            'choose people, team' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/line-ups?kind=team&people=1', ['HTTP_TURBO_FRAME' => 'line-up-chooser']],
            'choose people in the apps' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/line-ups?kind=pair&people=1', ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: []', 'HTTP_TURBO_FRAME' => 'line-up-chooser']],
            'insights, set up a team' => ['/en/insights/pairs-and-teams/people', ['HTTP_TURBO_FRAME' => 'insights-line-up-people']],
            'insights, a team with her code' => ['/en/insights/pairs-and-teams/people?with[]=PLAYER2', ['HTTP_TURBO_FRAME' => 'insights-line-up-result']],
            'estimates for' => ['/en/estimates-for?puzzle=' . PuzzleFixture::PUZZLE_500_02, ['HTTP_TURBO_FRAME' => 'estimates-for']],
            'estimates for, all of them' => ['/en/estimates-for?all=1&puzzle=' . PuzzleFixture::PUZZLE_500_02, ['HTTP_TURBO_FRAME' => 'estimates-for']],
            'list with the pair stored' => ['/en/wish-list/' . $viewer, []],
        ];

        foreach ($pages as $name => [$url, $server]) {
            $browser->request('GET', $url, server: $server);
            self::assertResponseIsSuccessful($name);
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "{$name}: her name for a stranger");
            self::assertStringNotContainsString(self::OWNER, $content, "{$name}: her id");
        }

        $browser->request('GET', $pages['chooser'][0], server: $pages['chooser'][1]);
        self::assertStringContainsString('#PLAYER2', (string) $browser->getResponse()->getContent(), 'No canary: the chooser does not list the pair.');

        $database->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'viewer' => $viewer],
        );

        foreach (['card', 'chooser', 'estimates for', 'estimates for, all of them', 'list with the pair stored'] as $name) {
            [$url, $server] = $pages[$name];
            $browser->request('GET', $url, server: $server);
            self::assertStringContainsString(self::OWNER_NAME, (string) $browser->getResponse()->getContent(), "{$name}: the friend sees her name");
        }
    }

    /**
     * A pair put together ahead ("Pairs & teams → New"), nothing solved yet: a time for it would tell a stranger roughly how
     * fast she is, without her ever having puzzled with them (docs/features/pair-team-predictions/README.md D7). No surface
     * gives one, also with the pair stored as "Estimates for". A friend on her allow list gets it, and so does anybody
     * with a result together - that one she shares already.
     */
    public function testAPairWithHerWithoutAResultGetsNoTimeForAllButFriends(): void
    {
        $viewer = PlayerFixture::PLAYER_WITH_STRIPE;
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $teamId = Uuid::uuid7()->toString();
        $database->executeStatement('INSERT INTO puzzling_team (id, composition_key, size, created_at, prepared_by_id) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ', :viewer)', ['id' => $teamId, 'key' => sha1($teamId), 'viewer' => $viewer]);

        foreach ([$viewer, self::OWNER] as $position => $playerId) {
            $database->executeStatement(
                'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, guest_name, position) VALUES (:id, :team, :key, :player, NULL, :position)',
                ['id' => Uuid::uuid7()->toString(), 'team' => $teamId, 'key' => $playerId, 'player' => $playerId, 'position' => $position],
                ['position' => ParameterType::INTEGER],
            );
        }

        $database->executeStatement('UPDATE player SET estimates_line_up_team_id = :team WHERE id = :id', ['team' => $teamId, 'id' => $viewer]);
        TestingLogin::asPlayer($browser, $viewer);

        // [url, server, what carries the pair or its time there]
        $puzzle = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02;
        $pages = [
            'card' => [$puzzle . '?estimates=pair', [], '[data-testid="estimate-card-line-up"]'],
            'card, asked for by its id' => [$puzzle . '?estimates=pair&estimates_team=' . $teamId, [], '[data-testid="estimate-card-line-up"]'],
            'chooser' => [$puzzle . '/line-ups?kind=pair', ['HTTP_TURBO_FRAME' => 'line-up-chooser'], '[data-testid="line-up-row"]'],
            'chooser in the apps' => [$puzzle . '/line-ups?kind=pair', ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: []'], '[data-testid="line-up-row"]'],
            'estimates for' => ['/en/estimates-for?puzzle=' . PuzzleFixture::PUZZLE_500_02, ['HTTP_TURBO_FRAME' => 'estimates-for'], 'input[name="team"][value="' . $teamId . '"]'],
            'list with the pair stored' => ['/en/wish-list/' . $viewer, [], '[data-testid="estimate-line"][data-basis="line-up"]'],
            'picker' => ['/en/what-to-solve-next?seed=6c6c6c6c&pieces=500', [], '[data-testid="estimate-line"][data-basis="line-up"], [data-testid="picker-solving"] a[href*="' . $teamId . '"]'],
        ];
        $shown = static function () use ($browser, $pages): array {
            $found = [];

            foreach ($pages as $name => [$url, $server, $selector]) {
                $page = $browser->request('GET', $url, server: $server);
                self::assertResponseIsSuccessful($name);

                if ($page->filter($selector)->count() > 0) {
                    $found[] = $name;
                }
            }

            return $found;
        };

        self::assertSame([], $shown(), 'a stranger gets no time for a pair with her');

        // The friend on her allow list
        $database->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'viewer' => $viewer],
        );
        self::assertSame(array_keys($pages), $shown(), 'the friend does');
        $database->executeStatement('DELETE FROM private_profile_viewer WHERE owner_id = :owner AND viewer_id = :viewer', ['owner' => self::OWNER, 'viewer' => $viewer]);

        // A stranger to her profile, with a result together
        $database->executeStatement(
            "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, team, puzzling_team_id, puzzling_type, puzzlers_count) VALUES (:id, :player, :puzzle, 2400, " . TestClock::SQL_NOW . " - INTERVAL '1 day', " . TestClock::SQL_NOW . " - INTERVAL '1 day', true, false, NULL, :team, 'duo', 2)",
            ['id' => Uuid::uuid7()->toString(), 'player' => $viewer, 'puzzle' => PuzzleFixture::PUZZLE_500_03, 'team' => $teamId],
        );
        self::assertSame(array_keys($pages), $shown(), 'a result together: the pair keeps its time');
    }

    /**
     * "Estimates for" people who have never solved together (Value\EstimatesLineUpPeople), chosen before she turned private:
     * a time for them would tell roughly how fast she is - so no surface has her name, her id or a time, without a reason
     * given. The friend on her allow list keeps the choice.
     */
    public function testPeopleChosenWithHerGiveNothingForAllButFriends(): void
    {
        $viewer = PlayerFixture::PLAYER_WITH_STRIPE;
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $people = EstimatesLineUpPeople::of($viewer, [self::OWNER]);
        self::assertNotNull($people);
        $database->executeStatement('UPDATE player SET estimates_line_up_people = :people, favorite_players = :favorites WHERE id = :id', ['people' => json_encode($people->toStored()), 'favorites' => json_encode([self::OWNER]), 'id' => $viewer]);
        $database->executeStatement(
            'INSERT INTO player_baseline (id, player_id, pieces_count, baseline_seconds, qualifying_solves_count, computed_at) VALUES (:id, :owner, 500, 3000, 10, ' . TestClock::SQL_NOW . ') ON CONFLICT DO NOTHING',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER],
        );
        TestingLogin::asPlayer($browser, $viewer);

        $puzzle = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02;
        $frame = ['HTTP_TURBO_FRAME' => 'estimates-for'];
        $ios = ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: []'];
        // [url, server, the part that carries the choice]
        $pages = [
            'card' => [$puzzle, [], '[data-testid="estimate-card-line-up"]'],
            'estimates for' => ['/en/estimates-for?puzzle=' . PuzzleFixture::PUZZLE_500_02, $frame, '[data-testid="estimates-for-row"][aria-current]'],
            'estimates for in the apps' => ['/en/estimates-for', $ios, '[data-testid="estimates-for-row"][aria-current]'],
            'estimates for, all of them' => ['/en/estimates-for?all=1', $frame, '[data-testid="estimates-for-row"][aria-current]'],
            'estimates for, choose people' => ['/en/estimates-for?people=1', $frame, 'input[type="checkbox"][value="PLAYER2"]'],
            'wishlist' => ['/en/wish-list/' . $viewer, [], '[data-testid="estimate-line"][data-basis="line-up"]'],
            'collection' => ['/en/puzzle-collection/' . $viewer, [], '.filter-pill[data-testid="estimates-for-control"]'],
            'picker' => ['/en/what-to-solve-next?seed=6c6c6c6c&pieces=500', [], '[data-testid="estimate-line"][data-basis="line-up"]'],
        ];
        $shown = static function () use ($browser, $pages): array {
            $found = [];

            foreach ($pages as $name => [$url, $server, $selector]) {
                $page = $browser->request('GET', $url, server: $server);
                self::assertResponseIsSuccessful($name);
                $found[$name] = $page->filter($selector)->count() > 0;

                if (str_starts_with($name, 'estimates for') && $found[$name] === false) {
                    self::assertStringNotContainsString(self::OWNER_NAME, $page->html(), $name);
                    self::assertStringNotContainsString(self::OWNER, $page->html(), $name);
                }
            }

            return array_keys(array_filter($found));
        };

        self::assertSame([], $shown(), 'a stranger: as if nothing had been chosen');

        $database->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'viewer' => $viewer],
        );
        self::assertSame(array_keys($pages), $shown(), 'the friend keeps it');
    }

    /**
     * The Level board's "This month" list (XpBoardPeriod) reads the XP ledger in a branch of its own: a global ranking,
     * so a private player is on it for nobody - not a guest, not a stranger, not a friend on her allow list
     */
    public function testTheLevelBoardThisMonthIsClosedToAPrivatePlayer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $playerIds = [self::OWNER, PlayerFixture::PLAYER_REGULAR];
        foreach ($playerIds as $playerId) {
            $database->executeStatement('UPDATE player SET xp_total = 500, experience_system_opted_out = false WHERE id = :id', ['id' => $playerId]);
            $database->executeStatement(
                "INSERT INTO xp_entry (id, player_id, amount, reason, in_weekly_delta, earned_at, created_at) VALUES (:id, :player, 120, 'solve_base', true, '2026-10-05 18:00', " . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'player' => $playerId],
            );
        }
        $url = '/en/ladder/level?period=month';

        // Public for a moment: then she is on the list - else this is no canary
        $database->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::OWNER]);
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, $url), 'Public, she must be on this month\'s list.');
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);

        foreach ([null, ...array_values(self::STRANGERS), self::FRIEND] as $viewerId) {
            if ($viewerId === null) {
                $browser->getCookieJar()->clear();
            } else {
                TestingLogin::asPlayer($browser, $viewerId);
            }

            $page = $this->get($browser, $url);
            $who = $viewerId ?? 'guest';
            self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $page, "This month's list must list the others for {$who}.");
            self::assertStringNotContainsString(self::OWNER_NAME, $page, "A private player is on this month's Level list for {$who}.");
            self::assertStringNotContainsString(self::OWNER, $page, "A private player's id is on this month's Level list for {$who}.");
        }
    }

    private function makeHerAnArtist(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO artist_maintainer (id, artist_id, player_id, since) VALUES (:id, :artist, :player, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'artist' => ArtistFixture::ARTIST_CLARA, 'player' => self::OWNER],
        );
    }

    /**
     * "Lend to" in the scanner's tray: somebody the player lent to before is named there, as in the history of lending; a
     * favourite by the code. Her photo and her flag are the friend's alone, the others get the hat and glasses.
     */
    public function testLendToShowsHerFaceToTheFriendOnly(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET avatar = 'players/portrait-of-jane-canary.jpg', country = 'is' WHERE id = :owner", ['owner' => self::OWNER]);

        // The scanner is for members
        $database->executeStatement(
            "INSERT INTO membership (id, player_id, created_at, granted_until) VALUES (:id, :player, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . " + INTERVAL '1 year')",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::FRIEND],
        );

        foreach (['lent to before' => true, 'favourite' => false] as $where => $isLent) {
            foreach ([PlayerFixture::PLAYER_WITH_STRIPE => false, self::FRIEND => true] as $viewerId => $isFriend) {
                $database->executeStatement('DELETE FROM lent_puzzle_transfer WHERE from_player_id = :viewer OR to_player_id = :viewer', ['viewer' => $viewerId]);
                $database->executeStatement('UPDATE player SET favorite_players = :favorites WHERE id = :viewer', ['favorites' => json_encode($isLent ? [] : [self::OWNER], JSON_THROW_ON_ERROR), 'viewer' => $viewerId]);

                if ($isLent) {
                    $database->insert('lent_puzzle_transfer', ['id' => Uuid::uuid7()->toString(), 'transferred_at' => TestClock::sqlParameter(), 'transfer_type' => 'initial_lend', 'from_player_id' => $viewerId, 'to_player_id' => self::OWNER, 'owner_player_id' => $viewerId, 'puzzle_id' => PuzzleFixture::PUZZLE_9000]);
                }

                TestingLogin::asPlayer($browser, $viewerId);
                $tray = $this->createLiveComponent('MultiscanTray', [], $browser);
                $tray->setRouteLocale('en');
                $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
                $tray->set('action', 'lend');
                $her = $tray->render()->crawler()->filter('#multiscan-person option[value="#PLAYER2"]');
                self::assertCount(1, $her, "No canary: {$where}");
                /** @var array{avatar: null|string, country: null|string, hidden: bool} $face */
                $face = json_decode((string) $her->attr('data-data'), true, flags: JSON_THROW_ON_ERROR);

                self::assertSame($isLent || $isFriend ? self::OWNER_NAME : '#PLAYER2', $her->text(), $where);
                self::assertSame([!$isFriend, $isFriend ? 'is' : null], [$face['hidden'], $face['country']], $where);
                self::assertSame($isFriend, str_contains((string) $face['avatar'], 'portrait-of-jane-canary'), $where);
            }
        }
    }

    /**
     * Lists between two people - who borrowed, who bought, whose offer it is, who judges - name her to the other side all
     * the same. Her card opens for her friend only; for anybody else the name stays the link it was.
     */
    public function testAListThatNamesHerAnywayOpensHerCardForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $event = CompetitionFixture::COMPETITION_WJPC_2024;
        $database->executeStatement("UPDATE player SET avatar = 'players/portrait-of-jane-canary.jpg' WHERE id = :owner", ['owner' => self::OWNER]);
        $database->executeStatement("INSERT INTO sell_swap_list_item (id, listing_type, condition, added_at, player_id, puzzle_id) VALUES (:id, 'swap', 'like_new', " . TestClock::SQL_NOW . ', :owner, :puzzle) ON CONFLICT DO NOTHING', ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'puzzle' => PuzzleFixture::PUZZLE_9000]);
        $database->insert('competition_referee', ['id' => Uuid::uuid7()->toString(), 'added_at' => TestClock::sqlParameter(), 'competition_id' => $event, 'player_id' => self::OWNER]);

        foreach ([...self::STRANGERS, 'friend' => self::FRIEND] as $who => $viewerId) {
            $database->insert('lent_puzzle_transfer', ['id' => Uuid::uuid7()->toString(), 'transferred_at' => TestClock::sqlParameter(), 'transfer_type' => 'initial_lend', 'from_player_id' => $viewerId, 'to_player_id' => self::OWNER, 'owner_player_id' => $viewerId, 'puzzle_id' => PuzzleFixture::PUZZLE_9000]);
            $database->insert('sold_swapped_item', ['id' => Uuid::uuid7()->toString(), 'listing_type' => 'sell', 'sold_at' => TestClock::sqlParameter(), 'seller_id' => $viewerId, 'buyer_player_id' => self::OWNER, 'puzzle_id' => PuzzleFixture::PUZZLE_9000]);
            $database->executeStatement('INSERT INTO competition_maintainer (competition_id, player_id) VALUES (:event, :player) ON CONFLICT DO NOTHING', ['event' => $event, 'player' => $viewerId]);
            $browser->getCookieJar()->clear();
            TestingLogin::asPlayer($browser, $viewerId);

            foreach (
                [
                '/en/marketplace',
                '/en/marketplace-offers?offset=0',
                '/en/lend-borrow-history/' . $viewerId,
                '/en/sold-swapped-history/' . $viewerId,
                '/en/manage-event-referees/' . $event,
                ] as $url
            ) {
                $content = $this->get($browser, $url);

                // The next offers come as the HTML in an answer for a script
                if (str_contains($url, '-offers')) {
                    $answer = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
                    self::assertIsArray($answer);
                    self::assertIsString($answer['html']);
                    $content = $answer['html'];
                }

                self::assertStringContainsString(self::OWNER_NAME, $content, "No canary: {$url} does not name her to {$who}.");

                if ($who === 'friend') {
                    self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $content, $url);
                } else {
                    self::assertStringNotContainsString(self::HER_CARD, $content, "{$url}: {$who} gets a card that opens for nobody but her friends.");
                }

                if (str_contains($url, '-history/')) {
                    // The histories draw a face and a flag: hers for the friend, the hat for the others
                    $her = $browser->getCrawler()->filter('.history-table a.player-line[href$="' . self::OWNER . '"]');
                    self::assertCount(1, $her, $url);
                    self::assertCount($who === 'friend' ? 0 : 1, $her->filter('.lb-avatar-private'), "{$url}: {$who}");
                    self::assertCount($who === 'friend' ? 1 : 0, $her->filter('img'), "{$url}: {$who}");
                    self::assertCount($who === 'friend' ? 1 : 0, $her->filter('.fi'), "{$url}: {$who}");
                    self::assertSame($who === 'friend', str_contains($content, 'portrait-of-jane-canary'), "{$url}: {$who}");
                }
            }
        }
    }

    /**
     * The page after a result without a time: 404 for everybody who is not in the result, an admin too. Its own people
     * see her as on the page after a time - by name, with her card, only when she let them in, whoever saved it.
     */
    public function testThePageAfterARelaxResultNamesHerToAFriendInTheResultOnly(): void
    {
        $browser = self::createClient();
        $ids = [];

        foreach (['friend' => 'player3', 'stranger' => 'player4'] as $partner => $code) {
            $partnersOwn = Uuid::uuid7();
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleTracking(
                trackingId: $partnersOwn,
                userId: $partner === 'friend' ? PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID : PlayerFixture::PLAYER_WITH_STRIPE_USER_ID,
                puzzleId: PuzzleFixture::PUZZLE_1500_01,
                comment: null,
                finishedPuzzlesPhoto: null,
                groupPlayers: ['#player2'],
                finishedAt: null,
            ));
            $hers = Uuid::uuid7();
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleTracking(
                trackingId: $hers,
                userId: PlayerFixture::PLAYER_PRIVATE_USER_ID,
                puzzleId: PuzzleFixture::PUZZLE_1500_02,
                comment: 'Her own words',
                finishedPuzzlesPhoto: null,
                groupPlayers: ['#' . $code],
                finishedAt: null,
            ));
            $ids[$partner] = [$partnersOwn->toString(), $hers->toString()];
        }

        foreach ($ids['stranger'] as $id) {
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
            $content = $this->get($browser, '/en/tracking-added/' . $id);
            self::assertStringContainsString('Hidden Puzzler', $content);

            foreach ([self::OWNER_NAME, self::OWNER, '#PLAYER2'] as $needle) {
                self::assertStringNotContainsString($needle, $content, 'She solved it with her, but never let her in.');
            }

            foreach ([self::STRANGERS['admin'], self::FRIEND] as $viewerId) {
                TestingLogin::asPlayer($browser, $viewerId);
                $browser->request('GET', '/en/tracking-added/' . $id);
                self::assertResponseStatusCodeSame(404);
            }
        }

        foreach ($ids['friend'] as $id) {
            TestingLogin::asPlayer($browser, self::FRIEND);
            $content = $this->get($browser, '/en/tracking-added/' . $id);
            self::assertStringContainsString(self::OWNER_NAME, $content);
            self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $content);

            foreach (self::STRANGERS as $viewerId) {
                TestingLogin::asPlayer($browser, $viewerId);
                $browser->request('GET', '/en/tracking-added/' . $id);
                self::assertResponseStatusCodeSame(404);
            }
        }
    }

    private function assertOnlyTheFriendSees(KernelBrowser $browser, string $url, string $needle): void
    {
        self::assertStringNotContainsString($needle, $this->get($browser, $url), 'A guest is shown a private player.');
        self::assertStringContainsString('public', (string) $browser->getResponse()->headers->get('Cache-Control'), 'Guest pages stay shared-cacheable.');

        foreach (self::STRANGERS as $who => $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            self::assertStringNotContainsString($needle, $this->get($browser, $url), "A signed-in stranger ({$who}) is shown a private player.");
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString(
            $needle,
            $this->get($browser, $url),
            'The allowed friend does not see the private player here - the page is no canary (or the allow list is broken).',
        );

        $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');
        self::assertStringNotContainsString('public', $cacheControl, 'A page naming a private player must never be shared-cacheable.');
        self::assertStringContainsString('no-store', $cacheControl);
    }

    /**
     * A tap on a name opens the player card (docs/features/players-page/README.md): the card's address is on her name for
     * the friend and nowhere for anybody else, and a name never opens somebody else's card
     */
    public function testHerNameOpensHerCardForTheFriendOnly(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => OfficialResultsFixture::ROUND_GROUP_B],
        );

        $pages = [
            'puzzle page' => '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_01,
            'times board' => '/en/ladder/pairs/1000-pieces',
            'recent activity' => '/en/recent-activity',
            'result detail' => '/en/result/' . PuzzleSolvingTimeFixture::TIME_12,
            'official results' => '/en/events/results-cup/results/group-b',
            'pair page' => '/en/teams/' . self::asText(self::getContainer()->get(Connection::class)->fetchOne('SELECT puzzling_team_id FROM puzzle_solving_time WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_12])),
        ];

        foreach ($pages as $page => $url) {
            $browser->getCookieJar()->clear();
            $this->assertOnlyTheFriendSees($browser, $url, 'data-player-card="' . self::HER_CARD . '"');

            foreach ($browser->getCrawler()->filter('a[data-player-card]') as $link) {
                self::assertInstanceOf(\DOMElement::class, $link);
                self::assertSame(
                    basename((string) parse_url($link->getAttribute('href'), PHP_URL_PATH)),
                    basename($link->getAttribute('data-player-card')),
                    $page . ': the name leads to one player and opens the card of another',
                );
            }
        }
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function providePagesWhereFriendsSeeThePrivatePlayer(): iterable
    {
        yield 'profile' => ['/en/player-profile/' . self::OWNER];
        yield 'results' => ['/en/player-results/' . self::OWNER];
        yield 'puzzle detail, solo time' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_01];
        yield 'puzzle detail, pair time' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_1000_01];
        yield 'recent activity' => ['/en/recent-activity'];
        // The search highlights the match inside the name, so the link to her profile is the tell
        yield 'puzzlers search by name' => ['/en/puzzlers?search=Jane', '/en/player-profile/' . self::OWNER];
        // A board everybody sees her row on, as a Hidden Puzzler - same position for every viewer
        yield 'ladder pairs 1000' => ['/en/ladder/pairs/1000-pieces'];
        yield 'puzzle library' => ['/en/puzzle-library/' . self::OWNER];
    }

    /**
     * Result detail (docs/features/puzzle-result-detail.md) of her pair with a public player: everybody may open
     * it, only the friend sees her name.
     */
    public function testResultDetailOfHerPairNamesHerForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $url = '/en/result/' . PuzzleSolvingTimeFixture::TIME_12;

        self::assertStringNotContainsString(self::OWNER_NAME, $this->get($browser, $url), 'A guest is shown a private player.');

        foreach (self::STRANGERS as $who => $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            self::assertStringNotContainsString(self::OWNER_NAME, $this->get($browser, $url), "A signed-in stranger ({$who}) is shown a private player.");
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, $url));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * The picture editor (docs/features/result-picture.md) of her pair: what it draws goes to the world, so her teammate
     * gets "Team of 2", never her name - strangers get no editor at all
     */
    public function testThePictureOfHerPairNamesHerToNobody(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE puzzle SET image = 'tests/box.jpg'");
        $url = '/en/result/' . PuzzleSolvingTimeFixture::TIME_12 . '/picture';
        $partners = $connection->fetchFirstColumn(
            "SELECT member ->> 'player_id' FROM puzzle_solving_time, json_array_elements(team -> 'puzzlers') member WHERE id = :id AND member ->> 'player_id' IS NOT NULL
             UNION SELECT player_id::text FROM puzzle_solving_time WHERE id = :id",
            ['id' => PuzzleSolvingTimeFixture::TIME_12],
        );
        $partners = array_values(array_diff(array_filter($partners, 'is_string'), [PlayerFixture::PLAYER_PRIVATE]));
        self::assertNotSame([], $partners);

        foreach ($partners as $partner) {
            TestingLogin::asPlayer($browser, $partner);
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString(self::OWNER_NAME, $crawler->filter('.rpe')->outerHtml());
            self::assertStringContainsString('Team of 2', $crawler->filter('.rpe')->outerHtml());
        }

        foreach (array_diff(self::STRANGERS, $partners) as $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(404);
        }
    }

    /**
     * The list of a month under her pair partner's Calendar (docs/features/my-months.md): the pair's solve is a row in it,
     * and it says nothing of who was the other half - neither to a stranger nor to the friend
     */
    public function testHerPartnersCalendarListsThePairsSolveWithoutHer(): void
    {
        $browser = self::createClient();
        $solvedOn = self::getContainer()->get(Connection::class)->fetchOne("SELECT to_char(finished_at, 'YYYY-MM') FROM puzzle_solving_time WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_12]);
        self::assertIsString($solvedOn);
        [$year, $month] = explode('-', $solvedOn);
        $url = '/en/activity-calendar/' . PlayerFixture::PLAYER_REGULAR . '?year=' . $year . '&month=' . (int) $month;

        foreach ([null, ...array_values(self::STRANGERS), self::FRIEND] as $viewerId) {
            if ($viewerId !== null) {
                TestingLogin::asPlayer($browser, $viewerId);
            }

            $this->get($browser, $url);
            $list = $browser->getCrawler()->filter('[data-testid="calendar-month-solves"]')->outerHtml();
            self::assertStringContainsString(PuzzleSolvingTimeFixture::TIME_12, $list, 'No canary: the pair\'s solve is not listed.');
            self::assertStringNotContainsString(self::OWNER_NAME, $list);
            self::assertStringNotContainsString(self::OWNER, $list);
        }
    }

    /**
     * The puzzle's card (docs/features/puzzle-card.md) names whom the viewer's best time together was with: her pair partner
     * is no friend of hers, so neither the card nor its own page has her name, id or code; once she allows him both name her
     */
    public function testThePuzzlesCardNamesHerToHerPartnerOnlyOnceSheAllowsHim(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $code = $connection->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $surfaces = ['card' => ['HTTP_TURBO_FRAME' => 'puzzle-card'], 'page' => []];
        $box = function (array $server) use ($browser): string {
            $this->get($browser, '/en/puzzle-card/' . PuzzleFixture::PUZZLE_1000_01, $server);

            return $browser->getCrawler()->filter('.puzzle-card-box[data-lead="pair_best"]')->text();
        };

        foreach ($surfaces as $surface => $server) {
            self::assertStringContainsString('01:00:00', $box($server), "No canary: the {$surface} does not lead with the pair's time.");
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString(self::OWNER_NAME, $content, $surface);
            self::assertStringNotContainsString(self::OWNER, $content, $surface);
            self::assertDoesNotMatchRegularExpression('/\b' . preg_quote($code, '/') . '\b/i', $content, $surface);
        }

        // A block between the two outranks her choice
        $connection->executeStatement('DELETE FROM user_block WHERE (blocker_id = :owner AND blocked_id = :viewer) OR (blocker_id = :viewer AND blocked_id = :owner)', ['owner' => self::OWNER, 'viewer' => PlayerFixture::PLAYER_REGULAR]);
        $connection->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'viewer' => PlayerFixture::PLAYER_REGULAR],
        );

        foreach ($surfaces as $surface => $server) {
            self::assertStringContainsString(self::OWNER_NAME, $box($server), $surface);
        }
    }

    /**
     * Result photos (docs/features/result-photos.md §4): her pair partner switched "Show to others" on for their pair's
     * photos - a result with a member masked for the viewer shows none of them, so a stranger gets neither the photos
     * (the stored paths) nor her id on the result detail and her partner's pair results; the friend sees the photos
     */
    public function testThePhotosOfHerPairAreShownToTheFriendOnly(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/018d0000-0000-0000-0000-000000000001/pair-cover.jpg' WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_12]);
        $connection->executeStatement(
            "INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES ('019ae000-0000-7000-8000-0000000000c1', :id, 'players/018d0000-0000-0000-0000-000000000001/pair-second.jpg', 2, NULL, " . TestClock::SQL_NOW . ')',
            ['id' => PuzzleSolvingTimeFixture::TIME_12],
        );
        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')', ['id' => PuzzleSolvingTimeFixture::TIME_12]);

        $surfaces = function () use ($browser): array {
            return [
                'result detail' => $this->get($browser, '/en/result/' . PuzzleSolvingTimeFixture::TIME_12),
                'partner pair results' => $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR, 'category' => 'duo'], $browser)->render()->toString(),
                // Phase 3: the puzzle's and the partner's "See all" grids
                'puzzle photos grid' => $this->get($browser, '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_01 . '/photos'),
                'partner photos grid' => $this->get($browser, '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR . '/photos'),
                // ... and the partner's profile with its photo row
                'partner profile' => $this->get($browser, '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR),
                'partner results page' => $this->get($browser, '/en/player-results/' . PlayerFixture::PLAYER_REGULAR . '?category=duo'),
                'partner results, the next rows' => $this->get($browser, '/en/player-result-rows/' . PlayerFixture::PLAYER_REGULAR . '?category=duo&offset=0'),
            ];
        };

        foreach ([null, ...array_values(self::STRANGERS)] as $viewerId) {
            if ($viewerId !== null) {
                TestingLogin::asPlayer($browser, $viewerId);
            }

            foreach ($surfaces() as $surface => $content) {
                $who = $viewerId ?? 'guest';
                self::assertStringNotContainsString('pair-cover.jpg', $content, "{$surface} for {$who}");
                self::assertStringNotContainsString('pair-second.jpg', $content, "{$surface} for {$who}");
                self::assertStringNotContainsString(self::OWNER, $content, "{$surface} for {$who}");
            }
        }

        // Her own photos grid is not there for strangers (a page about her cannot be masked); the live component test
        // helper made the browser rethrow
        $browser->catchExceptions(true);
        $browser->request('GET', '/en/player-profile/' . self::OWNER . '/photos');
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, self::FRIEND);

        foreach ($surfaces() as $surface => $content) {
            self::assertStringContainsString('pair-cover.jpg', $content, $surface);
            self::assertStringContainsString('pair-second.jpg', $content, $surface);
        }
        $this->get($browser, '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_01 . '/photos');
        self::assertGreaterThan(0, $browser->getCrawler()->filter('.rp-grid-caption a[data-player-card]')->count(), 'The name under a photo opens the player card.');
        self::assertStringContainsString('pair-cover.jpg', $this->get($browser, '/en/player-profile/' . self::OWNER . '/photos'), 'Her own grid, for the friend');
    }

    /**
     * An event's Photos page (docs/features/galleries.md §3.3, E1): her shared finish at WJPC 2024 is on it for the friend
     * only - strangers (the admin is the event's team: its Community tab masks her the same) get neither the photo nor her
     */
    public function testHerFinishOnTheEventsPhotosPageIsShownToTheFriendOnly(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/p/her-event-finish.jpg' WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_10]);
        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')', ['id' => PuzzleSolvingTimeFixture::TIME_10]);
        $url = '/en/events/wjpc-2024/photos';

        foreach ([null, ...array_values(self::STRANGERS)] as $viewerId) {
            if ($viewerId !== null) {
                TestingLogin::asPlayer($browser, $viewerId);
            }

            $content = $this->get($browser, $url);
            self::assertStringNotContainsString('her-event-finish.jpg', $content, $viewerId ?? 'guest');
            self::assertStringNotContainsString(self::OWNER, $content, $viewerId ?? 'guest');
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString('her-event-finish.jpg', $this->get($browser, $url));
    }

    /**
     * Her Community upload at WJPC 2024 (docs/features/galleries.md §3.3, E3, Q 4): shown to everybody, credited "A
     * puzzler" - no name, no id anywhere in the page (the stored path carries none), also in the team's manage mode
     * (the admin is the event's team); the friend sees her name
     */
    public function testHerCommunityUploadIsAPuzzlerWithNoIdForStrangers(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $photoId = \SpeedPuzzling\Web\Tests\EventPhotoSeeding::community($connection, \SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture::COMPETITION_WJPC_2024, self::OWNER);
        $path = \SpeedPuzzling\Web\Tests\EventPhotoSeeding::pathOf($connection, $photoId);
        $url = '/en/events/wjpc-2024/photos?view=community';

        foreach ([null, ...array_values(self::STRANGERS)] as $viewerId) {
            if ($viewerId !== null) {
                TestingLogin::asPlayer($browser, $viewerId);
            }

            $content = $this->get($browser, $url);
            self::assertStringContainsString($path, $content, 'No canary: the upload is not on the page for ' . ($viewerId ?? 'guest'));
            self::assertStringNotContainsString(self::OWNER, $content, $viewerId ?? 'guest');
            self::assertStringNotContainsString(self::OWNER_NAME, $content, $viewerId ?? 'guest');
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        $friends = $this->get($browser, $url);
        self::assertStringContainsString(self::OWNER_NAME, $friends);
        self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $friends);
    }

    /**
     * The compare page (docs/features/player-comparison.md): a shared comparison of her - solo, or her pair with a public
     * player - names her for the friend only. Strangers get the pair with her masked, and her alone not at all.
     */
    public function testComparePageNamesHerForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $pairId = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT puzzling_team_id FROM puzzle_solving_time WHERE id = :id',
            ['id' => PuzzleSolvingTimeFixture::TIME_12],
        );
        self::assertIsString($pairId);

        $urls = [
            'solo' => '/en/compare?kind=solo&with=p-' . self::OWNER,
            'pair' => '/en/compare?kind=pairs&with=t-' . $pairId,
        ];

        foreach (self::STRANGERS as $who => $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);

            foreach ($urls as $what => $url) {
                self::assertStringNotContainsString(self::OWNER_NAME, $this->get($browser, $url), "A signed-in stranger ({$who}) is shown a private player ({$what}).");
            }
        }

        TestingLogin::asPlayer($browser, self::FRIEND);

        foreach ($urls as $what => $url) {
            self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, $url), "The allowed friend does not see the private player ({$what}).");
            self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        }
    }

    /**
     * Her own results do not exist for anybody she did not allow - a page about one player cannot be masked.
     */
    /**
     * The recap's prediction card of her solo time: its "Why?" facts are her own history (earlier times, their dates).
     * A member she never allowed gets no card at all and no "Why?" sheet; an admin sees what she saw (claims are looked
     * into that way - docs/features/insights/README.md §3 "Prediction windows")
     */
    public function testThePredictionCardOfHerSoloTimeIsNotShownToAStranger(): void
    {
        $browser = self::createClient();
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $time = $entityManager->find(\SpeedPuzzling\Web\Entity\PuzzleSolvingTime::class, PuzzleSolvingTimeFixture::TIME_02);
        self::assertNotNull($time);
        $time->recordPrediction(
            \SpeedPuzzling\Web\Value\SolvingTimePrediction::predicted(
                new \SpeedPuzzling\Web\Results\TimePredictionResult(1600, 1500, 1700, 1.0, isPersonalized: true, personalSolveCount: 1, predictedAttemptNumber: 2, lastTimeSeconds: 1987),
                \SpeedPuzzling\Web\Value\TimePredictionSource::Live,
                3,
            ),
            new \DateTimeImmutable('2026-10-01 12:00:00'),
        );
        $entityManager->flush();

        $recap = '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_02;

        TestingLogin::asPlayer($browser, self::STRANGERS['member']);
        $crawler = $browser->request('GET', $recap);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid^="recap-prediction"]'), 'A stranger is shown the prediction card of a private player.');
        self::assertStringNotContainsString('33:07', (string) $browser->getResponse()->getContent());
        $browser->request('GET', $recap . '/prediction');
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, self::STRANGERS['admin']);
        $crawler = $browser->request('GET', $recap);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('33:07', $crawler->filter('[data-testid="recap-prediction-facts"]')->text());
    }

    /**
     * The recap's pair/team card of a pair she is in (TIME_12, with PLAYER_REGULAR): a member she never allowed sees
     * nothing of it - not even the neutral line other members get for a public pair; an admin sees it
     * (docs/features/pair-team-predictions/README.md "As built (step 3)")
     */
    public function testThePairPredictionOfAPairSheIsInIsNotShownToAStranger(): void
    {
        $browser = self::createClient();
        /** @var Connection $connection */
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement(
            "INSERT INTO solving_time_prediction (id, time_id, predictor, model_version, source, predictable, method, predicted_seconds, range50_low, range50_high, range80_low, range80_high, difficulty_source, window_bucket, rough, basis, results_together, fingerprint, computed_at)
            VALUES (gen_uuid_v7(), :time, 'group_shown', 2, 'live', true, 'statistical', 3333, 3100, 3500, 2900, 3800, 'solves', 'firm', false, 'together', 2, 'canary', TIMESTAMP '2026-10-01 12:00:00')",
            ['time' => PuzzleSolvingTimeFixture::TIME_12],
        );

        $recap = '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_12;

        TestingLogin::asPlayer($browser, self::STRANGERS['member']);
        $crawler = $browser->request('GET', $recap);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid^="recap-group-prediction"]'), 'A stranger is shown the pair prediction of a pair with a private player.');
        self::assertStringNotContainsString('55:33', (string) $browser->getResponse()->getContent());

        TestingLogin::asPlayer($browser, self::STRANGERS['admin']);
        $crawler = $browser->request('GET', $recap);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="recap-group-prediction"]'));
    }

    public function testResultDetailOfHerSoloTimeExistsForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $url = '/en/result/' . PuzzleSolvingTimeFixture::TIME_02;

        $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(404);

        foreach (self::STRANGERS as $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(404);
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, $url));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * Rankings that leave private players OUT leave them out for everybody, the friend included -
     * nobody is ranked differently for different viewers. (Boards that list them as a Hidden Puzzler
     * - pairs, groups, most active - keep every row and position and only name her for the friend.)
     */
    /**
     * Not even her id (UUID): rows are keyed by ids for the apps' morph (native-chrome.md "Page cache, after stage B") - a
     * masked row ("Hidden Puzzler") must never carry it. The Hub, the Community page (Most active of every period) and
     * the profile results of her pair partner, for a guest and for strangers
     */
    public function testHerIdIsNowhereForStrangers(): void
    {
        $browser = self::createClient();
        $this->recalculateCommunityStats();
        // Their pair is his newest result: the profile has the latest five
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle_solving_time SET tracked_at = ' . TestClock::SQL_NOW . ', finished_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_12]);

        foreach ([null, ...array_values(self::STRANGERS)] as $viewerId) {
            if ($viewerId !== null) {
                TestingLogin::asPlayer($browser, $viewerId);
            }
            $label = $viewerId ?? 'guest';

            foreach (['/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, '/en/player-results/' . PlayerFixture::PLAYER_REGULAR . '?category=duo', '/en/player-result-rows/' . PlayerFixture::PLAYER_REGULAR . '?category=duo&offset=0'] as $url) {
                self::assertStringContainsString(PuzzleSolvingTimeFixture::TIME_12, $this->get($browser, $url), "No canary: {$url} does not show their pair.");
            }

            // The Community page renders Most active of every period in the page (Home's Most active board moved there)
            foreach (['/en/hub', '/en/puzzlers', '/en/puzzlers?scope=us', '/en/puzzlers/all?period=all_time&kind=solo', '/en/recent-activity', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, '/en/player-results/' . PlayerFixture::PLAYER_REGULAR . '?category=duo', '/en/player-result-rows/' . PlayerFixture::PLAYER_REGULAR . '?category=duo&offset=0'] as $url) {
                self::assertStringNotContainsString(self::OWNER, $this->get($browser, $url), "{$url} for {$label}");
            }

            foreach (['solo', 'duo', 'group'] as $category) {
                $results = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR, 'category' => $category], $browser)->render()->toString();
                self::assertStringNotContainsString(self::OWNER, $results, "her partner's {$category} results for {$label}");
            }
        }
    }

    /**
     * The full Times boards are class B in the apps (native-chrome.md "Times boards as B"): the board as the apps get it
     * (refresh meta) and the rows its reveals add (LadderRowsController's Turbo Stream) carry not even her id for a guest
     * and for strangers. 30 seeded pairs faster than hers push her pair (masked for them) below the first window - it
     * arrives only through a reveal: the friend she allowed sees her name in the revealed rows and not on the page, so
     * this is a canary of the stream answer, not only of the page
     */
    public function testHerIdIsNowhereOnTheFullBoardsInTheApps(): void
    {
        $browser = self::createClient();
        $app = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1191; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar nav-badges share haptic system-browser]';
        $url = '/en/ladder/pairs/1000-pieces';
        // Her pair (with John Doe) solved PUZZLE_1000_03 in 4000 s: 30 pairs at 101-130 s stand before it
        $this->seedPairs(PuzzleFixture::PUZZLE_1000_03, 30, firstSeconds: 100);

        $revealed = function () use ($browser, $app, $url): array {
            $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $app]);
            self::assertResponseIsSuccessful($url);
            $page = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('msp-page-cache', $page, "{$url}: the apps' class B page");
            $onScreen = new TimesBoardOnScreen((new Crawler($page, 'http://localhost/'))->filter('[data-live-name-value="LadderTable"]'));
            $onScreen->revealAll($browser);

            return [$page, $onScreen->answers];
        };

        // Her pair arrives through a reveal: the friend she allowed sees her name only in the revealed rows
        TestingLogin::asPlayer($browser, self::FRIEND);
        [$page, $answers] = $revealed();
        self::assertStringNotContainsString(self::OWNER_NAME, $page, 'Her pair must be below the first window - else the stream is not covered.');
        self::assertStringContainsString(self::OWNER_NAME, $answers, 'Her pair must arrive through a reveal - else this is no canary.');
        $browser->getCookieJar()->clear();

        foreach ([null, ...array_values(self::STRANGERS)] as $viewerId) {
            if ($viewerId !== null) {
                TestingLogin::asPlayer($browser, $viewerId);
            }
            $label = $viewerId ?? 'guest';

            [$page, $answers] = $revealed();
            self::assertNotSame('', $answers, "{$url}: rows to reveal for {$label}");
            self::assertStringNotContainsString(self::OWNER, $page, "{$url} for {$label}");
            self::assertStringNotContainsString(self::OWNER_NAME, $answers, "{$url}: her name in the revealed rows for {$label}");
            self::assertStringNotContainsString(self::OWNER, $answers, "{$url}: her id in the revealed rows for {$label}");
        }
    }

    #[DataProvider('provideGlobalRankings')]
    public function testGlobalRankingsShowThePrivatePlayerToNobody(string $url): void
    {
        $browser = self::createClient();

        foreach ([null, ...array_values(self::STRANGERS), self::FRIEND] as $viewerId) {
            if ($viewerId !== null) {
                TestingLogin::asPlayer($browser, $viewerId);
            }

            self::assertStringNotContainsString(self::OWNER_NAME, $this->get($browser, $url));
        }
    }

    /**
     * The Times boards once more with the shared board snapshot on (production's path)
     */
    #[DataProvider('provideTimesBoards')]
    public function testTimesBoardsShowThePrivatePlayerToNobodyWithTheSharedSnapshot(string $url): void
    {
        $this->useTheSharedBoardSnapshot();
        $this->testGlobalRankingsShowThePrivatePlayerToNobody($url);
    }

    public function testHerPairOnTheBoardNamesHerForTheFriendOnlyWithTheSharedSnapshot(): void
    {
        $this->useTheSharedBoardSnapshot();
        $this->testOnlyTheAllowedFriendSeesThePrivatePlayer('/en/ladder/pairs/1000-pieces');
    }

    /**
     * The Times boards read from a snapshot an earlier request built (production's usual path - the canaries above build
     * it in every request): the guest, strangers and the friend after a warm-up request, her pair named for the friend only
     */
    #[DataProvider('provideTimesBoards')]
    public function testTimesBoardsShowThePrivatePlayerToNobodyFromAnEarlierSnapshot(string $url): void
    {
        $this->useTheSharedBoardSnapshot();
        $browser = self::createClient();
        $this->keepTheBoardSnapshotBetweenRequests($browser);
        $this->get($browser, $url);

        $this->profileTheNextRequest($browser);
        self::assertStringNotContainsString(self::OWNER_NAME, $this->get($browser, $url), 'A guest is shown a private player.');
        $this->assertTheBoardWasReadFromTheSnapshot($browser);

        foreach ([...array_values(self::STRANGERS), self::FRIEND] as $viewerId) {
            TestingLogin::asPlayer($browser, $viewerId);
            $this->profileTheNextRequest($browser);
            self::assertStringNotContainsString(self::OWNER_NAME, $this->get($browser, $url));
            $this->assertTheBoardWasReadFromTheSnapshot($browser);
        }
    }

    public function testHerPairOnTheBoardNamesHerForTheFriendOnlyFromAnEarlierSnapshot(): void
    {
        $this->useTheSharedBoardSnapshot();
        $browser = self::createClient();
        $this->keepTheBoardSnapshotBetweenRequests($browser);
        $url = '/en/ladder/pairs/1000-pieces';
        $this->get($browser, $url);

        $this->profileTheNextRequest($browser);
        $this->get($browser, $url);
        $this->assertTheBoardWasReadFromTheSnapshot($browser);

        // Guest, strangers and the friend, every one of them reading the snapshot built above
        $this->assertOnlyTheFriendSees($browser, $url, self::OWNER_NAME);
    }

    /**
     * The place in the viewer's card on the puzzle page (docs/features/puzzle-page.md "My card first") is counted before the
     * filters, on its own: a private player is in neither number for a stranger, and in both for the friend who sees her
     */
    public function testAPrivatePlayerIsNotCountedInAStrangersPlaceOnThePuzzlePage(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $puzzle = PuzzleFixture::PUZZLE_1000_04;
        // The private player first, five others, then the two viewers. Only she and the viewers have a first try
        $this->seedSoloTime($puzzle, self::OWNER, 1000, firstAttempt: true);
        $this->seedSoloSolvers($puzzle, 5);
        $this->seedSoloTime($puzzle, PlayerFixture::PLAYER_WITH_STRIPE, 6000, firstAttempt: true);
        $this->seedSoloTime($puzzle, self::FRIEND, 6001, firstAttempt: true);
        $connection->executeStatement(
            "INSERT INTO membership (id, player_id, created_at, granted_until) VALUES (:id, :player, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . " + INTERVAL '1 year')",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::FRIEND],
        );

        foreach ([PlayerFixture::PLAYER_WITH_STRIPE => ['#6 of 7', '2 times'], self::FRIEND => ['#8 of 8', '3 times']] as $viewer => [$place, $filtered]) {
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
     * ... and in the rows a tap brings there (PuzzleTimesRowsController)
     */
    public function testAPrivatePlayerIsNotInTheRowsThePuzzlePageAddsForAStranger(): void
    {
        $browser = self::createClient();
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_1000_04, 3);
        $this->seedSoloTime(PuzzleFixture::PUZZLE_1000_04, self::OWNER, 6000);
        $rows = PuzzleTimesOnScreen::rowsAfterTheFirst($browser, PuzzleFixture::PUZZLE_1000_04);
        self::assertStringContainsString('id="leaderboard-row-', $rows, 'No rows, no canary.');
        self::assertStringNotContainsString(self::OWNER, $rows, 'guest');

        foreach ([...array_fill_keys(self::STRANGERS, false), self::FRIEND => true] as $viewer => $sees) {
            TestingLogin::asPlayer($browser, $viewer);
            $rows = PuzzleTimesOnScreen::rowsAfterTheFirst($browser, PuzzleFixture::PUZZLE_1000_04);
            self::assertSame($sees, str_contains($rows, self::OWNER_NAME), $viewer);
            self::assertSame($sees, str_contains($rows, self::OWNER), $viewer);
        }
    }

    /**
     * A public player on the board turns private after the snapshot was built: gone at once for everybody - the guest,
     * strangers and a friend on his own allow list (global rankings stay closed to private players, friends included) -
     * on the board and in the rows its "Show more" adds (LadderRowsController). The snapshot keeps his best time; who
     * stands on the board is decided at read.
     */
    public function testAPlayerTurningPrivateLeavesTheBoardBuiltBeforeAndItsAddedRows(): void
    {
        $this->useTheSharedBoardSnapshot();
        $browser = self::createClient();
        $this->keepTheBoardSnapshotBetweenRequests($browser);
        // 30 solvers faster than every fixture time: John Doe (28:20) stands below the first 25 rows
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 30, firstSeconds: 100);
        $url = '/en/ladder/solo/500-pieces';
        $john = PlayerFixture::PLAYER_REGULAR_NAME;

        $onScreen = new TimesBoardOnScreen((new Crawler($this->get($browser, $url), 'http://localhost/'))->filter('[data-live-name-value="LadderTable"]'));
        $onScreen->revealAll($browser);
        self::assertStringContainsString($john, $onScreen->answers, 'John Doe must be on the board before - else this is no canary.');
        // A private player's row would show as a hidden puzzler, so the rows are counted too: his must be gone, not masked
        $rowsBefore = count($onScreen->ranks());

        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        // His own friend (the class's FRIEND is Jane's): allowed to see his profile, still not on the global board
        $database->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => PlayerFixture::PLAYER_REGULAR, 'viewer' => self::FRIEND],
        );

        foreach ([null, ...array_values(self::STRANGERS), self::FRIEND] as $viewerId) {
            if ($viewerId === null) {
                $browser->getCookieJar()->clear();
            } else {
                TestingLogin::asPlayer($browser, $viewerId);
            }

            $who = $viewerId ?? 'guest';
            $this->profileTheNextRequest($browser);
            $page = $this->get($browser, $url);
            $this->assertTheBoardWasReadFromTheSnapshot($browser);
            self::assertStringNotContainsString($john, $page, "A player who turned private is still on the board for {$who}.");

            $onScreen = new TimesBoardOnScreen((new Crawler($page, 'http://localhost/'))->filter('[data-live-name-value="LadderTable"]'));
            $this->profileTheNextRequest($browser);
            $onScreen->tap($browser, $onScreen->hasGapRow() ? 'down' : 'more');
            $this->assertTheBoardWasReadFromTheSnapshot($browser);
            $onScreen->revealAll($browser);
            self::assertStringNotContainsString($john, $onScreen->answers, "A player who turned private is still in the added rows for {$who}.");
            self::assertCount($rowsBefore - 1, $onScreen->ranks(), "A player who turned private still has a row on the board for {$who}.");
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTimesBoards(): iterable
    {
        yield 'ladder solo 500' => ['/en/ladder/solo/500-pieces'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideGlobalRankings(): iterable
    {
        yield 'ladder solo 500' => ['/en/ladder/solo/500-pieces'];
        // Records with a filter read the board live (no shared snapshot)
        yield 'records solo 500, last 12 months' => ['/en/ladder/solo/500-pieces?period=last-12-months'];
        yield 'MSP rating' => ['/en/msp-rating'];
        yield 'players of a country' => ['/en/players-from-country/us'];
        yield 'puzzlers (most favourited)' => ['/en/puzzlers'];
    }

    public function testPlayerPickerFindsThePrivatePlayerByNameForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $url = '/en/player-search-autocomplete/?query=Jane';

        foreach (self::STRANGERS as $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            $content = $this->get($browser, $url);
            self::assertStringNotContainsString(self::OWNER_NAME, $content);
            self::assertStringNotContainsString(self::OWNER, $content);
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString(self::OWNER, $this->get($browser, $url));
    }

    public function testStrangersFindThePrivatePlayerByExactCodeOnlyAndWithoutAName(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        // Part of the code is not enough
        self::assertStringNotContainsString(self::OWNER, $this->get($browser, '/en/player-search-autocomplete/?query=player'));

        // The whole code is - that is how a private player is added to a pair/team time
        $content = $this->get($browser, '/en/player-search-autocomplete/?query=player2');
        self::assertStringContainsString(self::OWNER, $content);
        self::assertStringNotContainsString(self::OWNER_NAME, $content);
        self::assertStringNotContainsString('Jane', $content);
        // Nor the town the list shows beside a name - the friend reads it
        self::assertStringNotContainsString('New York', $content);
        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString('New York', $this->get($browser, '/en/player-search-autocomplete/?query=player2'));
    }

    /**
     * The site search (docs/features/site-search.md) - its results fragment (the web overlay, the apps' native screen)
     * and its page: found by name for the friend only. Never stored by anybody (`no-store`)
     */
    public function testTheSiteSearchFindsHerByNameForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $needle = '/en/player-profile/' . self::OWNER;

        foreach (['/en/search/results?q=Jane', '/en/search?q=Jane'] as $url) {
            self::assertStringNotContainsString($needle, $this->get($browser, $url), "{$url}: a guest is shown a private player.");

            foreach (self::STRANGERS as $who => $strangerId) {
                TestingLogin::asPlayer($browser, $strangerId);
                self::assertStringNotContainsString($needle, $this->get($browser, $url), "{$url}: a signed-in stranger ({$who}) is shown a private player.");
            }

            TestingLogin::asPlayer($browser, self::FRIEND);
            self::assertStringContainsString($needle, $this->get($browser, $url), "{$url}: the allowed friend does not find her - no canary.");
            self::assertStringNotContainsString('public', (string) $browser->getResponse()->headers->get('Cache-Control'));
            self::ensureKernelShutdown();
            $browser = self::createClient();
        }
    }

    /**
     * The site search finds her by the whole code only (#PLAYER2 as it is shown, or without the #), and then masked
     */
    public function testTheSiteSearchFindsHerByExactCodeOnlyAndMasked(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertStringNotContainsString(self::OWNER, $this->get($browser, '/en/search/results?q=player'));

        foreach (['player2', '%23PLAYER2'] as $code) {
            $content = $this->get($browser, '/en/search/results?q=' . $code);
            self::assertStringContainsString(self::OWNER, $content, $code);
            self::assertStringNotContainsString(self::OWNER_NAME, $content, $code);
            self::assertStringNotContainsString('Jane', $content, $code);
            self::assertStringContainsString('#PLAYER2', $content, $code);
        }
    }

    public function testAFollowedPrivatePlayerIsListedByCodeNotAsABlankRow(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET favorite_players = :favorites WHERE id = :id',
            ['favorites' => json_encode([self::OWNER]), 'id' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        // The follower's own favorites list - the Players page no longer lists favorites
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $content = $this->get($browser, '/en/player-favorites/' . PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertStringNotContainsString(self::OWNER_NAME, $content);
        self::assertStringContainsString('Hidden Puzzler', $content);
        self::assertStringContainsString('#PLAYER2', $content);
        self::assertStringNotContainsString(self::HER_CARD, $content);
    }

    /**
     * "Who has you in favorites" on the favorite puzzlers page (the owner's alone): the friend sees her name, anybody
     * else only a count - not even her code.
     */
    public function testFavoritesPageNamesAPrivateFollowerToTheFriendOnly(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET favorite_players = :favorites WHERE id = :id',
            ['favorites' => json_encode([self::FRIEND, ...array_values(self::STRANGERS)]), 'id' => self::OWNER],
        );

        foreach (self::STRANGERS as $who => $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            $content = $this->get($browser, '/en/player-favorites/' . $strangerId);
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "A signed-in stranger ({$who}) is shown a private follower.");
            self::assertStringNotContainsString(self::OWNER, $content, "A signed-in stranger ({$who}) is shown a private follower.");
            self::assertStringNotContainsString('PLAYER2', $content, "A signed-in stranger ({$who}) is shown a private follower's code.");
            self::assertStringContainsString('1 private puzzler', $content, 'No canary: the private follower is not counted.');
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        $friends = $this->get($browser, '/en/player-favorites/' . self::FRIEND);
        self::assertStringContainsString(self::OWNER_NAME, $friends);
        self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $friends);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * The photo in the head opens large: for the friend and herself, for anybody else it is not in the page at all
     */
    public function testHerPhotoOpensLargeForTheFriendOnly(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE player SET avatar = 'players/portrait-of-jane-canary.jpg' WHERE id = :owner", ['owner' => self::OWNER]);

        foreach (['a guest' => null, ...self::STRANGERS, 'friend' => self::FRIEND, 'herself' => self::OWNER] as $who => $viewerId) {
            $browser->getCookieJar()->clear();

            if ($viewerId !== null) {
                TestingLogin::asPlayer($browser, $viewerId);
            }

            $crawler = $browser->request('GET', '/en/player-profile/' . self::OWNER);
            self::assertResponseIsSuccessful();
            $sees = in_array($who, ['friend', 'herself'], true);
            self::assertCount($sees ? 1 : 0, $crawler->filter('.player-head-avatar a[data-action="photo-viewer#open"]'), $who);
            self::assertSame($sees, str_contains((string) $browser->getResponse()->getContent(), 'portrait-of-jane-canary'), $who);
        }
    }

    /**
     * The friend reads the name on the page; the head of that page follows the player's own
     * setting, so nothing the friend's browser shares, unfurls or "reads later" carries an identity.
     */
    public function testFriendsProfilePageHeadStaysAnonymous(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::FRIEND);

        $crawler = $browser->request('GET', '/en/player-profile/' . self::OWNER);
        self::assertResponseIsSuccessful();

        $head = $crawler->filter('head')->html();
        self::assertStringNotContainsString(self::OWNER_NAME, $head);
        self::assertStringNotContainsString('Jane', $head);
        self::assertStringContainsString('noindex', $head);
        self::assertCount(0, $crawler->filter('script[type="application/ld+json"]')->reduce(
            static fn ($node): bool => str_contains($node->text(), 'ProfilePage'),
        ));

        self::assertStringContainsString(self::OWNER_NAME, $crawler->filter('body')->html());
    }

    /**
     * The other pages of one player, opened by the friend she allowed: her name is on the page, never in its head - the
     * page's title follows the player's own setting (`profile_head_name()`), it lands in tabs, history and previews. Her
     * rating card is not here: the ranking has a private player for nobody.
     */
    public function testTheHeadsOfHerOtherPagesStayAnonymousForTheFriend(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $collection = Uuid::uuid7()->toString();
        $database->executeStatement(
            "UPDATE player SET wish_list_visibility = 'public', solved_puzzles_visibility = 'public', unsolved_puzzles_visibility = 'public',
                puzzle_collection_visibility = 'public', lend_borrow_list_visibility = 'public' WHERE id = :id",
            ['id' => self::OWNER],
        );
        $database->executeStatement(
            "INSERT INTO collection (id, player_id, name, description, visibility, created_at) VALUES (:id, :owner, 'Rainy days', NULL, 'public', " . TestClock::SQL_NOW . ')',
            ['id' => $collection, 'owner' => self::OWNER],
        );
        // Achievements open for members only
        $database->executeStatement(
            "INSERT INTO membership (id, player_id, created_at, granted_until) VALUES (:id, :player, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . " + INTERVAL '1 year')",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::OWNER],
        );
        TestingLogin::asPlayer($browser, self::FRIEND);

        $pages = [
            '/en/activity-calendar/' . self::OWNER,
            '/en/player-results/' . self::OWNER,
            '/en/player-statistics/' . self::OWNER,
            '/en/player-achievements/' . self::OWNER,
            '/en/player-profile/' . self::OWNER . '/galleries',
            self::HER_CARD,
            '/en/puzzle-library/' . self::OWNER,
            '/en/puzzle-collection/' . self::OWNER,
            '/en/solved-puzzles/' . self::OWNER,
            '/en/unsolved-puzzles/' . self::OWNER,
            '/en/wish-list/' . self::OWNER,
            '/en/sell-swap-list/' . self::OWNER,
            '/en/lend-borrow-list/' . self::OWNER,
            '/en/collection/' . $collection,
        ];

        foreach ($pages as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertStringNotContainsString(self::OWNER_NAME, $crawler->filter('head')->html(), $url);
            self::assertStringContainsString(self::OWNER_NAME, $crawler->filter('body')->html(), $url . ' does not name her to the friend - no canary.');
        }
    }

    /**
     * Her short link /@code (docs/features/profile-link.md): what chat apps read says nothing of her, also when the
     * friend's own browser asks with such a user agent
     */
    public function testTheShortLinksPreviewNeverNamesHer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET code = 'hidden7' WHERE id = :id", ['id' => self::OWNER]);

        foreach ([null, self::FRIEND] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $browser->request('GET', '/@hidden7', server: ['HTTP_USER_AGENT' => 'WhatsApp/2.23.20.0']);
            self::assertResponseIsSuccessful();
            $html = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('og:image', $html);
            self::assertStringNotContainsString(self::OWNER_NAME, $html);
            self::assertStringNotContainsString('Jane', $html);
        }
    }

    /**
     * Android's personal widget (widget.md "Personal widget") lists the followed puzzlers' newest results as the viewer:
     * a stranger following her never sees her there, the friend she allowed does - the same rule as her profile.
     */
    public function testThePersonalWidgetShowsHerOnlyToTheFriend(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        foreach ([[PlayerFixture::PLAYER_REGULAR, 2200], [self::OWNER, 1500]] as [$playerId, $seconds]) {
            $connection->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count)
                 VALUES (:id, :player, :puzzle, :seconds, " . TestClock::SQL_NOW . " - INTERVAL '10 minutes', " . TestClock::SQL_NOW . " - INTERVAL '10 minutes', true, false, 'solo', 1)",
                ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'seconds' => $seconds],
            );
        }
        $connection->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ') ON CONFLICT DO NOTHING',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'viewer' => self::FRIEND],
        );

        foreach ([self::FRIEND => true, self::STRANGERS['member'] => false] as $viewer => $seesHer) {
            $connection->executeStatement(
                "UPDATE player SET favorite_players = json_build_array(:owner::text, :regular::text) WHERE id = :id",
                ['owner' => self::OWNER, 'regular' => PlayerFixture::PLAYER_REGULAR, 'id' => $viewer],
            );
            $browser->restart();
            TestingLogin::asPlayer($browser, $viewer);
            $userId = $connection->fetchOne('SELECT user_id FROM player WHERE id = :id', ['id' => $viewer]);
            self::assertIsString($userId);
            $account = self::getContainer()->get(\SpeedPuzzling\Web\Repository\UserAccountRepository::class)->findByUserId($userId);
            self::assertNotNull($account);
            $token = self::getContainer()->get(\SpeedPuzzling\Web\Services\Native\NativeWidgetToken::class)->issue($account);
            $browser->restart();

            $content = $this->get($browser, '/native/widget/me_v1.json', ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
            self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content, 'No canary: the personal widget names nobody.');
            if ($seesHer) {
                self::assertStringContainsString(self::OWNER_NAME, $content, 'The friend she allowed sees her, as on her profile.');
            } else {
                self::assertStringNotContainsString(self::OWNER_NAME, $content, 'The personal widget names a private player to a stranger.');
                self::assertStringNotContainsString(self::OWNER, $content);
            }
        }
    }

    /**
     * The apps' home-screen widget (docs/features/mobile-apps/widget.md) is one anonymous snapshot for everybody: it
     * never names a private player, not even for the friend she allowed - whoever asks first fills the shared cache.
     * John's solve beside hers proves the widget names players at all.
     */
    public function testTheWidgetNeverNamesHerEvenForTheFriend(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        foreach ([[PlayerFixture::PLAYER_REGULAR, 2200], [self::OWNER, 1500]] as [$playerId, $seconds]) {
            $connection->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count)
                 VALUES (:id, :player, :puzzle, :seconds, " . TestClock::SQL_NOW . " - INTERVAL '10 minutes', " . TestClock::SQL_NOW . " - INTERVAL '10 minutes', true, false, 'solo', 1)",
                ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'seconds' => $seconds],
            );
        }

        foreach ([self::FRIEND, null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            $content = $this->get($browser, '/native/widget/community_v1.json');
            self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content, 'No canary: the widget names nobody.');
            self::assertStringNotContainsString(self::OWNER_NAME, $content, 'The widget names a private player.');
        }

        // The apps' guest Home shows the same last day (docs/features/mobile-apps/guest-home.md) - guests only
        $browser->restart();
        $content = $this->get($browser, '/native/en/welcome');
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content, 'No canary: the guest Home names nobody.');
        self::assertStringNotContainsString(self::OWNER_NAME, $content, 'The guest Home names a private player.');

        // The web homepage shows the same snapshot (docs/features/homepage.md): a guest at the root, the friend on /cs
        foreach ([[null, '/'], [self::FRIEND, '/cs']] as [$viewer, $url]) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            $content = $this->get($browser, $url);
            self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content, 'No canary: the homepage names nobody.');
            self::assertStringNotContainsString(self::OWNER_NAME, $content, 'The homepage names a private player.');
        }
    }

    /**
     * "This list is private" of a player whose whole profile is private, with its button to her profile: a guest and
     * strangers read the masked name there and behind the button, the name of her collection nobody. Her friend reads her
     * name on the page, the page's title (a link's preview, a search engine) never has it.
     */
    public function testHerPrivateListsAndTheProfileBehindTheirButtonNameHerForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $collection = Uuid::uuid7()->toString();
        $database->executeStatement(
            "UPDATE player SET wish_list_visibility = 'private', solved_puzzles_visibility = 'private', unsolved_puzzles_visibility = 'private',
                puzzle_collection_visibility = 'private', lend_borrow_list_visibility = 'private' WHERE id = :id",
            ['id' => self::OWNER],
        );
        $database->executeStatement(
            "INSERT INTO collection (id, player_id, name, description, visibility, created_at) VALUES (:id, :owner, 'Zzyzx Secret Shelf', NULL, 'private', " . TestClock::SQL_NOW . ')',
            ['id' => $collection, 'owner' => self::OWNER],
        );

        foreach ([null, ...array_values(self::STRANGERS), self::FRIEND] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach (['wish-list', 'solved-puzzles', 'unsolved-puzzles', 'puzzle-collection', 'lend-borrow-list', 'collection'] as $list) {
                $url = '/en/' . $list . '/' . ($list === 'collection' ? $collection : self::OWNER);
                $content = $this->get($browser, $url);
                $page = $browser->getCrawler();
                self::assertCount(1, $page->filter('[data-testid="private-list"]'), $url . ' is not the private page - no canary.');
                self::assertStringNotContainsString('Zzyzx Secret Shelf', $content, $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $page->filter('head')->html(), $url);
                $profile = $page->filter('.one-thing .btn')->attr('href');
                self::assertSame('/en/player-profile/' . self::OWNER, $profile);

                if ($viewer === self::FRIEND) {
                    self::assertStringContainsString(self::OWNER_NAME, $page->filter('.one-thing-text')->text(), $url);
                } else {
                    self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
                }
            }

            $content = $this->get($browser, '/en/player-profile/' . self::OWNER);
            $viewer === self::FRIEND
                ? self::assertStringContainsString(self::OWNER_NAME, $content)
                : self::assertStringNotContainsString(self::OWNER_NAME, $content, 'The button of a private list leads to her name.');
        }
    }

    /**
     * "Only people I choose" (docs/features/collections/home-collection/sharing.md): she shares her main collection
     * with the friend and with a member stranger. Being chosen never reveals a private profile - the stranger gets
     * neither the collection nor her name, on her pages or in "Shared with you" on their own library; the friend
     * (on her allow list) gets both.
     */
    public function testHerSharedCollectionOpensForAChosenFriendOnlyWhenTheyAreOnTheAllowList(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'shared' WHERE id = :id", ['id' => self::OWNER]);
        $database->executeStatement(
            'INSERT INTO collection_item (id, added_at, collection_id, player_id, puzzle_id) VALUES (:id, ' . TestClock::SQL_NOW . ', NULL, :owner, :puzzle)',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'puzzle' => PuzzleFixture::PUZZLE_3000],
        );
        foreach ([self::FRIEND, self::STRANGERS['member']] as $viewer) {
            $database->executeStatement(
                'INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (:id, :owner, NULL, :viewer, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'viewer' => $viewer],
            );
        }
        $collectionUrl = '/en/puzzle-collection/' . self::OWNER;

        TestingLogin::asPlayer($browser, self::STRANGERS['member']);
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_3000, $this->get($browser, $collectionUrl));
        self::assertSame('', CollectionListAnswers::everything($browser, $collectionUrl, [PuzzleFixture::PUZZLE_3000]));
        $ownLibrary = $this->get($browser, '/en/puzzle-library/' . self::STRANGERS['member']);
        self::assertStringNotContainsString('library-shared-with-you-section', $ownLibrary);
        self::assertStringNotContainsString(self::OWNER_NAME, $ownLibrary);

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString(PuzzleFixture::PUZZLE_3000, $this->get($browser, $collectionUrl), 'No canary: the chosen friend does not see her shared collection.');
        self::assertStringContainsString(PuzzleFixture::PUZZLE_3000, CollectionListAnswers::everything($browser, $collectionUrl, [PuzzleFixture::PUZZLE_3000]));
        $ownLibrary = $this->get($browser, '/en/puzzle-library/' . self::FRIEND);
        self::assertStringContainsString('library-shared-with-you-section', $ownLibrary);
        self::assertStringContainsString(self::OWNER_NAME, $ownLibrary);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * Her solves on her own collection page ("Solved by …" chips, the card's line and data-owner-solved -
     * docs/features/collections/home-collection/README.md "Solved by the owner"): with her collection AND her Solved
     * puzzles list public, a guest and strangers still learn nothing of her solves - she is private to them - while
     * the friend gets them (her main collection holds PUZZLE_1000_03, which she solved in a team).
     */
    public function testHerSolvesOnHerCollectionShowForTheFriendOnly(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE player SET puzzle_collection_visibility = 'public', solved_puzzles_visibility = 'public' WHERE id = :id",
            ['id' => self::OWNER],
        );
        $url = '/en/puzzle-collection/' . self::OWNER;

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $content = $this->get($browser, $url) . CollectionListAnswers::everything($browser, $url, [PuzzleFixture::PUZZLE_1000_03]);
            // The collection itself is public - only her solves are not
            self::assertStringContainsString(PuzzleFixture::PUZZLE_1000_03, $content, 'No canary: her collection is not shown.');
            self::assertStringNotContainsString('data-owner-solved', $content, $viewer ?? 'guest');
            self::assertStringNotContainsString('collection-owner-solved', $content, $viewer ?? 'guest');
            self::assertStringNotContainsString('ownerSolvedChip', $content, $viewer ?? 'guest');
            self::assertStringNotContainsString('"ownerSolved"', $content, $viewer ?? 'guest');
        }

        $browser->restart();
        TestingLogin::asPlayer($browser, self::FRIEND);
        $content = $this->get($browser, $url);
        self::assertStringContainsString('"ownerSolved":"', CollectionListAnswers::everything($browser, $url, [PuzzleFixture::PUZZLE_1000_03]), 'No canary: nor in the data of the list.');
        self::assertMatchesRegularExpression('/data-puzzle-id="' . PuzzleFixture::PUZZLE_1000_03 . '"[^>]*data-owner-solved="1"/s', $content, 'No canary: the friend does not get her solves.');
        self::assertStringContainsString('collection-owner-solved', $content);
    }

    public function testRemovingTheFriendHidesThePlayerAgain(): void
    {
        $browser = self::createClient();
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, $url));

        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM private_profile_viewer');

        self::assertStringNotContainsString(self::OWNER_NAME, $this->get($browser, $url));
        self::assertStringNotContainsString(self::OWNER_NAME, $this->get($browser, '/en/player-profile/' . self::OWNER));
        self::assertStringNotContainsString(self::OWNER_NAME, $this->get($browser, '/en/player-results/' . self::OWNER));
    }

    public function testTheListIsOneDirectional(): void
    {
        $browser = self::createClient();

        // The friend goes private too, without allowing anybody: the owner who allowed them gains nothing
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET is_private = true WHERE id = :id',
            ['id' => self::FRIEND],
        );

        TestingLogin::asPlayer($browser, self::OWNER);

        self::assertStringNotContainsString('Michael Johnson', $this->get($browser, '/en/player-profile/' . self::FRIEND));
        self::assertStringNotContainsString('Michael Johnson', $this->get($browser, '/en/player-results/' . self::FRIEND));
    }

    public function testABlockOutranksTheAllowList(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $url = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;

        // The owner blocks the friend (as an admin would impose it by SQL - no handler clean-up)
        $database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_random_uuid(), :owner, :friend, " . TestClock::SQL_NOW . ", 'admin')",
            ['owner' => self::OWNER, 'friend' => self::FRIEND],
        );

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringNotContainsString(self::OWNER_NAME, $this->get($browser, $url));
    }

    /**
     * A round's published official results (docs/features/competitions-management/official-results.md) list her by the
     * name the organiser recorded ("Gina Quick") - the official record - but nothing of her profile: no name of hers, no
     * link, no avatar, except for the friend.
     */
    public function testPublishedOfficialResultsLinkHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $url = '/en/events/results-cup/results/group-b';
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => OfficialResultsFixture::ROUND_GROUP_B],
        );

        $content = $this->get($browser, $url);
        self::assertStringContainsString('Gina Quick', $content, 'No canary: the official results do not list her.');
        self::assertStringNotContainsString($profileLink, $content, 'A guest is shown a private player.');
        self::assertStringNotContainsString(self::OWNER_NAME, $content, 'A guest is shown a private player.');
        self::assertStringContainsString('public', (string) $browser->getResponse()->headers->get('Cache-Control'), 'Guest pages stay shared-cacheable.');
        // Her official time is public under the organiser's name, so the others are counted from it - without a trace of her id
        $list = $browser->getCrawler()->filter('[data-official-results]');
        self::assertSame(['', '', '10:00', '10:00', '18:20', '8:20'], $list->filter('tbody .times-gap')->each(static fn (Crawler $gap): string => $gap->text()));
        self::assertStringNotContainsString(self::OWNER, $list->html(), 'The list carries the id of a private player.');

        foreach (self::STRANGERS as $who => $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            $content = $this->get($browser, $url);
            self::assertStringNotContainsString(self::OWNER, $browser->getCrawler()->filter('[data-official-results]')->html(), "The list carries the id of a private player ({$who}).");
            self::assertStringContainsString('Gina Quick', $content);
            self::assertStringNotContainsString($profileLink, $content, "A signed-in stranger ({$who}) is shown a private player.");
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "A signed-in stranger ({$who}) is shown a private player.");
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString($profileLink, $this->get($browser, $url), 'The allowed friend does not see her profile here - the page is no canary.');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * One division of a round's published official results (`?division=`, shared-puzzles-and-divisions.md D5): her row
     * there names her by the organiser's name only, like the whole round - except for the friend.
     */
    public function testOneDivisionOfPublishedOfficialResultsLinksHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $url = '/en/events/results-cup/results/group-b?division=J';
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';
        $database->executeStatement(
            'UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => OfficialResultsFixture::ROUND_GROUP_B],
        );
        $division = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO competition_division (id, competition_id, name, short_name, position, created_at) VALUES (:id, :competition, 'Junior U16', 'J', 0, " . TestClock::SQL_NOW . ')',
            ['id' => $division, 'competition' => OfficialResultsFixture::COMPETITION_RESULTS_CUP],
        );
        $database->executeStatement(
            'INSERT INTO competition_round_division (id, round_id, division_id) VALUES (:id, :round, :division)',
            ['id' => Uuid::uuid7()->toString(), 'round' => OfficialResultsFixture::ROUND_GROUP_B, 'division' => $division],
        );
        $database->executeStatement(
            'UPDATE competition_participant_round SET division_id = :division WHERE id = :entry',
            ['division' => $division, 'entry' => OfficialResultsFixture::ENTRY_B_GINA],
        );

        $content = $this->get($browser, $url);
        self::assertStringContainsString('Gina Quick', $content, 'No canary: the division does not list her.');
        self::assertStringNotContainsString('Hugo Slow', $content, 'No canary: the page is not filtered to the division.');
        self::assertStringNotContainsString($profileLink, $content, 'A guest is shown a private player.');
        self::assertStringNotContainsString(self::OWNER_NAME, $content, 'A guest is shown a private player.');

        foreach (self::STRANGERS as $who => $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            $content = $this->get($browser, $url);
            self::assertStringContainsString('Gina Quick', $content);
            self::assertStringNotContainsString($profileLink, $content, "A signed-in stranger ({$who}) is shown a private player.");
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "A signed-in stranger ({$who}) is shown a private player.");
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString($profileLink, $this->get($browser, $url), 'The allowed friend does not see her profile here - the page is no canary.');
    }

    /**
     * The public standings (competition toolkit A7): her row names her by the organiser's name only ("Gina Quick") - no
     * profile name, link, #code or id - except for the friend, and the same in a pair's row (Edge Hunters).
     */
    public function testAPublicStandingLinksHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id IN (:b, :pairs)', ['b' => OfficialResultsFixture::ROUND_GROUP_B, 'pairs' => OfficialResultsFixture::ROUND_PAIRS]);
        PublishedStanding::insert($database, $cup, 'overall-solo', 'Overall solo', 'solo', [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B]);
        PublishedStanding::insert($database, $cup, 'overall-pairs', 'Overall pairs', 'duo', [OfficialResultsFixture::ROUND_PAIRS]);
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';
        $pages = ['/en/events/results-cup/standings/overall-solo', '/en/events/results-cup/standings/overall-pairs'];

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($pages as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString('Gina Quick', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString($profileLink, $content, 'A stranger is shown a private player: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
                self::assertStringNotContainsString(self::OWNER, $content, $url);
                self::assertStringNotContainsString('PLAYER2', $content, $url);
            }
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        foreach ($pages as $url) {
            self::assertStringContainsString($profileLink, $this->get($browser, $url), 'The allowed friend does not see her profile here - the page is no canary: ' . $url);
        }
    }

    /**
     * The final classification across the bracket (`stages`, competition toolkit v2 S5): among the qualified for the
     * final she keeps the organiser's name only ("Gina Quick") for guests and strangers - page, fragment and JSON - and
     * her profile for the friend on the page.
     */
    public function testAStagesStandingLinksHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_GROUP_B]);
        DeclaredAdvancementStep::insert($database, $cup, [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B], [OfficialResultsFixture::ROUND_FINAL], qualifyCount: 2);
        $standingId = PublishedStanding::insert($database, $cup, 'classification', 'Classification', 'solo', [], mode: 'stages');
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';
        $page = '/en/events/results-cup/standings/classification';
        $urls = [$page, '/en/standing-table/' . $standingId, '/api/competition-standings/' . $standingId];

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($urls as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString('Gina Quick', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString($profileLink, $content, 'A stranger is shown a private player: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
                self::assertStringNotContainsString(self::OWNER, $content, $url);
            }
        }

        $browser->restart();
        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString($profileLink, $this->get($browser, $page), 'The allowed friend does not see her profile here - the page is no canary.');
    }

    /**
     * The table fragment of the public standing page (`public_standing_table`, competition toolkit v2 S4): like the page -
     * her organiser's name only for guests and strangers, her profile for the allowed friend. The friend asking first must
     * not leave his view in the guests' cached render.
     */
    public function testTheStandingTableFragmentLinksHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        // The guests' render is cached per generation: one kernel and a pool a reset does not empty, as on production
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('s4_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/standing-table-canary')));
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id IN (:b, :pairs)', ['b' => OfficialResultsFixture::ROUND_GROUP_B, 'pairs' => OfficialResultsFixture::ROUND_PAIRS]);
        $fragments = [
            '/en/standing-table/' . PublishedStanding::insert($database, $cup, 'overall-solo', 'Overall solo', 'solo', [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B]),
            '/en/standing-table/' . PublishedStanding::insert($database, $cup, 'overall-pairs', 'Overall pairs', 'duo', [OfficialResultsFixture::ROUND_PAIRS]),
        ];
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';

        TestingLogin::asPlayer($browser, self::FRIEND);
        foreach ($fragments as $url) {
            self::assertStringContainsString($profileLink, $this->get($browser, $url), 'The allowed friend does not see her profile here - the fragment is no canary: ' . $url);
        }

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($fragments as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString('Gina Quick', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString($profileLink, $content, 'A stranger or guest is shown a private player: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
                self::assertStringNotContainsString(self::OWNER, $content, $url);
                self::assertStringNotContainsString('PLAYER2', $content, $url);
            }
        }
    }

    /**
     * "Puzzles this season" (league-division-puzzles): the fastest teams under a puzzle are the league's team names - her
     * name, profile and id are never there, for strangers, guests and the allowed friend alike. Relaxed's nights get a
     * puzzle so Tea & Tiles (her team) has times on it.
     */
    public function testTheLeaguesFastestTeamsNeverNameHer(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lg_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-canary')));
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts) SELECT DISTINCT ON (round_id) gen_uuid_v7(), round_id, :puzzle, false FROM league_week_round WHERE league_division_id = :division',
            ['puzzle' => PuzzleFixture::PUZZLE_500_01, 'division' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        );

        foreach ([self::FRIEND, null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
                $crawler = $browser->request('GET', $url);
                self::assertResponseIsSuccessful();
                $block = $crawler->filter('[data-league-table]')->eq(1)->filter('[data-league-puzzles]');
                self::assertCount(1, $block, 'No canary: Relaxed shows no puzzle - ' . $url);
                $html = $block->outerHtml();
                self::assertStringContainsString('Tea &amp; Tiles', $html, 'No canary: her team has no fastest time - ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $html, $url);
                self::assertStringNotContainsString(self::OWNER, $html, $url);
                self::assertStringNotContainsString('Ivy Brook', $html, 'The fastest teams name people: ' . $url);
            }
        }
    }

    /**
     * "Managed by" of a league's organiser pages (GetLeagueHomeTeams): a co-organiser is named to whom she allowed and to
     * herself - anybody could add a private player by her code just to read her name.
     */
    public function testWhoManagesALeagueNamesHerForTheFriendAndHerselfOnly(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);

        foreach ([self::OWNER, self::FRIEND] as $playerId) {
            $connection->insert('competition_series_maintainer', ['competition_series_id' => LeagueFixture::SERIES_BROOKFIELD, 'player_id' => $playerId]);
        }

        $named = [self::FRIEND => true, self::OWNER => true, PlayerFixture::PLAYER_WITH_STRIPE => false];
        $this->assertWhoManagesTheLeague($browser, $named);

        // One of the league's own managers (docs/features/leagues/managers.md) - and read by another one
        $connection->executeStatement('DELETE FROM competition_series_maintainer WHERE player_id = :id', ['id' => self::OWNER]);

        foreach ([self::OWNER, PlayerFixture::PLAYER_REGULAR] as $playerId) {
            $connection->insert('league_manager', ['id' => Uuid::uuid7()->toString(), 'league_id' => LeagueFixture::LEAGUE_PAIRS, 'player_id' => $playerId, 'added_at' => '2026-01-01 10:00:00']);
        }

        $this->assertWhoManagesTheLeague($browser, [...$named, PlayerFixture::PLAYER_REGULAR => false]);
    }

    /**
     * @param array<string, bool> $viewers player id => sees her name
     */
    private function assertWhoManagesTheLeague(KernelBrowser $browser, array $viewers): void
    {
        foreach ($viewers as $viewer => $named) {
            TestingLogin::asPlayer($browser, $viewer);

            foreach (['', '/settings'] as $path) {
                $text = $browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS . $path)->filter($path === '' ? '[data-league-managed-by-line]' : '#managed-by')->text();
                self::assertSame($named, str_contains($text, self::OWNER_NAME), $viewer . $path);
                self::assertStringContainsString($named ? self::OWNER_NAME : '#PLAYER2', $text);
            }
        }
    }

    /**
     * The public league page and its table fragment (leagues PUB): her team's people - the organiser's name for guests
     * and strangers, her profile for the allowed friend only. The friend asking first must not leave his view in the
     * guests' cached render. LeagueFixture: her participant in Tea & Tiles is "Ivy Brook".
     */
    public function testThePublicLeagueLinksHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        // The guests' render is cached per generation: one kernel and a pool a reset does not empty, as on production
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lg_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-canary')));
        $urls = ['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS];
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';

        TestingLogin::asPlayer($browser, self::FRIEND);
        foreach ($urls as $url) {
            $content = $this->get($browser, $url);
            self::assertStringContainsString($profileLink, $content, 'The allowed friend does not see her profile here - no canary: ' . $url);
            self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $content, 'Her name opens no card for the friend: ' . $url);
        }

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($urls as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString('Ivy Brook', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString($profileLink, $content, 'A stranger or guest is shown a private player: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
                self::assertStringNotContainsString(self::OWNER, $content, $url);
            }
        }
    }

    /**
     * The parts of a league (side-tables.md, `?table=`) and one date of everybody (`?round=`): the same rule, and the
     * friend's view never reaches the guests' cached render.
     */
    public function testThePartsOfALeagueLinkHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lg_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-canary')));
        LeagueReaderPartsTest::sidesByVenue(self::getContainer()->get(Connection::class));
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';

        foreach ([self::FRIEND, null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach (['?table=north', '?table=everybody', '?table=everybody&round=1'] as $query) {
                foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
                    $content = $this->get($browser, $url . $query);

                    if ($viewer === self::FRIEND) {
                        self::assertStringContainsString($profileLink, $content, 'No canary: ' . $url . $query);
                        self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $content, $url . $query);
                        continue;
                    }

                    self::assertStringContainsString('Ivy Brook', $content, 'No canary: ' . $url . $query);
                    self::assertStringNotContainsString(self::OWNER, $content, $url . $query);
                    self::assertStringNotContainsString(self::OWNER_NAME, $content, $url . $query);
                }
            }
        }
    }

    /**
     * "Your puzzle" of the league's plan (leagues/puzzle-plan.md "Who sees the plan"), for a teammate of hers: the team, no
     * people - neither her name nor her profile, to a stranger or a friend.
     */
    public function testYourPuzzleOfALeagueNamesNoTeammate(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);

        foreach (LeagueFixture::yourPuzzle(LeagueFixture::VENUE_A, LeagueFixture::ENTRANT_TEA_AND_TILES, self::FRIEND) as $statement) {
            $database->executeStatement($statement);
        }

        foreach ([self::FRIEND, array_values(self::STRANGERS)[0]] as $teammate) {
            $database->executeStatement("UPDATE competition_participant SET player_id = :player WHERE name = 'Robin Vale'", ['player' => $teammate]);
            $browser->restart();
            TestingLogin::asPlayer($browser, $teammate);
            $block = $browser->request('GET', '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG)->filter('[data-league-your-puzzle]');
            self::assertStringContainsString('Tea & Tiles', $block->text(), 'No canary: the block is not there.');

            foreach (['Ivy Brook', 'Robin Vale', self::OWNER_NAME, self::OWNER, 'player-profile'] as $hers) {
                self::assertStringNotContainsString($hers, $block->outerHtml());
            }
        }
    }

    /**
     * "Confirm" beside a player who only picked the name (leagues/puzzle-plan.md "Confirming a picked name"), on the plan's
     * page and the teams page: she is the event's name ("Ivy Brook") to an organiser she has not allowed.
     */
    public function testConfirmingAPickedNameNamesNoPrivateProfile(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE league SET plan_visibility = 'before_night' WHERE id = :league", ['league' => LeagueFixture::LEAGUE_PAIRS]);
        $database->executeStatement("INSERT INTO league_puzzle_set_item (id, league_id, puzzle_id, copies, position) SELECT gen_uuid_v7(), :league, id, 1, 1 FROM puzzle LIMIT 1", ['league' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertGreaterThan(0, $database->executeStatement("UPDATE competition_participant SET connected_via = 'claim' WHERE name = 'Ivy Brook' AND player_id = :owner", ['owner' => self::OWNER]));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (['/puzzle-plan' => '[data-league-name-to-confirm]', '/teams' => 'li:has([data-league-confirm-player])'] as $page => $row) {
            $url = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS . $page;
            $hers = fn (): string => implode('', array_filter($browser->request('GET', $url)->filter($row)->each(static fn (Crawler $item): string => $item->outerHtml()), static fn (string $item): bool => str_contains($item, 'Ivy Brook')));
            $html = $hers();
            self::assertStringContainsString('You cannot see whose profile this is.', $html, $url);

            foreach ([self::OWNER_NAME, self::OWNER, 'PLAYER2', 'player-profile', 'data-player-card'] as $sign) {
                self::assertStringNotContainsString($sign, $html, $url);
            }

            $database->insert('private_profile_viewer', ['id' => Uuid::uuid7()->toString(), 'owner_id' => self::OWNER, 'viewer_id' => PlayerFixture::PLAYER_WITH_STRIPE, 'added_at' => '2026-10-01 00:00:00']);
            $named = $hers();
            self::assertStringContainsString(self::OWNER_NAME, $named, 'No canary: an allowed organiser reads her name: ' . $url);
            // Nobody confirmed the picked name yet, so it opens no card
            self::assertStringNotContainsString('data-player-card', $named, $url);
            $database->executeStatement('DELETE FROM private_profile_viewer WHERE viewer_id = :viewer', ['viewer' => PlayerFixture::PLAYER_WITH_STRIPE]);
        }
    }

    /**
     * The librarians of an organization's collection (organization-collections.md O23), read by its team: her name and her
     * card for the member of the team she allows. Anybody else on the team reads her #code and can take her off the list -
     * her id is nowhere in it.
     */
    public function testALibrariansCardIsForTheFriendOnTheTeamOnly(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->update('collection', ['organization_id' => OrganizationFixture::ORGANIZATION_RIVERBEND], ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
        $entryId = Uuid::uuid7()->toString();
        $database->insert('collection_librarian', ['id' => $entryId, 'collection_id' => CollectionFixture::COLLECTION_STRIPE_TREFL, 'player_id' => self::OWNER, 'added_at' => TestClock::sqlParameter()]);
        $url = '/en/collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL . '/organization';
        $librarians = static fn (string $html): string => (new Crawler($html))->filter('[data-testid="organization-collection-librarians"]')->html();

        TestingLogin::asPlayer($browser, self::FRIEND);
        $list = $librarians($this->get($browser, $url));
        self::assertStringContainsString(self::OWNER_NAME, $list, 'The allowed friend does not see her name - no canary.');
        self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $list);

        // Created the organization, so on its team - and never allowed by her
        TestingLogin::asPlayer($browser, self::STRANGERS['member']);
        $list = $librarians($this->get($browser, $url));
        self::assertStringContainsString('/librarians/' . $entryId . '/remove', $list, 'Her row is not on the list - no canary.');
        self::assertStringNotContainsString(self::OWNER, $list, 'A masked row carries her id.');
        self::assertStringNotContainsString('data-player-card', $list);
        self::assertStringNotContainsString(self::OWNER_NAME, $list);
    }

    /**
     * A team's people from day one (leagues UI2): her participant on a team that has played nothing yet is the
     * organiser's name ("Hidden Hal") - her profile linked for the allowed friend only, never her profile name, id or
     * #code for anybody else, on the page, fragment, JSON and embed.
     */
    public function testATeamsPeopleLinkHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lg_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-canary')));
        $database = self::getContainer()->get(Connection::class);
        /** @var string $code */
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        $database->executeStatement(
            "INSERT INTO league_entrant (id, name, source, created_at, league_id, division_id) VALUES ('018d0060-0000-0000-0000-000000009901', 'Fresh Starters', 'manual', " . TestClock::SQL_NOW . ', :league, :division)',
            ['league' => LeagueFixture::LEAGUE_PAIRS, 'division' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        );
        LeagueFixture::addRosterPerson($database, '018d0060-0000-0000-0000-000000009912', LeagueFixture::VENUE_A, 'Hidden Hal', '018d0060-0000-0000-0000-000000009901', playerId: self::OWNER);
        $people = static fn (Crawler $crawler): Crawler => $crawler->filter('[data-league-row]')->reduce(static fn (Crawler $row): bool => $row->filter('[data-league-team]')->text() === 'Fresh Starters')->filter('[data-league-people]');
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';
        $urls = ['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS];

        TestingLogin::asPlayer($browser, self::FRIEND);
        foreach ($urls as $url) {
            $team = $people($browser->request('GET', $url))->html();
            self::assertStringContainsString($profileLink, $team, 'The allowed friend does not see her profile on the team - no canary: ' . $url);
            self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $team, $url);
        }

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($urls as $url) {
                $team = $people($browser->request('GET', $url))->html();
                self::assertStringContainsString('Hidden Hal', $team, 'No canary: ' . $url);
                self::assertStringNotContainsString($profileLink, $team, 'A stranger or guest is shown a private player on a team: ' . $url);
                // Nor her id among the ids a row carries for "Find my row" (league/_tables.html.twig)
                self::assertStringNotContainsString(self::OWNER, (string) $browser->getResponse()->getContent(), 'A masked row carries her id: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, (string) $browser->getResponse()->getContent(), $url);
            }
        }

        foreach ([null, self::FRIEND] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach (['/api/leagues/' . LeagueFixture::LEAGUE_PAIRS, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString('Hidden Hal', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
                self::assertStringNotContainsString(self::OWNER, $content, $url);
                self::assertStringNotContainsString('"' . $code . '"', $content, $url);
                self::assertStringNotContainsString('Hidden Hal</a>', $content, 'her name is a profile link: ' . $url);
            }
        }
    }

    /**
     * The overall table across the divisions (moving-divisions.md Part 3) on the page, the fragment, the JSON and the
     * embed: her team's row is there with its people as in its division's table - never her name, id or profile code,
     * to a guest or a stranger.
     */
    public function testTheOverallTableNeverNamesHer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE league SET rules = jsonb_set(rules, '{overall}', '{\"key\": \"all_results\", \"params\": {}}') WHERE id = '" . LeagueFixture::LEAGUE_PAIRS . "'");
        /** @var string $code */
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);

        foreach ([null, self::STRANGERS['member']] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
                $this->get($browser, $url);
                $overall = $browser->getCrawler()->filter('[data-league-overall]');
                self::assertStringContainsString('Ivy Brook', $overall->html(), 'No canary: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $overall->html(), $url);
                self::assertStringNotContainsString(self::OWNER, $overall->html(), $url);
            }

            $content = $this->get($browser, '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS);
            self::assertStringContainsString('"overall"', $content, 'No canary: the JSON has no overall table.');
            self::assertStringNotContainsString(self::OWNER_NAME, $content);
            self::assertStringNotContainsString('"' . $code . '"', $content);
        }
    }

    /**
     * The block of who has no place in a final table ("Not ranked: fewer than 4 weeks played"): her team is in it, with
     * its people as in a row - never her name, id or profile code.
     */
    public function testTheNotRankedBlockOfAFinalLeagueNeverNamesHer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        // A final season (the week not published yet does not count) whose overall table asks for all four weeks - the team missed one
        foreach (['DELETE FROM competition_participant_round WHERE team_id IN (SELECT id FROM competition_team WHERE round_id = :round AND id <> :walkIn)', 'DELETE FROM competition_team WHERE round_id = :round AND id <> :walkIn'] as $statement) {
            $database->executeStatement($statement, ['round' => LeagueFixture::round('a', 'relaxed', 1), 'walkIn' => LeagueFixture::TEAM_A_WALK_IN_1]);
        }
        $database->executeStatement('UPDATE league_week SET counts = false WHERE league_id = :league AND position > 4', ['league' => LeagueFixture::LEAGUE_PAIRS]);
        $database->executeStatement("UPDATE league SET rules = jsonb_set(rules, '{overall}', '{\"key\": \"all_results\", \"params\": {\"minWeeks\": 4}}') WHERE id = :league", ['league' => LeagueFixture::LEAGUE_PAIRS]);
        /** @var string $code */
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);

        foreach ([null, self::STRANGERS['member']] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
                $content = $this->get($browser, $url);
                $block = $browser->getCrawler()->filter('[data-league-overall] [data-league-unplaced]');
                self::assertStringContainsString('Ivy Brook', $block->text(), 'No canary: ' . $url);

                foreach ([self::OWNER_NAME, self::OWNER, '"' . $code . '"'] as $hers) {
                    self::assertStringNotContainsString($hers, $content, $url);
                }
            }
        }
    }

    /**
     * The public league JSON and the embeddable league (leagues PUB): the guest view, the same for everybody - her
     * organiser's name only, no profile name, #code or id, for the allowed friend too.
     */
    public function testThePublicLeagueJsonAndEmbedNeverNameHer(): void
    {
        $browser = self::createClient();
        /** @var string $code */
        $code = self::getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);

        foreach ([null, self::FRIEND] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach (['/api/leagues/' . LeagueFixture::LEAGUE_PAIRS, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString('Ivy Brook', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
                self::assertStringNotContainsString(self::OWNER, $content, $url);
                self::assertStringNotContainsString('"' . $code . '"', $content, $url);
                self::assertStringNotContainsString('Ivy Brook</a>', $content, 'her name is a profile link: ' . $url);
            }
        }
    }

    /**
     * API v1 `leagues/{id}` (package API), like the rest of v1: the token's player is the viewer - a stranger's token
     * gets her organiser's name only (no profile name, #code or id), the allowed friend's token her profile code.
     */
    public function testApiV1LeagueShowsHerProfileToTheFriendOnly(): void
    {
        $browser = self::createClient();
        /** @var string $code */
        $code = self::getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        $uri = '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS;

        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, self::FRIEND));
        self::assertStringContainsStringIgnoringCase('"player_code":"' . $code . '"', $this->get($browser, $uri), 'The allowed friend does not get her code - no canary.');

        foreach (self::STRANGERS as $stranger) {
            $browser->restart();
            PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, $stranger));
            $content = $this->get($browser, $uri);
            self::assertStringContainsString('Ivy Brook', $content, 'No canary');
            self::assertStringNotContainsString(self::OWNER_NAME, $content);
            self::assertStringNotContainsString(self::OWNER, $content);
            self::assertStringNotContainsStringIgnoringCase('"' . $code . '"', $content, 'A stranger\'s token is given a private player\'s code.');
        }
    }

    /**
     * The public standing JSON (`public_standing_state`, competition toolkit v2 S1): the guest snapshot, the same for
     * everybody - her organiser's name only ("Gina Quick"), no profile name, #code or id, for the allowed friend too (no
     * viewer: one shared answer must never depend on whose allow list the computing request carried).
     */
    public function testThePublicStandingJsonNeverNamesHer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id IN (:b, :pairs)', ['b' => OfficialResultsFixture::ROUND_GROUP_B, 'pairs' => OfficialResultsFixture::ROUND_PAIRS]);
        $urls = [
            '/api/competition-standings/' . PublishedStanding::insert($database, $cup, 'overall-solo', 'Overall solo', 'solo', [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B]),
            '/api/competition-standings/' . PublishedStanding::insert($database, $cup, 'overall-pairs', 'Overall pairs', 'duo', [OfficialResultsFixture::ROUND_PAIRS]),
        ];
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);

        foreach ([null, self::FRIEND, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($urls as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString('Gina Quick', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
                self::assertStringNotContainsString(self::OWNER, $content, $url);
                self::assertStringNotContainsStringIgnoringCase('"' . $code . '"', $content, $url);
            }
        }
    }

    /**
     * The embeddable standing (`standing_embed`, real events L3): one shared answer with no viewer - her organiser's name
     * only ("Gina Quick"), no profile name, link, #code or id, for the allowed friend too (the stateless firewall has no
     * signed-in user, and a third-party frame carries no MSP cookie).
     */
    public function testTheStandingEmbedNeverNamesHer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id IN (:b, :pairs)', ['b' => OfficialResultsFixture::ROUND_GROUP_B, 'pairs' => OfficialResultsFixture::ROUND_PAIRS]);
        $urls = [
            '/embed/standing/' . PublishedStanding::insert($database, $cup, 'overall-solo', 'Overall solo', 'solo', [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B]),
            '/embed/standing/' . PublishedStanding::insert($database, $cup, 'overall-pairs', 'Overall pairs', 'duo', [OfficialResultsFixture::ROUND_PAIRS]),
        ];
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';

        foreach ([null, self::FRIEND, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($urls as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString('Gina Quick', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString($profileLink, $content, 'The embed shows a private player: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
                self::assertStringNotContainsString(self::OWNER, $content, $url);
                self::assertStringNotContainsString('PLAYER2', $content, $url);
            }
        }
    }

    /**
     * The public bracket (competition toolkit A9): her qualified row in Group B and in the pairs round (Edge Hunters)
     * names her by the organiser's name only ("Gina Quick") - no profile name, link, #code or id - except for the friend.
     */
    public function testTheBracketLinksHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id IN (:b, :pairs)', ['b' => OfficialResultsFixture::ROUND_GROUP_B, 'pairs' => OfficialResultsFixture::ROUND_PAIRS]);
        DeclaredAdvancementStep::insert($database, $cup, [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B], [OfficialResultsFixture::ROUND_FINAL], qualifyCount: 2);
        DeclaredAdvancementStep::insert($database, $cup, [OfficialResultsFixture::ROUND_PAIRS], [OfficialResultsFixture::ROUND_PAIRS_FINAL]);
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';
        $url = '/en/events/results-cup/bracket';

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $content = $this->get($browser, $url);
            self::assertStringContainsString('Gina Quick', $content, 'No canary: the bracket does not list her');
            self::assertStringContainsString('Edge Hunters', $content, 'No canary: the bracket does not list her pair');
            self::assertStringNotContainsString($profileLink, $content, 'A stranger is shown a private player');
            self::assertStringNotContainsString(self::OWNER_NAME, $content);
            self::assertStringNotContainsString(self::OWNER, $content);
            self::assertStringNotContainsString('PLAYER2', $content);
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString($profileLink, $this->get($browser, $url), 'The allowed friend does not see her profile here - the page is no canary');
    }

    /**
     * The public competitor pages (competition toolkit B4): her person page and the table she sits at name her by the
     * organiser's name only ("Gina Quick") - no profile name, link, #code or id - except for the friend; the state JSON
     * never carries a player id or code at all.
     */
    public function testHerCompetitorPageLinksHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition SET competitor_pages = true WHERE id = :id', ['id' => $cup]);
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';
        $pages = ['/en/competitor/' . $cup . '/p/' . OfficialResultsFixture::PARTICIPANT_GINA, '/en/competitor/' . $cup . '/t/1'];
        $state = '/competitor-state/' . $cup . '/p/' . OfficialResultsFixture::PARTICIPANT_GINA;

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ([...$pages, $state] as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString('Gina Quick', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString($profileLink, $content, 'A stranger is shown a private player: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
                self::assertStringNotContainsString(self::OWNER, $content, $url);
                self::assertStringNotContainsString('#PLAYER2', $content, $url);
            }
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        foreach ($pages as $url) {
            self::assertStringContainsString($profileLink, $this->get($browser, $url), 'The allowed friend does not see her profile here - the page is no canary: ' . $url);
        }
        self::assertStringContainsString('#PLAYER2', $this->get($browser, $pages[0]), 'her code, for the friend');
        self::assertStringNotContainsString(self::OWNER, $this->get($browser, $state), 'the JSON names people only');
    }

    /**
     * The public competitor list (competition toolkit v2): she is the organiser's name ("Gina Quick") - no profile
     * name, #code, id or avatar - except for the friend, who sees her #code (and finds her by it).
     */
    public function testTheCompetitorListShowsHerCodeToTheFriendOnly(): void
    {
        $browser = self::createClient();
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition SET competitor_pages = true WHERE id = :id', ['id' => $cup]);
        $url = '/en/competitor/' . $cup;

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $content = $this->get($browser, $url);
            self::assertStringContainsString('Gina Quick', $content, 'No canary: the list does not show her');
            self::assertStringContainsString('Edge Hunters', $content, 'No canary: the list does not show her pair');
            self::assertStringNotContainsString(self::OWNER_NAME, $content, 'A stranger is shown a private player');
            self::assertStringNotContainsString(self::OWNER, $content);
            self::assertStringNotContainsString('player2', strtolower($content));
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        $content = $this->get($browser, $url);
        self::assertStringContainsString('#PLAYER2', $content, 'The allowed friend does not see her code here - the list is no canary');
        self::assertStringContainsString('gina quick #player2', $content, 'the friend finds her by it');
        self::assertStringNotContainsString(self::OWNER, $content, 'the list links competitor pages, never a profile');
    }

    /**
     * The same on a `pick` round's page (competition toolkit A5): her row with its chosen puzzles names her by the
     * organiser's name only (OfficialEntrantsView), except for the friend.
     */
    public function testAPickRoundsPublishedOfficialResultsLinkHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $url = '/en/events/results-cup/results/group-b';
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';
        $database = self::getContainer()->get(Connection::class);
        $roundPuzzleId = $database->fetchOne('SELECT id FROM competition_round_puzzle WHERE round_id = :round', ['round' => OfficialResultsFixture::ROUND_GROUP_B]);
        $database->executeStatement(
            "UPDATE competition_round SET puzzle_format = 'pick', puzzles_to_solve = 1, results_published_at = " . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => OfficialResultsFixture::ROUND_GROUP_B],
        );
        $database->executeStatement(
            'UPDATE competition_participant_round SET result_puzzles = :puzzles WHERE round_id = :round',
            ['puzzles' => json_encode([['roundPuzzleId' => $roundPuzzleId, 'done' => true]], JSON_THROW_ON_ERROR), 'round' => OfficialResultsFixture::ROUND_GROUP_B],
        );

        $content = $this->get($browser, $url);
        self::assertStringContainsString('Gina Quick', $content, 'No canary: the official results do not list her.');
        self::assertStringContainsString('data-official-entry-puzzles', $content, 'No canary: the rows show no chosen puzzles.');
        self::assertStringNotContainsString($profileLink, $content, 'A guest is shown a private player.');
        self::assertStringNotContainsString(self::OWNER_NAME, $content, 'A guest is shown a private player.');

        foreach (self::STRANGERS as $who => $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            $content = $this->get($browser, $url);
            self::assertStringNotContainsString($profileLink, $content, "A signed-in stranger ({$who}) is shown a private player.");
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "A signed-in stranger ({$who}) is shown a private player.");
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString($profileLink, $this->get($browser, $url), 'The allowed friend does not see her profile here - the page is no canary.');
    }

    /**
     * A challenge's ranking of a back-to-back block (real events W4, `?challenge=`): her row names her by the
     * organiser's name only (OfficialEntrantsView), except for the friend.
     */
    public function testAChallengeRankingLinksHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $url = '/en/events/results-cup/results/group-b?challenge=2';
        $profileLink = 'href="/en/player-profile/' . self::OWNER . '"';
        SolveAllBlockSetup::seed(self::getContainer()->get(Connection::class));

        $content = $this->get($browser, $url);
        self::assertStringContainsString('Gina Quick', $content, 'No canary: the challenge ranking does not list her.');
        self::assertStringContainsString('data-official-challenge="2"', $content, 'No canary: no challenge ranking.');
        self::assertStringNotContainsString($profileLink, $content, 'A guest is shown a private player.');
        self::assertStringNotContainsString(self::OWNER_NAME, $content, 'A guest is shown a private player.');

        foreach (self::STRANGERS as $who => $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            $content = $this->get($browser, $url);
            self::assertStringNotContainsString($profileLink, $content, "A signed-in stranger ({$who}) is shown a private player.");
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "A signed-in stranger ({$who}) is shown a private player.");
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString($profileLink, $this->get($browser, $url), 'The allowed friend does not see her profile here - the page is no canary.');
    }

    /**
     * A competition display (timer screen / stream overlay, toolkit D-displays-overlays.md §9.4) with live results of
     * Group B lists her by the organiser's name ("Gina Quick") and nothing of her profile - for everybody, the friend
     * included: a display has no viewer (an anonymous capability URL, the stateless firewall), so no allow list unmasks.
     */
    public function testACompetitionDisplayNeverNamesHer(): void
    {
        $browser = self::createClient();
        $token = 'DispPrivate11111111111';
        self::getContainer()->get(Connection::class)->insert('competition_display', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP,
            'kind' => 'screen',
            'name' => 'Hall',
            'token' => $token,
            'locale' => 'en',
            'design' => '{"schema": 1, "elements": [{"id": "board001", "type": "leaderboard", "hidden": false, "when": {"phases": ["idle"]}, "props": {"rows": 10, "source": "live"}}, {"id": "ticker01", "type": "ticker", "hidden": false, "when": {"phases": ["idle"]}, "props": {"rows": 10, "source": "live"}}]}',
            'created_at' => TestClock::FROZEN_NOW,
            'updated_at' => TestClock::FROZEN_NOW,
            'follow_mode' => 'pinned',
            'pinned_round_id' => OfficialResultsFixture::ROUND_GROUP_B,
            'uses_results' => true,
            'uses_live_results' => true,
        ], ['uses_results' => 'boolean', 'uses_live_results' => 'boolean']);
        // The state answer and the display page (toolkit D4), which carries the same state inline (as an HTML
        // attribute - read decoded, so an escaped name could not slip past)
        $urls = ['/display/' . $token . '/state', '/display/' . $token];
        $read = fn (string $url): string => html_entity_decode($this->get($browser, $url), ENT_QUOTES | ENT_HTML5);

        foreach ($urls as $url) {
            $content = $read($url);
            self::assertStringContainsString('Gina Quick', $content, "No canary: the display does not list her ({$url}).");
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "A guest is shown a private player ({$url}).");
            self::assertStringNotContainsString(self::OWNER, $content);
        }

        foreach ([...self::STRANGERS, 'friend' => self::FRIEND] as $who => $viewerId) {
            TestingLogin::asPlayer($browser, $viewerId);
            // The first request after loginUser() carries the test's token in the container - the second is a browser's
            $read($urls[0]);

            foreach ($urls as $url) {
                $content = $read($url);
                self::assertStringContainsString('Gina Quick', $content);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, "A display names a private player ({$who}, {$url}).");
                self::assertStringNotContainsString(self::OWNER, $content, "A display carries a private player's id ({$who}, {$url}).");
                self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
            }
        }
    }

    /**
     * The displays' standings element (competition toolkit v2 S2): a published standing with her Group B row shows her
     * by the organiser's name only - no profile name, id or #code, for everybody, the friend included (the guest
     * snapshot has no viewer, so no allow list unmasks).
     */
    public function testACompetitionDisplayStandingNeverNamesHer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :b', ['b' => OfficialResultsFixture::ROUND_GROUP_B]);
        PublishedStanding::insert($database, $cup, 'overall-solo', 'Overall solo', 'solo', [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B]);
        $token = 'DispPrivate22222222222';
        $database->insert('competition_display', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => $cup,
            'kind' => 'overlay',
            'name' => 'Stream',
            'token' => $token,
            'locale' => 'en',
            'design' => '{"schema": 1, "elements": [{"id": "stand001", "type": "standings", "hidden": false, "when": {"phases": ["idle"]}, "props": {"standingId": "auto", "rows": 30, "columns": ["rank", "flag", "name", "members", "total"]}}]}',
            'created_at' => TestClock::FROZEN_NOW,
            'updated_at' => TestClock::FROZEN_NOW,
            'follow_mode' => 'pinned',
            'pinned_round_id' => OfficialResultsFixture::ROUND_GROUP_B,
            'uses_results' => true,
            'uses_live_results' => false,
        ], ['uses_results' => 'boolean', 'uses_live_results' => 'boolean']);
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        $urls = ['/display/' . $token . '/state', '/display/' . $token];
        $read = fn (string $url): string => html_entity_decode($this->get($browser, $url), ENT_QUOTES | ENT_HTML5);

        foreach ([null, self::FRIEND, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
                $read($urls[0]);
            }

            foreach ($urls as $url) {
                $content = $read($url);
                self::assertStringContainsString('Gina Quick', $content, "No canary: the standing does not list her ({$url}).");
                self::assertStringNotContainsString(self::OWNER_NAME, $content, "A display standing names a private player ({$url}).");
                self::assertStringNotContainsString(self::OWNER, $content, $url);
                self::assertStringNotContainsStringIgnoringCase('"' . $code . '"', $content, $url);
            }
        }
    }

    /**
     * The displays' bracket element (competition toolkit v2 S6): Group B published, its box lists her (qualified) by the
     * organiser's name only - no profile name, id or #code, for everybody, the friend included (the guest view has no
     * viewer, so no allow list unmasks).
     */
    public function testACompetitionDisplayBracketNeverNamesHer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :b', ['b' => OfficialResultsFixture::ROUND_GROUP_B]);
        DeclaredAdvancementStep::insert($database, $cup, [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B], [OfficialResultsFixture::ROUND_FINAL], qualifyCount: 2);
        $token = 'DispPrivate33333333333';
        $database->insert('competition_display', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => $cup,
            'kind' => 'overlay',
            'name' => 'Stream',
            'token' => $token,
            'locale' => 'en',
            'design' => '{"schema": 1, "elements": [{"id": "brack001", "type": "bracket", "hidden": false, "when": {"phases": ["idle"]}, "props": {"category": "auto", "names": 8}}]}',
            'created_at' => TestClock::FROZEN_NOW,
            'updated_at' => TestClock::FROZEN_NOW,
            'follow_mode' => 'pinned',
            'pinned_round_id' => OfficialResultsFixture::ROUND_GROUP_B,
            'uses_results' => true,
            'uses_live_results' => false,
        ], ['uses_results' => 'boolean', 'uses_live_results' => 'boolean']);
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        $urls = ['/display/' . $token . '/state', '/display/' . $token];
        $read = fn (string $url): string => html_entity_decode($this->get($browser, $url), ENT_QUOTES | ENT_HTML5);

        foreach ([null, self::FRIEND, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
                $read($urls[0]);
            }

            foreach ($urls as $url) {
                $content = $read($url);
                self::assertStringContainsString('Gina Quick', $content, "No canary: the bracket does not list her ({$url}).");
                self::assertStringNotContainsString(self::OWNER_NAME, $content, "A display bracket names a private player ({$url}).");
                self::assertStringNotContainsString(self::OWNER, $content, $url);
                self::assertStringNotContainsStringIgnoringCase('"' . $code . '"', $content, $url);
            }
        }
    }

    /**
     * The analytics studio (docs/features/competitions-management/analytics-studio.md D3, R16): she is an entrant of
     * Group B ("Gina Quick") and the fastest solver of its puzzle - by the organiser's name, never analysable, and a
     * nameless record holder; nothing of her profile, her id or her history in any answer, for everybody, the friend
     * included (no viewer - no allow list unmasks).
     */
    public function testTheAnalyticsStudioNeverNamesHer(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count)
             VALUES (:id, :player, :puzzle, 1234, TIMESTAMP '2026-09-01 10:00:00', TIMESTAMP '2026-09-01 10:00:00', true, true, 'solo', 1)",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::OWNER, 'puzzle' => PuzzleFixture::PUZZLE_5000],
        );
        $base = '/analytics-studio/' . OfficialResultsFixture::ROUND_GROUP_B;
        $urls = [$base . '/state', $base . '/analytics', $base . '/entrant/' . OfficialResultsFixture::ENTRY_B_GINA, $base . '/predictions?entries=' . OfficialResultsFixture::ENTRY_B_GINA, $base . '/round-predictions'];

        foreach ([null, ...array_values(self::STRANGERS), self::FRIEND] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            $this->clearAnalyticsStudioCache();

            $state = $this->get($browser, $urls[0]);
            self::assertStringContainsString('Gina Quick', $state, 'No canary: the studio does not list her.');
            self::assertStringContainsString('"seconds":1234', $this->get($browser, $urls[1]), 'No canary: she is not among the record holders.');

            foreach ($urls as $url) {
                $content = $this->get($browser, $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, ($viewer ?? 'guest') . ' ' . $url);
                self::assertStringNotContainsString(self::OWNER, $content, ($viewer ?? 'guest') . ' ' . $url);
            }
        }
    }

    /**
     * The partner finder (docs/features/partner-finder.md D5): listing herself shows a private player's name, flag and
     * listing to every signed-in viewer - never to guests, and her numbers and profile link only to the friend.
     */
    public function testPartnerFinderShowsAPrivateListerWithoutNumbersOrLinkToStrangers(): void
    {
        $browser = self::createClient();
        $url = '/en/events/' . PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN_SLUG . '/partners';
        $profileLink = '/en/player-profile/' . self::OWNER;
        $connection = self::getContainer()->get(Connection::class);

        $connection->executeStatement(
            "INSERT INTO partner_listing (id, competition_id, player_id, group_size, looking_for, co_member_ids, strengths, custom_strengths, languages, created_at, updated_at)
             VALUES (:id, :competition, :player, 1, '[\"pair\"]', '[]', '[]', '[]', '[\"en\"]', " . TestClock::SQL_NOW . ", " . TestClock::SQL_NOW . ")",
            ['id' => Uuid::uuid7()->toString(), 'competition' => PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN, 'player' => self::OWNER],
        );
        $connection->executeStatement(
            "INSERT INTO community_player_stats (player_id, solved_total, pieces_total, solves7d, pieces7d, solves30d, solves_prev30d, solves_this_month, pieces_this_month, solves_last_month, pieces_last_month, best500_seconds, best1000_seconds, median500_seconds, monthly_solves, favorites_count, computed_at)
             VALUES (:player, 77, 0, 0, 0, 0, 0, 0, 0, 0, 0, 2345, NULL, 2345, '[]', 0, " . TestClock::SQL_NOW . ")",
            ['player' => self::OWNER],
        );
        $bestTime = 'data-median500="2345"';

        self::assertStringNotContainsString(self::OWNER_NAME, $this->get($browser, $url), 'A guest is shown a private player.');

        foreach (self::STRANGERS as $who => $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            $content = $this->get($browser, $url);
            self::assertStringContainsString(self::OWNER_NAME, $content, "Her listing shows her name ({$who}).");
            self::assertStringNotContainsString($profileLink, $content, "A signed-in stranger ({$who}) gets her profile link.");
            self::assertStringNotContainsString(self::HER_CARD, $content, "A signed-in stranger ({$who}) gets the address of her card.");
            self::assertStringNotContainsString($bestTime, $content, "A signed-in stranger ({$who}) sees her numbers.");
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        $content = $this->get($browser, $url);
        self::assertStringContainsString($profileLink, $content, 'The allowed friend does not see her profile link - the page is no canary.');
        self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $content);
        self::assertStringContainsString($bestTime, $content);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * The participant import's preview (participant-linking.md §7.3): a file naming her by #code links her, and the
     * organiser sees who that is only when on her allow list - otherwise "the profile #player2 from your file"
     */
    public function testTheImportPreviewNamesHerLinkedProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        // The uploaded file lives in this kernel's in-memory object storage
        $browser->disableReboot();

        $competitionId = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
        $connection = self::getContainer()->get(Connection::class);
        foreach ([self::STRANGERS['member'], self::FRIEND] as $organiser) {
            $connection->insert('competition_maintainer', ['competition_id' => $competitionId, 'player_id' => $organiser]);
        }

        $path = tempnam(sys_get_temp_dir(), 'participant_import_canary_');
        assert(is_string($path));
        file_put_contents($path, "Name,Code\nMystery Guest,#player2\n");
        $stashed = self::getContainer()->get(ParticipantImportStash::class)->keep(
            new UploadedFile($path, 'participants.csv', 'text/csv', null, true),
            $competitionId,
            self::FRIEND,
        );
        unlink($path);
        self::assertNotNull($stashed);
        $url = '/en/import-event-participants/' . $competitionId . '/' . $stashed->token;

        foreach (self::STRANGERS as $who => $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            $html = $this->get($browser, $url);
            self::assertStringNotContainsString(self::OWNER_NAME, $html, "An organiser who is a stranger ({$who}) is shown a private player.");
            self::assertStringContainsString('the profile #player2 from your file', $html);
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        $html = $this->get($browser, $url);
        self::assertStringContainsString(self::OWNER_NAME, $html, 'The allowed friend does not see the private player here - the page is no canary.');
        self::assertStringContainsString('#PLAYER2', $html);
    }

    /**
     * The documented exemption (participant-linking.md §3.3): her own link request shows her name and #code to the
     * event's organisers - she showed herself to them on purpose ("The organisers will see your name and #code"). Only
     * there: the snapshot is the request's, never her profile's, and the sheet's profile cells keep masking her.
     */
    public function testHerOwnLinkRequestShowsHerSnapshotToTheOrganiserOnly(): void
    {
        $browser = self::createClient();
        $competitionId = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
        $connection = self::getContainer()->get(Connection::class);
        $connection->insert('competition_maintainer', ['competition_id' => $competitionId, 'player_id' => self::STRANGERS['member']]);
        $participant = new CompetitionParticipant(
            id: Uuid::uuid7(),
            name: 'Listed Person',
            country: 'cz',
            competition: self::getContainer()->get(CompetitionRepository::class)->get($competitionId),
        );
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($participant);
        $entityManager->flush();
        $participantId = $participant->id->toString();
        $connection->executeStatement(
            "INSERT INTO participant_link_request (id, competition_id, participant_id, player_id, status, kind, player_name, player_code, releases_own_registration, created_at)
             VALUES (:id, :competition, :participant, :player, 'pending', 'claim', :name, 'player2', false, " . TestClock::SQL_NOW . ")",
            ['id' => Uuid::uuid7()->toString(), 'competition' => $competitionId, 'participant' => $participantId, 'player' => self::OWNER, 'name' => self::OWNER_NAME],
        );

        TestingLogin::asPlayer($browser, self::STRANGERS['member']);
        $browser->request('GET', '/en/participants-sheet-api/' . $competitionId . '/state');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::OWNER_NAME, (string) $browser->getResponse()->getContent());

        // Nobody who does not organise the event gets the sheet
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/participants-sheet-api/' . $competitionId . '/state');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * The participants sheet's link suggestions (participant-linking.md §7.2, D10): a person of the list called like her,
     * from her country - offered as a profile only to the organiser she lets see her (the event's creator, a member, and
     * the admin on its team are strangers to her).
     */
    public function testTheLinkSuggestionsOfferHerProfileToTheFriendOnly(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $seeded = $this->seedLinkSuggestions($connection);
        $connection->insert('competition_maintainer', ['competition_id' => $seeded['event'], 'player_id' => self::FRIEND]);
        $connection->insert('competition_maintainer', ['competition_id' => $seeded['event'], 'player_id' => PlayerFixture::PLAYER_ADMIN]);
        $connection->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source) VALUES (:id, :name, 'us', :event, 'imported')",
            ['id' => Uuid::uuid7()->toString(), 'name' => self::OWNER_NAME, 'event' => $seeded['event']],
        );
        $url = '/en/participants-sheet-api/' . $seeded['event'] . '/link-suggestions';

        foreach (self::STRANGERS as $who => $strangerId) {
            TestingLogin::asPlayer($browser, $strangerId);
            $json = $this->get($browser, $url);
            self::assertStringNotContainsString(self::OWNER, $json, "An organiser who is a stranger ({$who}) is offered a private player.");
            // The list itself is the organiser's - her name as they typed it stays
            self::assertStringContainsString('Ottilie Brandvold', $json);
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        $json = $this->get($browser, $url);
        self::assertStringContainsString(self::OWNER, $json, 'The allowed friend is not offered the private player - the endpoint is no canary.');
    }

    /**
     * Galleries G1 (docs/features/galleries.md §3.2, D5): her own photo wall goes out by link only after she confirmed
     * the warning - a link from before she turned private is Paused (the one 404 page, also for her friend) - and once
     * it is out it names her, never her profile: no player id on the page but inside the addresses of the photos and the
     * avatar she shared - stored as `players/<her id>/…` and `avatars/<her id>-…` (AddPuzzleSolvingTimeHandler,
     * EditProfileHandler), the accepted limit of §3.5 written in "As built (G1)"
     */
    public function testHerPhotoWallLinkOpensOnlyAfterSheConfirmedAndCarriesNoPlayerId(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $this->galleryPhotos($connection, PuzzleSolvingTimeFixture::TIME_37, 'jane', self::OWNER);
        $connection->executeStatement('UPDATE player SET avatar = :avatar WHERE id = :id', ['avatar' => 'avatars/' . self::OWNER . '-1.jpg', 'id' => self::OWNER]);

        // Shared while public, then private: Paused
        $connection->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::OWNER]);
        $bus->dispatch(new \SpeedPuzzling\Web\Message\SharePhotoWall(self::OWNER));
        $connection->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);
        $token = $connection->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => self::OWNER]);
        self::assertIsString($token);

        foreach ([null, self::FRIEND, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            $browser->request('GET', '/en/gallery/' . $token);
            self::assertResponseStatusCodeSame(404, 'A Paused link opens for nobody but her');
            self::assertStringNotContainsString(self::OWNER_NAME, (string) $browser->getResponse()->getContent());
        }

        self::getContainer()->get('doctrine')->getManager()->clear();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\SharePhotoWall(self::OWNER, privateOwnerConfirmed: true));

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            $content = $this->get($browser, '/en/gallery/' . $token);
            self::assertStringContainsString(self::OWNER_NAME, $content, 'No canary: the confirmed link does not show her.');
            self::assertStringContainsString('/plain/players/' . self::OWNER . '/jane-cover.jpg', $content);
            self::assertStringContainsString('/plain/avatars/' . self::OWNER . '-1.jpg', $content, 'No canary: her avatar is not on the page.');
            $outsideImages = (string) preg_replace('~/plain/(players/' . self::OWNER . '/|avatars/' . self::OWNER . '-)~i', '/plain/', $content);
            self::assertStringNotContainsStringIgnoringCase(self::OWNER, $outsideImages, 'A player id of a private player on her shared page (outside her photos\' and avatar\'s addresses).');
        }
    }

    /**
     * A player without a photo is their country's flag: hers tells a stranger nothing - not her gallery's page (her
     * confirmed link names her), the board after a result, "Ask to borrow", "Find results with you" - until she lets
     * them see her. The people who came through somebody's referral are public players only, for everybody.
     */
    public function testHerFlagStandsForHerOnlyWhereSheIsSeen(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $viewer = PlayerFixture::PLAYER_REGULAR;
        // The fixtures have the viewer block her: that alone would hide her everywhere
        $connection->executeStatement('DELETE FROM user_block WHERE blocker_id = :viewer', ['viewer' => $viewer]);
        $connection->executeStatement("UPDATE player SET country = 'is', puzzle_collection_visibility = 'public' WHERE id = :id", ['id' => self::OWNER]);
        $connection->executeStatement('UPDATE player SET favorite_players = :people WHERE id = :id', ['people' => json_encode([self::OWNER]), 'id' => $viewer]);
        $this->galleryPhotos($connection, PuzzleSolvingTimeFixture::TIME_37, 'jane', self::OWNER);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\SharePhotoWall(self::OWNER, privateOwnerConfirmed: true));
        $token = $connection->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => self::OWNER]);
        self::assertIsString($token);
        // Her pair with somebody called John, who may be the viewer
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\AddPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: PlayerFixture::PLAYER_PRIVATE_USER_ID,
            puzzleId: PuzzleFixture::PUZZLE_1500_01,
            competitionId: null,
            time: '01:30:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: ['John'],
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        ));
        $puzzles = $connection->fetchFirstColumn('SELECT DISTINCT puzzle_id FROM collection_item WHERE player_id = :id', ['id' => self::OWNER]);
        TestingLogin::asPlayer($browser, $viewer);

        /** @return array<string, int> how many times her flag is the picture on each page */
        $flags = static function () use ($browser, $token, $viewer, $puzzles): array {
            $pages = [
                'gallery' => ['/en/gallery/' . $token, '.gallery-page', $viewer],
                'board' => ['/en/result/' . PuzzleSolvingTimeFixture::TIME_01 . '/board', '#result-board', $viewer],
                'guest claims' => ['/en/pairs-and-teams/find-me', '[data-testid="guest-claims-candidates"]', $viewer],
                // Who came through a link stands on somebody else's profile only
                'referrals' => ['/en/player-profile/' . $viewer, '[data-testid="referral-supporters"]', PlayerFixture::PLAYER_WITH_STRIPE],
            ];
            $count = [];

            foreach ($pages as $page => [$url, $where, $asWho]) {
                TestingLogin::asPlayer($browser, $asWho);
                $count[$page] = $browser->request('GET', $url)->filter($where . ' .lb-avatar-flag.fi-is')->count();
                self::assertResponseIsSuccessful($page);
            }

            TestingLogin::asPlayer($browser, $viewer);
            $count['ask to borrow'] = $browser->request('POST', '/en/borrow-requests/ask', ['_token' => 'csrf-token', 'puzzleIds' => $puzzles], server: ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_TURBO_FRAME' => 'modal-frame'])
                ->filter('.lb-avatar-flag.fi-is')->count();

            return $count;
        };

        self::assertSame(['gallery' => 0, 'board' => 0, 'guest claims' => 0, 'referrals' => 0, 'ask to borrow' => 0], $flags(), 'Her country is told to a stranger.');

        $connection->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'viewer' => $viewer],
        );
        self::assertSame(['gallery' => 1, 'board' => 1, 'guest claims' => 1, 'referrals' => 0, 'ask to borrow' => 1], $flags(), 'No canary: whoever may see her is not shown her flag.');

        $connection->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::OWNER]);
        self::assertSame(1, $flags()['referrals'] ?? 0, 'No canary: she is not among the people who came through the referral.');
    }

    /**
     * A public player's photo wall (galleries G1): their pair with her is masked for strangers inside it, as on every
     * grid - only who sees her sees it
     */
    public function testAPublicPlayersPhotoWallShowsTheirPairWithHerOnlyToTheFriend(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $this->galleryPhotos($connection, PuzzleSolvingTimeFixture::TIME_08, 'john');
        $this->galleryPhotos($connection, PuzzleSolvingTimeFixture::TIME_12, 'pair');
        self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\SharePhotoWall(PlayerFixture::PLAYER_REGULAR));
        $token = $connection->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($token);

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            $content = $this->get($browser, '/en/gallery/' . $token);
            self::assertStringContainsString('players/p/john-cover.jpg', $content);
            self::assertStringNotContainsString('players/p/pair-cover.jpg', $content, 'Their pair with a private player, shown to a stranger.');
            self::assertStringNotContainsString(self::OWNER, $content);
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString('players/p/pair-cover.jpg', $this->get($browser, '/en/gallery/' . $token), 'No canary: the friend does not see the pair.');
    }

    /**
     * Albums (galleries G2, §3.2, §6.2 the `gallery` tiles variant): her own album by link, once she confirmed it, names
     * her but carries no player id outside her photos' addresses and no way to her results; a public player's album
     * with their pair with her masks the pair for strangers, as the wall does
     */
    public function testAlbumsByLinkKeepHerMasked(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $this->galleryPhotos($connection, PuzzleSolvingTimeFixture::TIME_37, 'jane', self::OWNER);
        $this->galleryPhotos($connection, PuzzleSolvingTimeFixture::TIME_08, 'john');
        $this->galleryPhotos($connection, PuzzleSolvingTimeFixture::TIME_12, 'pair');

        $hers = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\CreateGallery($hers, self::OWNER, 'Hers', null, \SpeedPuzzling\Web\Value\GalleryVisibility::Link, true, [PuzzleSolvingTimeFixture::TIME_37]));
        $his = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\CreateGallery($his, PlayerFixture::PLAYER_REGULAR, 'His', null, \SpeedPuzzling\Web\Value\GalleryVisibility::Link, false, [PuzzleSolvingTimeFixture::TIME_08, PuzzleSolvingTimeFixture::TIME_12]));
        $tokenOf = static function (string $id) use ($connection): string {
            $token = $connection->fetchOne('SELECT share_token FROM gallery WHERE id = :id', ['id' => $id]);
            self::assertIsString($token);

            return $token;
        };

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $content = $this->get($browser, '/en/gallery/' . $tokenOf($hers));
            self::assertStringContainsString('/plain/players/' . self::OWNER . '/jane-cover.jpg', $content, 'No canary: her album does not show her photo.');
            self::assertStringNotContainsString('/result/' . PuzzleSolvingTimeFixture::TIME_37, $content, 'A way to her result from her shared album.');
            $outsideImages = (string) preg_replace('~/plain/players/' . self::OWNER . '/~i', '/plain/', $content);
            self::assertStringNotContainsStringIgnoringCase(self::OWNER, $outsideImages, 'A player id of a private player on her shared album.');

            $content = $this->get($browser, '/en/gallery/' . $tokenOf($his));
            self::assertStringContainsString('players/p/john-cover.jpg', $content);
            self::assertStringNotContainsString('players/p/pair-cover.jpg', $content, 'Their pair with a private player, shown to a stranger in an album.');
            self::assertStringNotContainsString(self::OWNER, $content);
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString('players/p/pair-cover.jpg', $this->get($browser, '/en/gallery/' . $tokenOf($his)), 'No canary: the friend does not see the pair.');
    }

    /**
     * Galleries G3 (§4.3 "Block from content"): a stranger who blocked her (from a gallery she shared by link - she has
     * no profile they could block her from) sees her on their blocklist as a masked row - "Hidden Puzzler" and her code,
     * never her name, picture or flag - like every masked row of the site
     */
    public function testTheBlocklistShowsHerMaskedToAStrangerWhoBlockedHer(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE player SET avatar = 'avatars/jane-avatar.jpg', country = 'is' WHERE id = :id", ['id' => self::OWNER]);
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_random_uuid(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['blocker' => self::STRANGERS['member'], 'blocked' => self::OWNER],
        );
        TestingLogin::asPlayer($browser, self::STRANGERS['member']);

        $content = $this->get($browser, '/en/blocked-users');
        self::assertStringContainsString('data-testid="blocked-player-masked"', $content, 'No canary: no masked row');
        self::assertStringContainsString('Hidden Puzzler', $content);
        $list = (new Crawler($content))->filter('main .list-group');
        self::assertCount(1, $list->filter('.lb-avatar-private'), 'Her row has the hat');
        self::assertStringNotContainsString('fi-is', $list->html());

        // The settings only count the blocks
        foreach (['/en/blocked-users', '/en/settings/privacy'] as $url) {
            $content = $this->get($browser, $url);
            self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
            self::assertStringNotContainsString('jane-avatar', $content, $url);
        }
    }

    /**
     * Galleries G3 (§3.2): her album "On my profile" and her album for chosen people open for her allow list only - a
     * stranger she chose is not on her list, so being chosen never unmasks her ("X won't see it"); `player_galleries`
     * 404s for strangers like her photos; her profile row, "Shared with you" and the gallery page name her for the friend
     * only and carry not even her id for anybody else. A public player's profile album with their pair with her counts
     * the pair for nobody but the friend (cover and count).
     */
    public function testHerProfileAndChosenAlbumsOpenForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $this->galleryPhotos($connection, PuzzleSolvingTimeFixture::TIME_37, 'jane', self::OWNER);
        $this->galleryPhotos($connection, PuzzleSolvingTimeFixture::TIME_12, 'pair');
        $profileAlbum = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\CreateGallery($profileAlbum, self::OWNER, 'Hers on her profile', null, \SpeedPuzzling\Web\Value\GalleryVisibility::Profile, false, [PuzzleSolvingTimeFixture::TIME_37]));
        $chosenAlbum = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\CreateGallery($chosenAlbum, self::OWNER, 'Hers for chosen people', null, \SpeedPuzzling\Web\Value\GalleryVisibility::Chosen, false, [PuzzleSolvingTimeFixture::TIME_37]));

        foreach ([self::FRIEND, ...array_values(self::STRANGERS)] as $chosen) {
            $bus->dispatch(new \SpeedPuzzling\Web\Message\ShareGalleryWith($chosenAlbum, self::OWNER, $chosen));
        }

        $his = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\CreateGallery($his, PlayerFixture::PLAYER_REGULAR, 'His with her', null, \SpeedPuzzling\Web\Value\GalleryVisibility::Profile, false, [PuzzleSolvingTimeFixture::TIME_12]));
        $tokens = $connection->fetchFirstColumn('SELECT share_token FROM gallery WHERE id IN (:a, :b)', ['a' => $profileAlbum, 'b' => $chosenAlbum]);
        self::assertCount(2, $tokens);

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }
            $label = $viewer ?? 'guest';

            $profile = $this->get($browser, '/en/player-profile/' . self::OWNER);
            self::assertStringNotContainsString('Hers on', $profile, "her profile row for {$label}");
            self::assertStringNotContainsString('data-testid="profile-galleries"', $profile, "her profile row for {$label}");
            $browser->request('GET', '/en/player-profile/' . self::OWNER . '/galleries');
            self::assertResponseStatusCodeSame(404, "player_galleries for {$label}");

            foreach ($tokens as $token) {
                \assert(is_string($token));
                $browser->request('GET', '/en/gallery/' . $token);
                self::assertResponseStatusCodeSame(404, "her album for {$label}");
                self::assertStringNotContainsString(self::OWNER_NAME, (string) $browser->getResponse()->getContent());
            }

            if ($viewer !== null) {
                $mine = $this->get($browser, '/en/my-galleries');
                self::assertStringNotContainsString('Hers for chosen people', $mine, "Shared with you of {$label}, chosen but not on her list");
                self::assertStringNotContainsString(self::OWNER, $mine, "her id in Shared with you of {$label}");
            }

            $johns = $this->get($browser, '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
            self::assertStringNotContainsString('His with her', $johns, "a profile album showing {$label} nothing is no card");
            self::assertStringNotContainsString('pair-cover.jpg', $johns, "their pair with her as a cover for {$label}");
        }

        // The friend: her row, "Shared with you", both pages - and John's album with the pair
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString('Hers on her profile', $this->get($browser, '/en/player-profile/' . self::OWNER), 'No canary: the friend does not see her row.');
        self::assertStringContainsString('Hers for chosen people', $this->get($browser, '/en/my-galleries'), 'No canary: Shared with you.');

        foreach ($tokens as $token) {
            \assert(is_string($token));
            self::assertStringContainsString('jane-cover.jpg', $this->get($browser, '/en/gallery/' . $token));
        }

        self::assertStringContainsString('pair-cover.jpg', $this->get($browser, '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR), 'No canary: the friend does not see the pair on his row.');
    }

    /**
     * Galleries G3 (§3.2): anybody may choose a private player for an album by her code (the search finds her id, masked) -
     * the owner's "Who can see it" lists her as a masked row then: "Hidden Puzzler" and her code, never her name, picture
     * or country, nor a profile link. The same on a collection's "Who can see this collection". Her friend sees her.
     */
    public function testTheOwnersPeoplePagesShowHerMaskedToAStrangerWhoChoseHer(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $connection->executeStatement("UPDATE player SET avatar = 'avatars/jane-avatar.jpg', country = 'is' WHERE id = :id", ['id' => self::OWNER]);

        foreach ([...array_values(self::STRANGERS), self::FRIEND] as $chooser) {
            $album = Uuid::uuid7()->toString();
            $bus->dispatch(new \SpeedPuzzling\Web\Message\CreateGallery($album, $chooser, 'Chosen', null, \SpeedPuzzling\Web\Value\GalleryVisibility::Chosen));
            $bus->dispatch(new \SpeedPuzzling\Web\Message\ShareGalleryWith($album, $chooser, self::OWNER));
            $bus->dispatch(new \SpeedPuzzling\Web\Message\ShareCollectionWith($chooser, null, self::OWNER));
            $browser->getCookieJar()->clear();
            TestingLogin::asPlayer($browser, $chooser);
            $isFriend = $chooser === self::FRIEND;

            foreach (['/en/my-galleries/' . $album . '/people' => 'gallery', '/en/who-can-see-collection/main' => 'collection'] as $url => $page) {
                $crawler = new Crawler($this->get($browser, $url));
                $row = $crawler->filter('[data-testid="' . $page . '-sharing-list"] li');
                self::assertCount(1, $row, "{$url} for {$chooser}");
                $html = $row->html();

                if ($isFriend) {
                    self::assertStringContainsString(self::OWNER_NAME, $html, "No canary: {$url} - the friend sees her");
                    self::assertStringContainsString('jane-avatar', $html, "No canary: {$url} - her picture");
                    self::assertStringContainsString('fi-is', $html, "No canary: {$url} - her flag");
                    self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $html, $url);
                    continue;
                }

                self::assertCount(1, $row->filter('[data-testid="' . $page . '-sharing-masked"]'), "{$url} for {$chooser}");
                self::assertStringContainsString('Hidden Puzzler', $html, $url);
                self::assertStringContainsString('#PLAYER2', $html, $url);
                self::assertCount(1, $row->filter('.lb-avatar-private'), "{$url}: the hat");
                self::assertStringNotContainsString(self::OWNER_NAME, (string) $browser->getResponse()->getContent(), "{$url} names her for {$chooser}");
                self::assertStringNotContainsString('jane-avatar', $html, $url);
                self::assertStringNotContainsString('fi-is', $html, $url);
                self::assertStringNotContainsString('/player-profile/' . self::OWNER, $html, "{$url}: a profile link");
                self::assertStringNotContainsString('data-player-card', $html, "{$url}: a player card");
            }
        }
    }

    /**
     * The collection form names the people chosen already (docs/features/collections/types-and-look.md, step 1b): a
     * member who chose her by code sees the masked row there too - "Hidden Puzzler" and her code, never her name.
     */
    public function testTheCollectionFormShowsHerMaskedToAMemberWhoChoseHer(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $member = self::STRANGERS['member'];
        $bus->dispatch(new \SpeedPuzzling\Web\Message\ShareCollectionWith($member, CollectionFixture::COLLECTION_STRIPE_TREFL, self::OWNER));
        $connection->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
        TestingLogin::asPlayer($browser, $member);

        $page = $this->get($browser, '/en/edit-collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL, ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $field = (new Crawler($page))->filter('input[name="collection_form[players]"]');
        self::assertCount(1, $field, 'No canary: the people field is not drawn');
        self::assertSame(self::OWNER, $field->attr('value'));
        self::assertStringContainsString('Hidden Puzzler #PLAYER2', $page);
        self::assertStringNotContainsString(self::OWNER_NAME, $page);
    }

    /**
     * A member may add anybody to their own private profile's allow list by code - also a private player. "Who can see
     * my profile" lists her as a masked row then: "Hidden Puzzler" and her code, never her name, picture or country, nor
     * a profile link. Once she lets that member see her, the row names her.
     */
    public function testTheAllowListShowsHerMaskedToAMemberWhoAddedHer(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $connection->executeStatement("UPDATE player SET avatar = 'avatars/jane-avatar.jpg', country = 'is' WHERE id = :id", ['id' => self::OWNER]);

        foreach (self::STRANGERS as $member) {
            $bus->dispatch(new \SpeedPuzzling\Web\Message\AllowPrivateProfileViewer($member, self::OWNER));
            $browser->getCookieJar()->clear();
            TestingLogin::asPlayer($browser, $member);

            $page = $this->get($browser, '/en/who-can-see-my-profile');
            $row = (new Crawler($page))->filter('[data-testid="private-profile-viewer"]');
            self::assertCount(1, $row, "The allow list of {$member}");
            $html = $row->html();

            self::assertCount(1, $row->filter('[data-testid="private-profile-viewer-masked"]'), $member);
            self::assertStringContainsString('Hidden Puzzler', $html);
            self::assertStringContainsString('#PLAYER2', $html);
            self::assertStringNotContainsString(self::OWNER_NAME, $page, "The allow list names her for {$member}");
            self::assertStringNotContainsString('jane-avatar', $html);
            self::assertStringNotContainsString('fi-is', $html);
            self::assertStringNotContainsString('/player-profile/' . self::OWNER, $html, 'A profile link');
            self::assertStringNotContainsString('data-player-card', $html);

            // Control: once she lets the member see her, the same row names her
            $bus->dispatch(new \SpeedPuzzling\Web\Message\AllowPrivateProfileViewer(self::OWNER, $member));
            $named = $this->get($browser, '/en/who-can-see-my-profile');
            self::assertStringContainsString(self::OWNER_NAME, $named, "No canary: {$member} on her list");
            self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $named);
        }
    }

    /**
     * Feature requests name their author, also a private one (docs/features/private-profile-allow-list.md "Left as is") - but
     * the flag that stands for a missing photo would tell her country: strangers get her first letter, her friend the flag
     */
    public function testAFeatureRequestShowsHerCountryToTheFriendOnly(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE player SET avatar = NULL, country = 'is' WHERE id = :id", ['id' => self::OWNER]);
        $connection->executeStatement('UPDATE feature_request SET author_id = :id', ['id' => self::OWNER]);
        $connection->executeStatement('UPDATE feature_request_comment SET author_id = :id', ['id' => self::OWNER]);

        foreach ([null, ...array_values(self::STRANGERS), self::FRIEND] as $viewer) {
            $browser->getCookieJar()->clear();

            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach (['/en/feature-requests', '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_POPULAR] as $url) {
                $page = (new Crawler($this->get($browser, $url)))->filter('main');
                self::assertStringContainsString(self::OWNER_NAME, $page->text(), 'No canary: ' . $url);
                $isFriend = $viewer === self::FRIEND;
                self::assertSame($isFriend, $page->filter('.lb-avatar .fi-is')->count() > 1, "{$url} for " . ($viewer ?? 'a guest'));
                self::assertSame($isFriend, $page->filter('.lb-avatar-initial')->count() === 0, "{$url} for " . ($viewer ?? 'a guest'));
            }
        }
    }

    /**
     * "New message" to her, as a page and in the window: an unwritten or unanswered message is not a conversation, so a
     * stranger writes to "Hidden Puzzler #CODE" - also when the message is refused and while their request waits. The friend
     * is told her name, and so is a stranger she has written to herself.
     */
    public function testANewMessageNamesHerOnlyToTheFriendOrOnceSheWroteHerself(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE player SET avatar = 'avatars/jane-avatar.jpg', country = 'is' WHERE id = :id", ['id' => self::OWNER]);
        $url = '/en/messages/new/' . self::OWNER;
        $window = ['HTTP_TURBO_FRAME' => 'modal-frame'];
        $stranger = self::STRANGERS['member'];

        $assertMasked = static function (string $html, string $where): void {
            self::assertStringContainsString('Hidden Puzzler #PLAYER2', $html, $where);

            foreach ([self::OWNER_NAME, 'jane-avatar', 'fi-is'] as $canary) {
                self::assertStringNotContainsString($canary, $html, "$where shows a stranger \"$canary\"");
            }
        };

        TestingLogin::asPlayer($browser, self::FRIEND);
        foreach (['page' => [], 'window' => $window] as $where => $server) {
            $html = $this->get($browser, $url, $server);

            foreach ([self::OWNER_NAME, 'jane-avatar', 'fi-is'] as $canary) {
                self::assertStringContainsString($canary, $html, "No canary: her friend's $where");
            }
        }

        foreach (self::STRANGERS as $who => $strangerId) {
            $browser->getCookieJar()->clear();
            TestingLogin::asPlayer($browser, $strangerId);

            foreach (['page' => [], 'window' => $window] as $where => $server) {
                $html = $this->get($browser, $url, $server);
                $assertMasked($html, "The $where of a $who");
                self::assertCount(1, (new Crawler($html))->filter('.lb-avatar-private'), "The $where of a $who has the hat instead of a picture");
            }

            $browser->request('POST', $url, ['message' => ' ']);
            self::assertResponseStatusCodeSame(422);
            $assertMasked((string) $browser->getResponse()->getContent(), "The refused page of a $who");
        }

        // The stranger's request waits for her: she has not taken part in anything
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, $stranger);
        $browser->request('POST', $url, ['message' => 'Would you like to puzzle together?']);
        self::assertResponseRedirects();
        // From now on "New message" leads to the conversation (testAnUnansweredRequestDoesNotNameHer)
        $browser->followRedirects();
        $waiting = $this->get($browser, $url);
        self::assertStringContainsString('Would you like to puzzle together?', $waiting);
        $assertMasked($waiting, 'The page with an unanswered request');
        self::assertSame('<turbo-frame id="modal-frame"></turbo-frame>', $this->get($browser, $url, $window), 'The window goes on to the page');

        // She accepts: from now on it is a conversation
        $connection->executeStatement(
            "UPDATE conversation SET status = 'accepted' WHERE initiator_id = :stranger AND recipient_id = :her",
            ['stranger' => $stranger, 'her' => self::OWNER],
        );
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, $url));

        // Without having accepted anything, a message of her own is enough
        $connection->executeStatement(
            "UPDATE conversation SET status = 'ignored', initiator_id = :her, recipient_id = :stranger WHERE initiator_id = :stranger AND recipient_id = :her",
            ['stranger' => $stranger, 'her' => self::OWNER],
        );
        $assertMasked($this->get($browser, $url), 'The page with a conversation she wrote nothing in');
        $connection->executeStatement(
            'UPDATE chat_message SET sender_id = :her WHERE sender_id = :stranger AND conversation_id IN (SELECT id FROM conversation WHERE initiator_id = :her AND recipient_id = :stranger)',
            ['stranger' => $stranger, 'her' => self::OWNER],
        );
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, $url));

        // The stranger asked about something she sells and she has not answered: the reason in the place of the form, and
        // above the words, says no more than the form did (FirstMessageRefusalTest)
        $connection->executeStatement(
            'UPDATE chat_message SET sender_id = :stranger WHERE conversation_id IN (SELECT id FROM conversation WHERE initiator_id = :her AND recipient_id = :stranger)',
            ['stranger' => $stranger, 'her' => self::OWNER],
        );
        $connection->executeStatement(
            'UPDATE conversation SET initiator_id = :stranger, recipient_id = :her, sell_swap_list_item_id = :offer WHERE initiator_id = :her AND recipient_id = :stranger',
            ['stranger' => $stranger, 'her' => self::OWNER, 'offer' => SellSwapListItemFixture::SELLSWAP_02],
        );

        foreach (['page' => [], 'window' => $window] as $where => $server) {
            foreach (['GET', 'POST'] as $method) {
                $browser->request($method, $url, $method === 'POST' ? ['message' => 'Hello again'] : [], server: $server);
                $html = (string) $browser->getResponse()->getContent();
                self::assertStringContainsString('Your first message to Hidden Puzzler #PLAYER2 is still waiting for an answer.', $html);
                $assertMasked($html, "The $where that waits for her answer, $method");
            }
        }
    }

    /**
     * What one sent message opens: the conversation's page and its row in the list (page and live refresh) keep her hidden
     * until she answers. Her friend, the one she accepted or wrote to, and a message about an offer are told her name.
     */
    public function testAnUnansweredRequestDoesNotNameHer(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE player SET avatar = 'avatars/jane-avatar.jpg', country = 'is' WHERE id = :id", ['id' => self::OWNER]);
        $request = function (string $playerId) use ($browser): string {
            $browser->getCookieJar()->clear();
            TestingLogin::asPlayer($browser, $playerId);
            $browser->request('POST', '/en/messages/new/' . self::OWNER, ['message' => 'Would you like to puzzle together?']);
            self::assertResponseRedirects();

            return (string) $browser->getResponse()->headers->get('Location');
        };
        $surfaces = fn (string $conversation): array => [
            'page' => $this->get($browser, $conversation),
            'row' => $this->row($this->get($browser, '/en/messages'), $conversation),
            'live row' => $this->row($this->get($browser, '/en/messages/tab-content'), $conversation),
        ];
        $assertNamed = static function (array $surfaces, string $why): void {
            foreach ($surfaces as $where => $html) {
                self::assertIsString($html);
                self::assertStringContainsString(self::OWNER_NAME, $html, "$why: the $where");
                self::assertStringContainsString('jane-avatar', $html, "$why: the $where");
                self::assertStringNotContainsString('Hidden Puzzler', $html, "$why: the $where");
            }
        };

        $assertNamed($surfaces($request(self::FRIEND)), 'Her friend');

        foreach (self::STRANGERS as $who => $strangerId) {
            $conversation = $request($strangerId);
            $id = basename($conversation);

            foreach (['pending', 'ignored'] as $status) {
                $connection->executeStatement('UPDATE conversation SET status = :status WHERE id = :id', ['status' => $status, 'id' => $id]);

                foreach ($surfaces($conversation) as $where => $html) {
                    self::assertStringContainsString('Waiting for Hidden Puzzler #PLAYER2 to accept', $html, "$who, $status, $where");
                    self::assertCount(1, (new Crawler($html))->filter('.lb-avatar-private'), "$who, $status, $where: the hat");

                    foreach ([self::OWNER_NAME, 'jane-avatar', 'fi-is'] as $canary) {
                        self::assertStringNotContainsString($canary, $html, "The $where of a $who shows \"$canary\" ($status)");
                    }
                }
            }

            // The same request about an offer: a seller acts in public, also once the listing is gone and only the puzzle left
            $connection->executeStatement('UPDATE conversation SET puzzle_id = :puzzle WHERE id = :id', ['puzzle' => PuzzleFixture::PUZZLE_500_01, 'id' => $id]);
            $assertNamed($surfaces($conversation), "$who, about an offer");
            $connection->executeStatement('UPDATE conversation SET puzzle_id = NULL WHERE id = :id', ['id' => $id]);

            // A message of her own, then an accepted conversation
            $connection->executeStatement(
                "INSERT INTO chat_message (id, conversation_id, sender_id, content, sent_at) VALUES (gen_uuid_v7(), :id, :her, 'Gladly!', " . TestClock::SQL_NOW . ')',
                ['id' => $id, 'her' => self::OWNER],
            );
            $assertNamed($surfaces($conversation), "$who, she wrote");
            $connection->executeStatement('DELETE FROM chat_message WHERE conversation_id = :id AND sender_id = :her', ['id' => $id, 'her' => self::OWNER]);
            $connection->executeStatement("UPDATE conversation SET status = 'accepted' WHERE id = :id", ['id' => $id]);
            $assertNamed($surfaces($conversation), "$who, she accepted");
        }
    }

    private function row(string $html, string $conversation): string
    {
        $row = (new Crawler($html))->filter('#conversation-' . basename($conversation));
        self::assertCount(1, $row);

        return $row->html();
    }

    /**
     * @param string $folder the path's folder - production stores `players/<the player who added it>/…`
     */
    private function galleryPhotos(Connection $connection, string $timeId, string $prefix, string $folder = 'p'): void
    {
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/' . $folder . '/' . $prefix . '-cover.jpg', 'id' => $timeId]);
        $connection->executeStatement(
            'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true',
            ['id' => $timeId],
        );
    }

    /**
     * @param array<string, string> $server
     */
    private function get(KernelBrowser $browser, string $url, array $server = []): string
    {
        $browser->request('GET', $url, server: $server);
        self::assertResponseIsSuccessful($url);

        return (string) $browser->getResponse()->getContent();
    }

    /**
     * Puzzled 2026, the story page (docs/features/puzzled-2026.md): a co-puzzler she may not be shown to is "a puzzler"
     * - no name, no id, no code, no link, no avatar. Her friend's own story names her (the control); the same story in
     * an admin's preview masks her, and so does a member's own story.
     */
    public function testThePuzzledStoryMasksHerForAnybodyNotOnHerList(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $member = self::STRANGERS['member'];
        YearRecapSeeding::result($connection, self::FRIEND, PuzzleFixture::PUZZLE_1000_04, '2026-03-03 10:00:00', team: [self::OWNER]);
        YearRecapSeeding::result($connection, $member, PuzzleFixture::PUZZLE_1000_05, '2026-04-04 10:00:00', team: [self::OWNER]);
        // The together slide draws a co-puzzler's own avatar (its key carries her id - masked rows must not)
        $connection->executeStatement('UPDATE player SET avatar = :avatar WHERE id = :id', ['avatar' => 'avatars/' . self::OWNER . '-1.jpg', 'id' => self::OWNER]);

        TestingLogin::asPlayer($browser, self::FRIEND);
        $friendsStory = $this->get($browser, '/en/puzzled/2026');
        self::assertStringContainsString(self::OWNER_NAME, $friendsStory, 'Her friend\'s story does not name her - it is no canary.');
        self::assertStringContainsString('/plain/avatars/' . self::OWNER . '-1.jpg', $friendsStory, 'No canary: her avatar is not in her friend\'s story.');

        foreach (['the member\'s own story' => [$member, '/en/puzzled/2026'], 'an admin\'s preview of the friend\'s story' => [self::STRANGERS['admin'], '/en/puzzled/2026?as=player3'], 'an admin\'s preview of the member\'s story' => [self::STRANGERS['admin'], '/en/puzzled/2026?as=player4']] as $where => [$viewer, $url]) {
            TestingLogin::asPlayer($browser, $viewer);
            $content = $this->get($browser, $url);

            self::assertStringContainsString('a puzzler', $content, "{$where}: the masked row is not there - no canary.");
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "{$where} names her.");
            self::assertStringNotContainsString(self::OWNER, $content, "{$where} carries her id.");
            self::assertStringNotContainsString('avatars/', $content, "{$where} carries her avatar.");
            self::assertStringNotContainsStringIgnoringCase('player2', $content, "{$where} carries her code.");
            self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        }
    }

    /**
     * Puzzled 2026, the friend's opt-in public page (docs/features/puzzled-2026.md "The public page"): the friend's own
     * facts as the friend sees them, but she - a private co-puzzler - follows the VIEWER: masked for a guest and for
     * a stranger (no name, id, code, link or avatar), named only for the friend himself (the control).
     */
    public function testThePuzzledPublicPageMasksHerForAnybodyNotOnHerList(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        YearRecapSeeding::result($connection, self::FRIEND, PuzzleFixture::PUZZLE_1000_04, '2026-03-03 10:00:00', team: [self::OWNER]);
        $connection->executeStatement('UPDATE player SET avatar = :avatar WHERE id = :id', ['avatar' => 'avatars/' . self::OWNER . '-1.jpg', 'id' => self::OWNER]);
        self::getContainer()->get(EnsureYearRecap::class)->ensure(self::FRIEND, 2026);
        $connection->executeStatement('UPDATE player_year_recap SET public_page_enabled = true WHERE player_id = :id', ['id' => self::FRIEND]);

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, '/en/puzzled/2026/player3'), 'The friend\'s own view of his page does not name her - it is no canary.');

        $guest = $browser;
        foreach (['a guest' => null, 'a member' => self::STRANGERS['member'], 'an admin' => self::STRANGERS['admin']] as $who => $viewer) {
            $guest->getCookieJar()->clear();

            if ($viewer !== null) {
                TestingLogin::asPlayer($guest, $viewer);
            }

            $content = $this->get($guest, '/en/puzzled/2026/player3');
            self::assertStringContainsString('a puzzler', $content, "{$who}: the masked row is not there - no canary.");
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "The public page names her to {$who}.");
            self::assertStringNotContainsString(self::OWNER, $content, "The public page carries her id for {$who}.");
            self::assertStringNotContainsString('avatars/', $content, "The public page carries her avatar for {$who}.");
            self::assertStringNotContainsStringIgnoringCase('player2', $content, "The public page carries her code for {$who}.");
            self::assertStringContainsString('no-store', (string) $guest->getResponse()->headers->get('Cache-Control'));
        }
    }

    /**
     * Puzzled 2026, the community's share card (docs/features/puzzled-2026.md "The community's card"): a private
     * player without a solve of the year shares nobody's card - the very URL a guest gets, and neither the share step's
     * markup nor the card's own words (its alt) carry her name, code or id. The guest's page is the control.
     */
    public function testThePuzzledCommunityCardIsNobodysForAPrivatePlayerWithoutASolve(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $playerId = YearRecapSeeding::player($connection, 'pzcommpriv', private: true, name: 'Zdenka Soukroma');
        $connection->executeStatement("UPDATE player SET user_id = 'test|pzcommpriv' WHERE id = :id", ['id' => $playerId]);

        $guestCard = (string) $browser->request('GET', '/en/puzzled/2026')->filter('[data-testid="puzzled-share"]')->attr('data-puzzled-share-image-url-value');
        self::assertStringContainsString('/puzzled/2026/community-card/', $guestCard, 'The guest\'s story has no community card - no canary.');

        TestingLogin::asPlayer($browser, $playerId);
        $crawler = $browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();
        $share = $crawler->filter('[data-testid="puzzled-share"]');
        self::assertSame($guestCard, $share->attr('data-puzzled-share-image-url-value'), 'Her community card is not the one everybody gets.');

        $section = (string) $share->outerHtml();
        self::assertStringNotContainsString('Zdenka', $section, 'The community card\'s share step names her.');
        self::assertStringNotContainsStringIgnoringCase('pzcommpriv', $section, 'The community card\'s share step carries her code.');
        self::assertStringNotContainsString($playerId, $section, 'The community card\'s share step carries her id.');
    }

    /**
     * Reactions (docs/features/home-feed/phase-3-reactions-share.md "Read-side rules"): her applause names her to
     * nobody she did not choose - not the bell row (nor its push, the worker reveals nobody), not "who applauded";
     * the counts endpoint leaves out her own result for a stranger, and she gets no Share and no story card. Her
     * friend's bell names her (the control).
     */
    public function testHerReactionsNameHerToNobodyButHerFriend(): void
    {
        $browser = self::createClient();
        $member = self::STRANGERS['member'];
        // The friend's solo time and the member's solo time
        $friendsTime = PuzzleSolvingTimeFixture::TIME_18;
        $membersTime = PuzzleSolvingTimeFixture::TIME_24;
        $limiter = self::getContainer()->get('limiter.reaction_notify_per_reactor');

        TestingLogin::asPlayer($browser, self::OWNER);

        foreach ([$friendsTime, $membersTime] as $timeId) {
            $limiter->create(strtolower(self::OWNER) . '|' . $timeId)->reset();
            $browser->request('POST', '/en/result/' . $timeId . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
            self::assertResponseIsSuccessful();
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, '/en/notifications'), 'Her friend\'s bell does not name her - it is no canary.');

        TestingLogin::asPlayer($browser, $member);
        $bell = $this->get($browser, '/en/notifications');
        self::assertStringContainsString('data-notification-kind="reactions"', $bell, 'The member has no reactions row - it is no canary.');

        foreach (['the member\'s bell' => $bell, 'who applauded the member' => $this->get($browser, '/en/result/' . $membersTime . '/applause'), 'who applauded the friend' => $this->get($browser, '/en/result/' . $friendsTime . '/applause')] as $where => $content) {
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "{$where} names her.");
            self::assertStringNotContainsString(self::OWNER, $content, "{$where} carries her id.");
            self::assertStringNotContainsStringIgnoringCase('player2', $content, "{$where} carries her code.");
        }

        // Her own result: no counts for a stranger, and no share sheet for anybody but her
        self::assertSame('{"counts":{}}', $this->get($browser, '/en/result-reactions/counts?ids=' . PuzzleSolvingTimeFixture::TIME_16));
        $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_16 . '/share');
        self::assertResponseStatusCodeSame(404);
        TestingLogin::asPlayer($browser, self::FRIEND);
        $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_16 . '/share');
        self::assertResponseStatusCodeSame(404, 'Her friend opens the sheet of her result.');

        // Her own sheet (Jan 2026-12-11): the square card as from her ☰ menu - never a story card, which would carry
        // her name out
        TestingLogin::asPlayer($browser, self::OWNER);
        $sheet = $this->get($browser, '/en/result/' . PuzzleSolvingTimeFixture::TIME_16 . '/share');
        self::assertStringContainsString('/result-image/' . PuzzleSolvingTimeFixture::TIME_16, $sheet);
        self::assertStringNotContainsString('/story/', $sheet, 'A private owner\'s sheet offers a story card.');
    }

    /**
     * "Applauded by" on the result detail (phase-3-reactions-share.md "Applauded by"): her applause is counted in
     * "others" for a stranger and a guest - never her name, code or id, not on the page, not in the react answer that
     * morphs the line, not in the counts refresh's markup (memory: masked rows carry no player id). Her friend (the
     * result's owner, on her allow list) sees her named - the control.
     */
    public function testApplaudedByNamesHerToHerFriendOnly(): void
    {
        $browser = self::createClient();
        $member = self::STRANGERS['member'];
        // The friend's solo time
        $friendsTime = PuzzleSolvingTimeFixture::TIME_18;
        $limiter = self::getContainer()->get('limiter.reaction_notify_per_reactor');

        foreach ([self::OWNER, self::STRANGERS['admin'], $member] as $reactor) {
            $limiter->create(strtolower($reactor) . '|' . $friendsTime)->reset();
        }

        foreach ([self::STRANGERS['admin'], self::OWNER] as $reactor) {
            TestingLogin::asPlayer($browser, $reactor);
            $browser->request('POST', '/en/result/' . $friendsTime . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
            self::assertResponseIsSuccessful();
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, '/en/result/' . $friendsTime), 'Her friend\'s "Applauded by" does not name her - it is no canary.');
        self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $this->get($browser, '/en/result/' . $friendsTime . '/applause'), 'Who applauded: her name opens her card for her friend.');

        TestingLogin::asPlayer($browser, $member);
        $page = $this->get($browser, '/en/result/' . $friendsTime);
        self::assertStringContainsString('Applauded by Admin User and 1 other', $page, 'Her applause is not counted for the stranger - it is no canary.');
        $browser->request('POST', '/en/result/' . $friendsTime . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1', 'by' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('rx-by-link', $stream, 'The react answer carries no line - it is no canary.');
        $counts = $this->get($browser, '/en/result-reactions/counts?by=1&ids=' . $friendsTime);
        $list = $this->get($browser, '/en/result/' . $friendsTime . '/applause');
        self::assertStringContainsString('data-player-card="/en/puzzler-card/' . self::STRANGERS['admin'] . '"', $list, 'Who applauded opens nobody\'s card - it is no canary.');

        self::ensureKernelShutdown();
        $guest = self::createClient();
        $guestPage = $this->get($guest, '/en/result/' . $friendsTime);
        self::assertStringContainsString('rx-by-link', $guestPage);

        foreach (['the stranger\'s detail' => $page, 'the react answer' => $stream, 'the counts refresh' => $counts, 'who applauded' => $list, 'the guest\'s detail' => $guestPage] as $where => $content) {
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "{$where} names her.");
            self::assertStringNotContainsString(self::OWNER, $content, "{$where} carries her id.");
            self::assertStringNotContainsStringIgnoringCase('player2', $content, "{$where} carries her code.");
        }
    }

    /**
     * Comments, the other way round (phase-4-comments.md "Notifications"): a stranger commented while she was public;
     * once she is private again her thread is for her and her friend only - the stranger's reply row leaves list and
     * badge, and her friend's next reply tells the stranger nothing (no bell row, so no push quoting it)
     */
    public function testAStrangerIsToldNothingOfHerThreadOnceSheIsPrivate(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $member = self::STRANGERS['member'];
        // Her own solo result
        $hersTime = PuzzleSolvingTimeFixture::TIME_16;
        $stream = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost'];

        $connection->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::OWNER]);
        TestingLogin::asPlayer($browser, $member);
        $browser->request('POST', '/en/result/' . $hersTime . '/comments', ['_token' => 'csrf-token', 'text' => 'Said while she was public'], server: $stream);
        self::assertResponseIsSuccessful();
        /** @var string $strangers */
        $strangers = $connection->fetchOne('SELECT id::text FROM result_comment WHERE player_id = :p AND solving_time_id = :t', ['p' => $member, 't' => $hersTime]);

        TestingLogin::asPlayer($browser, self::FRIEND);
        $browser->request('POST', '/en/result/' . $hersTime . '/comments', ['_token' => 'csrf-token', 'text' => 'First reply', 'parent' => $strangers], server: $stream);
        self::assertResponseIsSuccessful();
        $unread = static fn (): mixed => $connection->fetchOne(
            "SELECT COUNT(*) FROM notification WHERE player_id = :p AND type = 'ResultCommentReplies' AND read_at IS NULL",
            ['p' => $member],
        );
        self::assertEquals(1, $unread(), 'The stranger has no reply row while she is public - it is no canary.');

        $connection->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);
        TestingLogin::asPlayer($browser, $member);
        $bell = $this->get($browser, '/en/notifications');
        self::assertStringNotContainsString('data-notification-kind="comments"', $bell);
        self::assertStringNotContainsString('First reply', $bell);
        self::assertSame(0, self::getContainer()->get(GetNotifications::class)->countUnreadForPlayer($member));

        $connection->executeStatement('UPDATE notification SET read_at = ' . TestClock::SQL_NOW . ' WHERE player_id = :p', ['p' => $member]);
        TestingLogin::asPlayer($browser, self::FRIEND);
        $browser->request('POST', '/en/result/' . $hersTime . '/comments', ['_token' => 'csrf-token', 'text' => 'A private reply', 'parent' => $strangers], server: $stream);
        self::assertResponseIsSuccessful();
        self::assertEquals(0, $unread(), 'A stranger is told of a reply in a private player\'s thread.');
    }

    /**
     * Comments (docs/features/home-feed/phase-4-comments.md "Private players"): her comment shows as a Hidden Puzzler
     * to everybody she did not choose - in the thread, the counts JSON and the bell row (and so its push: the worker
     * reveals nobody) - with no name, code or id anywhere; a reply to her comment by her friend carries none of it
     * either. Her friend sees her name (the control).
     */
    public function testHerCommentsNameHerToNobodyButHerFriend(): void
    {
        $browser = self::createClient();
        $member = self::STRANGERS['member'];
        // The friend's solo time - her comment there, the friend replies, the member owns nothing here
        $friendsTime = PuzzleSolvingTimeFixture::TIME_18;
        $membersTime = PuzzleSolvingTimeFixture::TIME_24;
        $stream = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost'];

        TestingLogin::asPlayer($browser, self::OWNER);
        foreach ([$friendsTime, $membersTime] as $timeId) {
            $browser->request('POST', '/en/result/' . $timeId . '/comments', ['_token' => 'csrf-token', 'text' => 'A word from her'], server: $stream);
            self::assertResponseIsSuccessful();
        }

        /** @var string $hers */
        $hers = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT id::text FROM result_comment WHERE player_id = :p AND solving_time_id = :t',
            ['p' => self::OWNER, 't' => $friendsTime],
        );

        TestingLogin::asPlayer($browser, self::FRIEND);
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, '/en/result/' . $friendsTime), 'Her friend does not see her name - it is no canary.');
        self::assertCount(2, $browser->getCrawler()->filter('.rc-item [data-player-card="' . self::HER_CARD . '"]'), 'Her picture and her name open her card.');
        $browser->request('POST', '/en/result/' . $friendsTime . '/comments', ['_token' => 'csrf-token', 'text' => 'A reply to her', 'parent' => $hers], server: $stream);
        self::assertResponseIsSuccessful();

        TestingLogin::asPlayer($browser, $member);
        $bell = $this->get($browser, '/en/notifications');
        self::assertStringContainsString('data-notification-kind="comments"', $bell, 'The member has no comments row - it is no canary.');

        foreach (
            [
            'the member\'s bell' => $bell,
            'the friend\'s result' => $this->get($browser, '/en/result/' . $friendsTime),
            'the member\'s result' => $this->get($browser, '/en/result/' . $membersTime),
            'the counts' => $this->get($browser, '/en/result-comments/counts?ids=' . $friendsTime . ',' . $membersTime),
            ] as $where => $content
        ) {
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "{$where} names her.");
            self::assertStringNotContainsString(self::OWNER, $content, "{$where} carries her id.");
            self::assertStringNotContainsStringIgnoringCase('player2', $content, "{$where} carries her code.");
        }
    }

    /**
     * Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Private players"): her tip and her question show as
     * "Hidden Puzzler" with no id, code or name to a stranger - on the puzzle page, the Q&A page, the question page and
     * in the bell of the solver her question was routed to (named only when public by her OWN setting: never); her
     * friend sees her name. The asker is never told who was asked.
     */
    public function testHerQuestionsAndTipsNameHerToNobodyButHerFriend(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);

        try {
            $browser = self::createClient();
            $member = self::STRANGERS['member'];
            $puzzle = PuzzleFixture::PUZZLE_1000_02;
            $origin = ['HTTP_ORIGIN' => 'http://localhost'];

            // She solved PUZZLE_1000_02 (TIME_20): a tip and a question, routed to the member who solved it too
            TestingLogin::asPlayer($browser, self::OWNER);
            $browser->request('POST', '/en/puzzle/' . $puzzle . '/tip', ['_token' => 'csrf-token', 'text' => 'Her tip', 'language' => 'en'], server: $origin);
            self::assertResponseStatusCodeSame(303);
            $browser->request('POST', '/en/puzzle/' . $puzzle . '/questions/ask', ['_token' => 'csrf-token', 'text' => 'Her question', 'language' => 'en'], server: $origin);
            self::assertResponseStatusCodeSame(303);
            $question = self::asText(self::getContainer()->get(Connection::class)->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question' AND player_id = :p", ['p' => self::OWNER]));
            $mine = $this->get($browser, '/en/puzzle/' . $puzzle . '/questions/' . $question);
            self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE, $mine, 'The asker is told who was asked.');

            TestingLogin::asPlayer($browser, self::FRIEND);
            self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, '/en/puzzle/' . $puzzle), 'Her friend does not see her name - it is no canary.');
            self::assertCount(1, $browser->getCrawler()->filter('a.qa-name[data-player-card="' . self::HER_CARD . '"]')->first(), 'Her name opens her card.');

            TestingLogin::asPlayer($browser, $member);
            $bell = $this->get($browser, '/en/notifications');
            self::assertStringContainsString('data-notification-kind="puzzle-qa"', $bell, 'Her question was not routed to the member - it is no canary.');
            self::assertStringContainsString('Can you help a puzzler?', $bell);
            $home = $this->get($browser, '/en/hub');
            self::assertStringContainsString('id="feed-question-' . $question . '"', $home, 'The member has no question card on Home - it is no canary.');
            $asked = $this->get($browser, '/en/my-questions');
            self::assertStringContainsString('id="qa-asked-' . $question . '"', $asked, 'Her question is not in the member\'s "Asked to you" - it is no canary.');

            foreach (
                [
                'the member\'s "Asked to you"' => $asked,
                'the member\'s bell' => $bell,
                'the puzzle page' => $this->get($browser, '/en/puzzle/' . $puzzle),
                'the Q&A page' => $this->get($browser, '/en/puzzle/' . $puzzle . '/tips-and-questions?kind=tips'),
                'the question page' => $this->get($browser, '/en/puzzle/' . $puzzle . '/questions/' . $question),
                'Home' => $home,
                ] as $where => $content
            ) {
                self::assertStringNotContainsString(self::OWNER_NAME, $content, "{$where} names her.");
                self::assertStringNotContainsString(self::OWNER, $content, "{$where} carries her id.");
                self::assertStringNotContainsStringIgnoringCase('player2', $content, "{$where} carries her code.");
            }

            // A guest ("As built: the guest view"): her words are left out entirely, not masked - also her question once
            // the member answered it (so it is no "unanswered" rule), and the member's answer under it. The member's own
            // tip is there (no canary otherwise).
            $browser->request('POST', '/en/puzzle/' . $puzzle . '/tip', ['_token' => 'csrf-token', 'text' => 'The member tip', 'language' => 'en'], server: $origin);
            self::assertResponseStatusCodeSame(303);
            $browser->request('POST', '/en/puzzle-qa/' . $question . '/answer', ['_token' => 'csrf-token', 'text' => 'The member answer'], server: $origin);
            self::assertResponseStatusCodeSame(303);
            $browser->restart();

            $page = $this->get($browser, '/en/puzzle/' . $puzzle);
            self::assertStringContainsString('The member tip', $page, 'A guest does not read the member\'s tip - it is no canary.');

            foreach (
                [
                'the guest puzzle page' => $page,
                'the guest tips pane' => $this->get($browser, '/en/puzzle/' . $puzzle . '/tips-and-questions?kind=tips'),
                'the guest questions pane' => $this->get($browser, '/en/puzzle/' . $puzzle . '/tips-and-questions?kind=questions'),
                ] as $where => $content
            ) {
                self::assertStringNotContainsString('Her tip', $content, "{$where} shows her tip.");
                self::assertStringNotContainsString('Her question', $content, "{$where} shows her question.");
                self::assertStringNotContainsString('The member answer', $content, "{$where} shows the answer under her question.");
                self::assertStringNotContainsString('Hidden Puzzler', $content, "{$where} masks instead of leaving out.");
                self::assertStringNotContainsString(self::OWNER_NAME, $content, "{$where} names her.");
                self::assertStringNotContainsString(self::OWNER, $content, "{$where} carries her id.");
                self::assertStringNotContainsStringIgnoringCase('player2', $content, "{$where} carries her code.");
            }

            $browser->request('GET', '/en/puzzle/' . $puzzle . '/questions/' . $question);
            self::assertResponseRedirects(null, null, 'A guest opens her question.');
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * The bell's two lists (docs/features/notifications.md): neither the row of a time added with the reader, the line's
     * faces nor the list behind it gives her away to anybody but her friend.
     */
    public function testTheBellAndTheListOfTimesGiveHerAwayToNobody(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $time = self::insertFeedTime(self::getContainer(), self::OWNER, PuzzleFixture::PUZZLE_1500_01, 2500, 30);
        $readers = [self::FRIEND, ...array_values(self::STRANGERS)];

        foreach ($readers as $reader) {
            $connection->executeStatement('DELETE FROM notification WHERE player_id = :id', ['id' => $reader]);

            foreach (['TimeAddedWithYou', 'SubscribedPlayerAddedTime'] as $type) {
                $connection->executeStatement(
                    'INSERT INTO notification (id, type, notified_at, player_id, target_solving_time_id) VALUES (:id, :type, ' . TestClock::SQL_NOW . ', :player, :time)',
                    ['id' => Uuid::uuid7()->toString(), 'type' => $type, 'player' => $reader, 'time' => $time],
                );
            }
        }

        foreach ($readers as $reader) {
            TestingLogin::asPlayer($browser, $reader);
            $bell = $browser->request('GET', '/en/notifications');
            self::assertCount(1, $bell->filter('.ntf-row[data-type="TimeAddedWithYou"]'), 'No row - it is no canary.');
            self::assertStringContainsString('1 new time', $bell->filter('.ntf-times-line')->text(), 'No line - it is no canary.');
            $lists = $bell->filter('.ntf-page')->outerHtml() . $browser->request('GET', '/en/notifications/times')->filter('.ntf-list')->outerHtml();

            if ($reader === self::FRIEND) {
                self::assertStringContainsString(self::OWNER_NAME, $lists, 'Her friend does not see her - it is no canary.');

                continue;
            }

            self::assertCount(0, $bell->filter('.ntf-times-line .lb-avatar'), 'The line shows her face.');
            self::assertStringNotContainsString(self::OWNER_NAME, $lists);
            self::assertStringNotContainsString(self::OWNER, $lists);
            self::assertStringNotContainsStringIgnoringCase('player2', $lists);
        }
    }

    /**
     * The "Someone was faster than you" bell row (docs/features/home-feed/phase-3-reactions-share.md "FasterThanYou")
     * names the finisher in a place nobody is revealed in: written while she was public, it goes from every bell once
     * she turns private - her friend's included - and once she opts out of rankings (the feed card's rule).
     */
    public function testFasterThanYouBellRowGoesOnceTheFinisherIsPrivateOrOptedOut(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        /** @var string $puzzle */
        $puzzle = $connection->fetchOne('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) AND p.hide_until IS NULL ORDER BY id LIMIT 1');
        $readers = [self::STRANGERS['member'], self::FRIEND];

        foreach ($readers as $i => $reader) {
            self::insertFeedTime(self::getContainer(), $reader, $puzzle, 3000 + $i, 60 * 24 * 3);
        }

        $finish = self::insertFeedTime(self::getContainer(), self::OWNER, $puzzle, 2500, 30);

        foreach ($readers as $reader) {
            $connection->executeStatement(
                "INSERT INTO notification (id, type, notified_at, player_id, target_solving_time_id, actor_player_id) VALUES (:id, 'FasterThanYou', " . TestClock::SQL_NOW . ', :player, :time, :actor)',
                ['id' => Uuid::uuid7()->toString(), 'player' => $reader, 'time' => $finish, 'actor' => self::OWNER],
            );
        }

        // Public when it was written: the control
        $connection->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::OWNER]);
        TestingLogin::asPlayer($browser, self::STRANGERS['member']);
        $bell = $this->get($browser, '/en/notifications');
        self::assertStringContainsString('data-notification-kind="faster"', $bell, 'No "faster than you" row while she is public - it is no canary.');
        self::assertStringContainsString(self::OWNER_NAME, $bell, 'The row does not name the finisher while she is public - it is no canary.');

        $connection->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);

        foreach ($readers as $reader) {
            self::ensureKernelShutdown();
            $browser = self::createClient();
            TestingLogin::asPlayer($browser, $reader);
            $bell = $this->get($browser, '/en/notifications');
            self::assertStringNotContainsString('data-notification-kind="faster"', $bell, "{$reader}'s bell still lists the row of a private finisher.");

            if ($reader === self::FRIEND) {
                continue;
            }

            self::assertStringNotContainsString(self::OWNER_NAME, $bell, 'The bell names her.');
            self::assertStringNotContainsString(self::OWNER, $bell, 'The bell carries her id.');
            self::assertStringNotContainsStringIgnoringCase('player2', $bell, 'The bell carries her code.');
        }

        // Public again but opted out of rankings: the feed card's rule leaves her out too
        $connection->executeStatement('UPDATE player SET is_private = false, ranking_opted_out = true WHERE id = :id', ['id' => self::OWNER]);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::STRANGERS['member']);
        self::assertStringNotContainsString('data-notification-kind="faster"', $this->get($browser, '/en/notifications'), 'The row of a finisher opted out of rankings is still listed.');
    }

    private static function asText(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * Applause and comments on the profile (phase-3-reactions-share.md / phase-4-comments.md "On the profile"): her
     * applause and her comment on her friend's result are counted on the friend's profile for a stranger - numbers only:
     * neither the Recent activity footer nor the Solved puzzles row's compact control ("Everywhere") carry her name, code
     * or id
     */
    public function testTheProfileCountsNameNobody(): void
    {
        $browser = self::createClient();
        $friendsTime = PuzzleSolvingTimeFixture::TIME_18;
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $friendsTime, 'player' => self::OWNER],
        );
        $connection->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $friendsTime, 'player' => self::OWNER, 'content' => 'A word from her'],
        );

        TestingLogin::asPlayer($browser, self::STRANGERS['member']);
        $crawler = new Crawler($this->get($browser, '/en/player-profile/' . self::FRIEND));
        $footer = $crawler->filter('#sc-activity-' . $friendsTime);
        self::assertCount(1, $footer, 'No footer on the friend\'s result - it is no canary.');
        self::assertSame('1', trim($footer->filter('[data-rx-count="applause"]')->text()), 'Her applause is not counted - it is no canary.');
        self::assertSame('1', trim($footer->filter('.rc-entry-n-' . $friendsTime)->text()), 'Her comment is not counted - it is no canary.');
        // Fastest first: the row shows the time she commented on, not the friend's later and slower one
        $results = new Crawler($this->get($browser, '/en/player-results/' . self::FRIEND . '?sort=fastest'));
        self::assertSame('1', trim($results->filter('#sc-solved-solo-' . $friendsTime . ' .rc-entry-n-' . $friendsTime)->text()), 'No Solved puzzles control counting her comment - it is no canary.');

        foreach (['profile' => $crawler, 'results' => $results] as $where => $page) {
            $page->filter('.social-compact')->each(static function (Crawler $node) use ($where): void {
                self::assertStringNotContainsString(self::OWNER_NAME, $node->outerHtml(), "The {$where} counts name her.");
                self::assertStringNotContainsString(self::OWNER, $node->outerHtml(), "The {$where} counts carry her id.");
                self::assertStringNotContainsStringIgnoringCase('player2', $node->outerHtml(), "The {$where} counts carry her code.");
            });
        }

        // The unread mark (phase-4-comments.md "Unread mark"): the stranger commented before her, so her comment is
        // "1 new" to him - a number only, still nothing of her
        $connection->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . " - INTERVAL '1 hour')",
            ['id' => Uuid::uuid7()->toString(), 'time' => $friendsTime, 'player' => self::STRANGERS['member'], 'content' => 'An earlier word'],
        );
        $crawler = new Crawler($this->get($browser, '/en/player-profile/' . self::FRIEND));
        $footer = $crawler->filter('#sc-activity-' . $friendsTime);
        self::assertSame('1 new', trim($footer->filter('.rc-entry-unread-' . $friendsTime)->text()), 'Her comment is not new to the stranger - it is no canary.');
        $entry = $footer->filter('a.post-comments')->outerHtml();
        self::assertStringNotContainsString(self::OWNER_NAME, $entry, 'The unread mark names her.');
        self::assertStringNotContainsString(self::OWNER, $entry, 'The unread mark carries her id.');
        self::assertStringNotContainsStringIgnoringCase('player2', $entry, 'The unread mark carries her code.');
    }

    /**
     * The result page (docs/features/result-page.md): the people of a pair she is in, and the board of a puzzle she solved
     * for a viewer who follows her - without her name or id for anybody she did not allow
     */
    public function testTheResultPageNamesHerNeitherInAPairNorOnTheBoard(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET favorite_players = :people WHERE id = :id',
            ['people' => json_encode([self::OWNER]), 'id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $pair = new Crawler($this->get($browser, '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_12));
        self::assertCount(2, $pair->filter('[data-testid="result-people"] .lb-player'), 'No canary: the pair is not listed.');

        foreach (
            [
                $pair->filter('[data-testid="result-people"]')->outerHtml(),
                $this->get($browser, '/en/result/' . PuzzleSolvingTimeFixture::TIME_01 . '/board'),
            ] as $html
        ) {
            self::assertStringNotContainsString(self::OWNER_NAME, $html);
            self::assertStringNotContainsString(self::OWNER, $html);
        }
    }

    /**
     * Puzzles people bring to an event (docs/features/collections/event-collections.md): hers are there, added by a "Hidden
     * Puzzler" - no name, no code, no id anywhere on the event's page, the whole list, "Pick one for us" or the report form,
     * for the event's team neither (the admin). Once her name is on the event's public list of participants anyway, it
     * stands here too. Her friend sees her.
     */
    public function testHerPuzzlesAtAnEventCarryNothingOfHer(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $event = MarketplaceEventFixture::COMPETITION_SWAP_FAIR;
        $collectionId = EventCollectionSeeding::ofEvent($connection, $event, 'everybody', 'everybody');
        $entryId = EventCollectionSeeding::entry($connection, $collectionId, self::OWNER, PuzzleFixture::PUZZLE_9000);
        // PLAYER_REGULAR and she are in a block relation (UserBlockFixture) - he would see nothing at all
        $connection->executeStatement('DELETE FROM user_block');
        $code = $connection->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        $urls = [
            '/en/events/' . MarketplaceEventFixture::COMPETITION_SWAP_FAIR_SLUG,
            '/en/event-puzzles/' . $collectionId,
            '/en/what-to-solve-next?event_collection=' . $collectionId . '&seed=abcd1234',
        ];

        foreach ([null, ...array_values(self::STRANGERS)] as $viewerId) {
            if ($viewerId !== null) {
                TestingLogin::asPlayer($browser, $viewerId);
            }

            foreach ([...$urls, ...($viewerId !== null ? ['/en/report/event_puzzle/' . $entryId] : [])] as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString(str_contains($url, '/report/') ? 'Report this puzzle' : 'data-masked-bringer', $content, 'No canary: ' . $url);

                foreach ([self::OWNER, self::OWNER_NAME, 'player/' . $code, '#' . strtoupper($code)] as $trace) {
                    self::assertStringNotContainsString($trace, $content, $url . ' for ' . ($viewerId ?? 'a guest'));
                }
            }
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        $friends = $this->get($browser, $urls[1]);
        self::assertStringContainsString(self::OWNER_NAME, $friends);
        self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $friends);

        EventCollectionSeeding::going($connection, $event, self::OWNER);
        $browser->getCookieJar()->clear();
        self::assertStringContainsString(self::OWNER_NAME, $this->get($browser, $urls[1]), 'The list of participants names her already');
    }

    /**
     * A ranking over time (leagues/ranking.md): the organiser's name only, without a link, a #code or an id - also in the
     * opened lines, the JSON and the embed; her profile is linked for her friend.
     */
    public function testARankingOverTimeLinksHerProfileForTheFriendOnly(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $data = $this->rankingData();
        $data->event('Spring', '2026-03-07 10:00:00', ['Ivy Brook' => ['seconds' => 1700, 'player' => self::OWNER]]);
        $ranking = $data->ranking();
        $page = $data->published($ranking);
        $code = $data->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        $lines = (string) $browser->request('GET', $page)->filter('[data-ranking-rows] turbo-frame')->attr('src');

        foreach ([null, PlayerFixture::PLAYER_WITH_STRIPE, self::FRIEND] as $viewer) {
            $browser->getCookieJar()->clear();

            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ([$page, $lines, '/api/leagues/' . $ranking, '/embed/league/' . $ranking] as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString('Ivy Brook', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, $url);
                self::assertStringNotContainsString('#' . strtoupper($code), $content, $url);

                if ($viewer === self::FRIEND && $url === $lines) {
                    self::assertStringContainsString('/en/player-profile/' . self::OWNER, $content, 'No canary: her friend gets no link');

                    continue;
                }

                self::assertStringNotContainsString(self::OWNER, $content, $url);
            }
        }
    }

    /**
     * Who is who in the live video of an online round (docs/features/online-competitions/venue-parts.md §0, §1): she is
     * in it by the name the organiser typed, as in the official results - without her id, code, picture or name of the
     * profile. Only a holder of a personal link whom she allowed gets the picture; the public watch page never.
     */
    public function testThePeopleOfAnOnlineRoundCarryNothingOfHerProfileButForTheFriend(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE online_round SET video_enabled = true, participants_see_each_other = true WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
        // The fixture's holder of the link blocked her - that would leave her out (BlocklistCanaryTest)
        $database->executeStatement('DELETE FROM user_block');
        $database->executeStatement("UPDATE player SET avatar = 'avatars/private-canary.jpg' WHERE id = :id", ['id' => self::OWNER]);
        $database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => self::OWNER, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new InviteToStudio(
            OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            OnlineRoundsFixture::PARTICIPANT_ANONYMOUS,
            PlayerFixture::PLAYER_ADMIN,
        ));
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        $link = '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people';
        $watch = '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/watch/people';
        // The fixture's holder of the link, PLAYER_REGULAR, is nobody she allowed
        $strangers = $this->get($browser, $link);
        // The watch page reveals nobody, whoever is signed in
        $asGuest = $this->get($browser, $watch);
        TestingLogin::asPlayer($browser, self::FRIEND);
        $asFriend = $this->get($browser, $watch);

        foreach (['link' => $strangers, 'watch, a guest' => $asGuest, 'watch, the friend' => $asFriend] as $read => $content) {
            self::assertStringContainsString('Arthur Anonymous', $content, "$read: she is not in it - no canary.");
            self::assertStringNotContainsString(self::OWNER_NAME, $content, $read);
            self::assertStringNotContainsStringIgnoringCase(self::OWNER, $content, $read);
            self::assertStringNotContainsStringIgnoringCase('"' . $code . '"', $content, $read);
            self::assertStringNotContainsString('private-canary', $content, $read);
        }

        $database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => self::FRIEND, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        self::assertStringContainsString('private-canary', $this->get($browser, $link), 'Her friend does not get the picture - no canary.');
    }

    /**
     * Named as a partner at the online venue's door (venue-parts.md §9): the guest reads only what they typed, the hosts and
     * - once a host put them together - the guest's own competition page the organiser's name; never anything of her profile
     */
    public function testTheCheckInWithHerAsAPartnerCarriesNothingOfHerProfile(): void
    {
        $browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        $database = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        OnlineVenueScene::build($database, $bus);
        $pairs = OnlineVenueScene::addTeamRound($database, $bus);
        $participantId = OnlineVenueScene::addParticipant($database, 'Ivy Brook');
        OnlineVenueScene::link($database, $participantId, self::OWNER, ParticipantLinkMethod::Organiser);
        $database->executeStatement("UPDATE player SET avatar = 'avatars/private-canary.jpg' WHERE id = :id", ['id' => self::OWNER]);
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);

        $browser->request('POST', '/en/play/' . OnlineVenueScene::SLUG, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'name' => 'Arthur Anonymous',
            'passcode' => OnlineVenueScene::PASSCODE,
            'teams' => [$pairs => ['members' => [['name' => 'ivy brook']], 'name' => '']],
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN,
        ]);
        self::assertResponseStatusCodeSame(303);
        $browser->followRedirect();
        $pages = ['compete, to confirm' => (string) $browser->getResponse()->getContent()];
        $read = '/api/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS . '/partners';
        $pages['partners, to confirm'] = $this->get($browser, $read);

        foreach ($pages as $page => $content) {
            self::assertStringNotContainsString('Ivy Brook', html_entity_decode($content), $page . ': the spelling of the list tells that she is on it');
        }

        $requestId = $database->fetchOne('SELECT id FROM online_check_in_request');
        self::assertIsString($requestId);
        TestingLogin::asPlayer($browser, self::FRIEND);
        $attendance = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance';
        $pages['attendance'] = $this->get($browser, $attendance);
        self::assertStringContainsString('data-venue-confirm-as="' . $participantId . '"', $pages['attendance'], 'The hosts are not asked about her - no canary.');
        $browser->request('POST', $attendance . '/' . $requestId . '/partners', [
            '_token' => 'csrf-token',
            'decision' => 'yes',
            'partners' => [$pairs => [$participantId]],
        ]);
        self::assertResponseStatusCodeSame(303);
        $browser->getCookieJar()->clear();
        $pages['partners'] = $this->get($browser, $read);
        $pages['compete'] = $this->get($browser, '/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS);

        foreach ($pages as $page => $content) {
            // The lines a panel draws travel in an attribute, every space written as an entity
            $content = html_entity_decode($content);
            self::assertStringContainsStringIgnoringCase('Ivy Brook', $content, $page . ': no canary.');
            self::assertStringNotContainsString(self::OWNER_NAME, $content, $page);
            self::assertStringNotContainsStringIgnoringCase(self::OWNER, $content, $page);
            self::assertStringNotContainsStringIgnoringCase('#' . $code, $content, $page);
            self::assertStringNotContainsString('private-canary', $content, $page);
        }
    }

    /**
     * A private player's time-lapse video (venue.md §5 "Watching"): even shared, it is on no results page and no watch
     * page for a stranger or a guest - only for the friend she allowed
     */
    public function testHerTimelapseVideoIsOnlyForTheFriend(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        try {
            $browser = self::createClient();
            self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_participant SET player_id = :owner WHERE id = :id', ['owner' => self::OWNER, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
            $videoId = OnlineTimelapseScene::seed(self::getContainer());

            TestingLogin::asPlayer($browser, self::FRIEND);
            $browser->request('GET', OnlineTimelapseScene::RESULTS_PAGE);
            self::assertStringContainsString(OnlineTimelapseScene::watchPage($videoId), (string) $browser->getResponse()->getContent(), 'The friend is shown no video - the canary proves nothing.');
            $browser->request('GET', OnlineTimelapseScene::watchPage($videoId));
            self::assertResponseIsSuccessful();

            foreach (self::STRANGERS as $who => $stranger) {
                TestingLogin::asPlayer($browser, $stranger);
                $browser->request('GET', OnlineTimelapseScene::RESULTS_PAGE);
                self::assertResponseIsSuccessful();
                self::assertStringNotContainsString($videoId, (string) $browser->getResponse()->getContent(), sprintf('The %s is shown the time-lapse of a private player.', $who));
                $browser->request('GET', OnlineTimelapseScene::watchPage($videoId));
                self::assertResponseStatusCodeSame(404);
            }

            $browser->getCookieJar()->clear();
            $browser->request('GET', OnlineTimelapseScene::RESULTS_PAGE);
            self::assertStringNotContainsString($videoId, (string) $browser->getResponse()->getContent(), 'A guest is shown the time-lapse of a private player.');
            $browser->request('GET', OnlineTimelapseScene::watchPage($videoId));
            self::assertResponseStatusCodeSame(404);
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * A private player's accepted unofficial result (venue-parts.md §5): on the round's results page as "Private
     * puzzler" for everybody but the friend she allowed - not even the name she sent it under
     */
    public function testHerUnofficialResultIsMaskedButForTheFriend(): void
    {
        $browser = self::createClient();
        UnofficialResultsScene::seed(self::getContainer()->get(Connection::class), [self::OWNER_NAME], playerId: self::OWNER);

        $this->assertOnlyTheFriendSees($browser, UnofficialResultsScene::RESULTS_PAGE, self::OWNER_NAME);
        $browser->getCookieJar()->clear();
        $this->assertOnlyTheFriendSees($browser, UnofficialResultsScene::RESULTS_PAGE, 'data-player-card="' . self::HER_CARD . '"');
        $browser->getCookieJar()->clear();
        $content = $this->get($browser, UnofficialResultsScene::RESULTS_PAGE);
        self::assertStringContainsString('data-unofficial-result', $content, 'The masked row is still listed.');
        self::assertStringNotContainsString(self::OWNER, $content, 'The masked row carries her id.');
    }

    /**
     * "Find results with you" (docs/features/pairs-and-teams/guest-claims.md): a private player's guests are offered
     * only to the people on her allow list - for anybody else she is not there, and her preview is not found.
     */
    public function testAPrivatePlayersGuestsAreOfferedOnlyToHerAllowList(): void
    {
        $browser = self::createClient();
        // Jane saved pairs with "Michael" (her friend's first name) and "John" (a stranger's)
        foreach ([['Michael', '01:00:00'], ['John', '01:10:00']] as [$guest, $time]) {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\AddPuzzleSolvingTime(
                timeId: Uuid::uuid7(),
                userId: PlayerFixture::PLAYER_PRIVATE_USER_ID,
                puzzleId: PuzzleFixture::PUZZLE_1500_01,
                competitionId: null,
                time: $time,
                comment: null,
                finishedPuzzlesPhoto: null,
                groupPlayers: [$guest],
                finishedAt: null,
                firstAttempt: false,
                unboxed: false,
            ));
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        $browser->request('GET', '/en/pairs-and-teams/find-me?person=' . urlencode('#player2'));
        self::assertStringContainsString(self::OWNER_NAME, (string) $browser->getResponse()->getContent(), 'No canary: her guest is not offered to her friend.');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/pairs-and-teams/find-me?person=' . urlencode('#player2'));
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::OWNER_NAME, $content, 'A private player is offered to somebody not on her allow list.');
        self::assertStringNotContainsString(self::OWNER, $content, 'A private player\'s id is on the page of somebody not on her allow list.');
        $browser->request('GET', '/en/pairs-and-teams/find-me/' . self::OWNER . '?guest=' . urlencode('g:john'));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Giveaways of an online event (venue-parts.md §6): a private winner keeps the name the event's list has (as the
     * official results show it) and nothing of the profile - no link, no id - except for the friend on the allow list
     */
    public function testAPrivateGiveawayWinnerIsMasked(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $participant = OnlineGiveawaysScene::person($database, 'Listed As Jane', self::OWNER);
        OnlineGiveawaysScene::seed($database, participantId: $participant);

        foreach ([null, ...array_values(self::STRANGERS)] as $viewer) {
            $browser->getCookieJar()->clear();

            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ([OnlineGiveawaysScene::EVENT_PAGE, OnlineGiveawaysScene::RESULTS_PAGE] as $page) {
                // The giveaways' own section: the event page's list of connected participants is its own surface
                $section = $this->giveawaysSection($browser, $page);
                self::assertStringContainsString('Listed As Jane', $section, "{$page}: the winner is listed by the event's name");
                self::assertStringNotContainsString(self::OWNER, $section, "{$page}: a private winner's profile is given away to " . ($viewer ?? 'a guest'));
                self::assertStringNotContainsString(self::OWNER_NAME, $section);
            }
        }

        TestingLogin::asPlayer($browser, self::FRIEND);
        $section = $this->giveawaysSection($browser, OnlineGiveawaysScene::RESULTS_PAGE);
        self::assertStringContainsString('/en/player-profile/' . self::OWNER, $section);
        self::assertStringNotContainsString('data-player-card', $section, 'A name somebody only picked from the list opens no card.');
        $database->executeStatement("UPDATE competition_participant SET connected_via = 'organiser' WHERE id = :id", ['id' => $participant]);
        self::assertStringContainsString('data-player-card="' . self::HER_CARD . '"', $this->giveawaysSection($browser, OnlineGiveawaysScene::RESULTS_PAGE), 'The friend gets the profile link and the card - else the canary proves nothing');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    private function giveawaysSection(KernelBrowser $browser, string $url): string
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $section = $crawler->filter('[data-online-giveaways]');
        self::assertCount(1, $section, "{$url}: no giveaways section - it is no canary");

        return $section->outerHtml();
    }

    /**
     * The online venue's stage (venue-parts.md §3): a private host is on it like anybody - by a random hall id only,
     * never their id, name or code; who they are comes from `people`, which masks them (OnlinePeople).
     */
    public function testTheStageCarriesNothingOfAPrivateHost(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        OnlineStageScene::seed(self::getContainer(), self::OWNER);

        foreach ([OnlineStageScene::READ, OnlineStageScene::READ_GUEST] as $read) {
            $browser->request('GET', $read);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('"speaker":{"kind":"host"', $content, "{$read}: no host on the stage - it is no canary.");

            foreach ([self::OWNER, self::OWNER_NAME, 'player2', '_player'] as $needle) {
                self::assertStringNotContainsStringIgnoringCase($needle, $content, "{$read}: {$needle}");
            }
        }
    }

    /**
     * A private puzzler still solving while a host is on the Stage: the Stage has no Live scene since A0 (venue-parts.md
     * §3 "As built: A0"), so its answer carries no puzzle camera at all - nor their player id, name or code. The
     * Broadcast's Live (B) brings its own case
     */
    public function testTheStageCarriesNothingOfAPrivatePuzzlerStillSolving(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        OnlineStageScene::seed(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        OnlineStageScene::live(self::getContainer(), PlayerFixture::PLAYER_ADMIN, self::OWNER);

        $browser->request('GET', OnlineStageScene::READ);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('"live":true', $content, 'the host is not on the stage - it is no canary.');
        self::assertStringNotContainsString('"wall"', $content);

        foreach ([self::OWNER, self::OWNER_NAME, 'player2', '_player', OnlineRoundsFixture::PARTICIPANT_ANONYMOUS] as $needle) {
            self::assertStringNotContainsStringIgnoringCase($needle, $content, $needle);
        }
    }

    /**
     * A private player on the stage as a guest (venue-parts.md §3 "People on the stage"): by their participant row and
     * random video number only - never their player id, name or code
     */
    public function testTheStageCarriesNothingOfAPrivateGuest(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        OnlineStageScene::seed(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        OnlineStageScene::standGuest(self::getContainer(), PlayerFixture::PLAYER_ADMIN, self::OWNER);

        // READ's player blocked the private player (UserBlockFixture): nothing of the guest there at all
        foreach ([OnlineStageScene::READ_GUEST => true, OnlineStageScene::READ => false] as $read => $shown) {
            $browser->request('GET', $read);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertSame($shown, str_contains($content, OnlineStageScene::GUEST_VIDEO), "{$read}: " . ($shown ? 'nobody on the stage - it is no canary.' : 'the blocker sees the guest'));

            foreach ([self::OWNER, self::OWNER_NAME, 'player2', '_player', '_guestPlayers'] as $needle) {
                self::assertStringNotContainsStringIgnoringCase($needle, $content, "{$read}: {$needle}");
            }
        }
    }

    /**
     * "Watch the stage" (venue-parts.md §3 "As built: S"), the page anybody opens: a private player standing on the stage
     * and her result beside it carry the name the organiser typed - never her name, id, code or picture, also not for
     * her friend (a public page reveals nobody)
     */
    public function testWatchTheStageCarriesNothingOfAPrivatePlayer(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $database->executeStatement("UPDATE player SET avatar = 'avatars/private-canary.jpg' WHERE id = :id", ['id' => self::OWNER]);
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        StageWatchScene::open($container, PlayerFixture::PLAYER_ADMIN);
        $read = function () use ($browser, $container): string {
            $container->get(OnlinePeopleDirectory::class)->forget(OnlineStageScene::COMPETITION);
            OnlineStageScene::forget($container);
            $content = $this->get($browser, StageWatchScene::PAGE);

            foreach ([StageWatchScene::STATE, StageWatchScene::PEOPLE] as $url) {
                $content .= $this->get($browser, $url);
            }

            return $content;
        };
        $checked = function (string $content, string $canary, string $what) use ($code): void {
            self::assertStringContainsString($canary, $content, "{$what}: not in it - no canary.");

            foreach ([self::OWNER, self::OWNER_NAME, '"' . $code . '"', 'private-canary'] as $needle) {
                self::assertStringNotContainsStringIgnoringCase($needle, $content, "{$what}: {$needle}");
            }
        };

        // She stands on the stage (Nora's participant row)
        OnlineStageScene::standGuest($container, PlayerFixture::PLAYER_ADMIN, self::OWNER);
        $checked($read(), 'Nora Notoken', 'a guest, her on the stage');
        TestingLogin::asPlayer($browser, self::FRIEND);
        $checked($read(), 'Nora Notoken', 'her friend, her on the stage');
        $browser->getCookieJar()->clear();

        // Her official result beside it (Olivia's participant row)
        $database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => self::OWNER, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        OnlineStageScene::live($container, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_ADMIN);
        $checked($read(), 'Olivia Online', 'a guest, her result');
        TestingLogin::asPlayer($browser, self::FRIEND);
        $checked($read(), 'Olivia Online', 'her friend, her result');
    }

    /**
     * The Broadcast's program page for OBS (venue-parts.md §3 "As built: B"): her puzzle camera on its Live wall - she
     * agreed to the broadcast - and its people name her under the event's name only, with no card, id, code or picture
     */
    public function testTheProgramPageCarriesNothingOfAPrivatePlayer(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $competition = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
        $database->executeStatement('UPDATE competition_participant SET player_id = :owner WHERE id = :id', ['owner' => self::OWNER, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $database->executeStatement("UPDATE player SET avatar = 'avatars/private-owner.jpg' WHERE id = :id", ['id' => self::OWNER]);
        $database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => $competition]);
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00', stopwatch_stopped_at = NULL WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $database->executeStatement('UPDATE online_round SET video_enabled = true, participants_see_each_other = true WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget($competition);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $bus->dispatch(new \SpeedPuzzling\Web\Message\ChangeOnlineStageSettings($competition, PlayerFixture::PLAYER_ADMIN, \SpeedPuzzling\Web\Value\StageSwitch::Broadcast, true));
        $link = \SpeedPuzzling\Web\Value\BroadcastLinkToken::generate();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\RegenerateProgramToken($competition, PlayerFixture::PLAYER_ADMIN, $link->hash));
        // She agreed to the broadcast after it was turned on (the consent line on her card)
        $atMs = \SpeedPuzzling\Web\Value\RoundClock::milliseconds(TestClock::now()) + 1_000;
        $database->insert('online_entry_event', ['id' => \Ramsey\Uuid\Uuid::uuid7()->toString(), 'online_entry_id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED, 'device_id' => 'device-program', 'type' => 'consent.given', 'client_ms' => $atMs, 'received_at_ms' => $atMs, 'payload' => '{"broadcast": true}']);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('POST', '/en/online-competitions/' . $competition . '/broadcast/act', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_REFERER' => 'http://localhost/', 'HTTP_X_CSRF_TOKEN' => 'csrf-token'], content: '{"act":"scene","scene":"live","version":0,"day":"hall:' . $competition . ':2026-10-14"}');
        self::assertResponseIsSuccessful();
        // On air - off air the program shows only its neutral frame
        $director = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($director);
        $version = $director['version'] ?? 0;
        self::assertIsInt($version);
        $browser->request('POST', '/en/online-competitions/' . $competition . '/broadcast/act', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_REFERER' => 'http://localhost/', 'HTTP_X_CSRF_TOKEN' => 'csrf-token'], content: '{"act":"go_live","version":' . $version . ',"day":"hall:' . $competition . ':2026-10-14"}');
        self::assertResponseIsSuccessful();
        $browser->getCookieJar()->clear();
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);

        $browser->request('GET', '/program/' . $link->token . '/state');
        self::assertResponseIsSuccessful();
        $state = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(OnlineRoundsFixture::PARTICIPANT_CONNECTED, $state, 'Her camera is not on the wall - no canary.');
        $browser->request('GET', '/program/' . $link->token . '/people');
        self::assertResponseIsSuccessful();
        $people = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Olivia Online', $people, 'Not named under the event\'s name - no canary.');
        self::assertStringContainsString('"card":false', $people, 'a masked row opens no card');

        foreach (['state' => $state, 'people' => $people] as $surface => $content) {
            self::assertStringNotContainsString(self::OWNER_NAME, $content, $surface);
            self::assertStringNotContainsString(self::OWNER, $content, $surface);
            self::assertStringNotContainsStringIgnoringCase('"' . $code . '"', $content, $surface);
            self::assertStringNotContainsStringIgnoringCase('#' . $code, $content, $surface);
            self::assertStringNotContainsString('private-owner.jpg', $content, $surface);
        }
    }

    /**
     * "Watch the broadcast" (venue-parts.md §3 "As built: B"), the page anybody opens beside the organiser's stream: her
     * result in its live results carries the name the organiser typed - never her name, id, code or picture, also not
     * for her friend (a public page reveals nobody)
     */
    public function testWatchTheBroadcastCarriesNothingOfAPrivatePlayer(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $database->executeStatement("UPDATE player SET avatar = 'avatars/private-canary.jpg' WHERE id = :id", ['id' => self::OWNER]);
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        BroadcastWatchScene::open($container, PlayerFixture::PLAYER_ADMIN);
        $database->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => self::OWNER, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        OnlineStageScene::live($container, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_ADMIN);

        foreach ([null, self::FRIEND] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $container->get(OnlinePeopleDirectory::class)->forget(OnlineStageScene::COMPETITION);
            OnlineStageScene::forget($container);
            $content = $this->get($browser, BroadcastWatchScene::PAGE) . $this->get($browser, BroadcastWatchScene::STATE);
            $what = $viewer === null ? 'a guest' : 'her friend';
            self::assertStringContainsString('Olivia Online', $content, "{$what}: not in it - no canary.");

            foreach ([self::OWNER, self::OWNER_NAME, '"' . $code . '"', 'private-canary'] as $needle) {
                self::assertStringNotContainsStringIgnoringCase($needle, $content, "{$what}: {$needle}");
            }
        }
    }

    /**
     * A commentator seat of a private host (venue-parts.md §3 "As built: B" B3): never named by her own name on a stream -
     * the seat needs a name the director types, the program and the seat's page carry only that one
     */
    public function testAPrivateHostsCommentatorSeatCarriesOnlyTheNameTheDirectorGave(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $competition = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
        $day = 'hall:' . $competition . ':2026-10-14';
        $database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => $competition]);
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 13:00:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $database->insert('live_video_host', ['id' => \Ramsey\Uuid\Uuid::uuid7()->toString(), 'public_id' => '0f1e2d3c4b5a6978', 'created_at' => TestClock::now()->format('Y-m-d H:i:s'), 'competition_id' => $competition, 'player_id' => self::OWNER]);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget($competition);
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $bus->dispatch(new \SpeedPuzzling\Web\Message\ChangeOnlineStageSettings($competition, PlayerFixture::PLAYER_ADMIN, \SpeedPuzzling\Web\Value\StageSwitch::Broadcast, true));
        $link = \SpeedPuzzling\Web\Value\BroadcastLinkToken::generate();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\RegenerateProgramToken($competition, PlayerFixture::PLAYER_ADMIN, $link->hash));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $post = function (string $path, string $body) use ($browser, $competition): array {
            $browser->request('POST', '/en/online-competitions/' . $competition . '/broadcast/' . $path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_REFERER' => 'http://localhost/', 'HTTP_X_CSRF_TOKEN' => 'csrf-token'], content: $body);
            $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($answer);

            return $answer;
        };

        // Her own name is never taken for the stream: no seat without a name typed
        self::assertSame('seat_label_missing', $post('add-seat', '{"day":"' . $day . '","host":"' . self::OWNER . '"}')['error'] ?? null);
        $added = $post('add-seat', '{"day":"' . $day . '","host":"' . self::OWNER . '","label":"Guest commentator"}');
        self::assertResponseIsSuccessful();
        $state = $added['state'] ?? null;
        self::assertIsArray($state);
        $seats = is_array($state['seats'] ?? null) ? ($state['seats']['list'] ?? null) : null;
        self::assertIsArray($seats);
        self::assertIsArray($seats[0] ?? null);
        $seatId = $seats[0]['id'] ?? null;
        self::assertIsString($seatId);
        $live = $post('act', '{"act":"go_live","version":' . (is_int($state['version'] ?? null) ? $state['version'] : 0) . ',"day":"' . $day . '"}');
        $post('act', '{"act":"seat_on","version":' . (is_int($live['version'] ?? null) ? $live['version'] : 0) . ',"day":"' . $day . '","seatId":"' . $seatId . '"}');
        self::assertResponseIsSuccessful();
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        $browser->getCookieJar()->clear();

        $browser->request('GET', '/program/' . $link->token . '/state');
        self::assertResponseIsSuccessful();
        $program = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Guest commentator', $program, 'The seat is not on the program - no canary.');
        $browser->request('GET', '/program/' . $link->token . '/people');
        $people = (string) $browser->getResponse()->getContent();

        foreach (['program' => $program, 'people' => $people] as $surface => $content) {
            self::assertStringNotContainsString(self::OWNER_NAME, $content, $surface);
            self::assertStringNotContainsString(self::OWNER, $content, $surface);
            self::assertStringNotContainsStringIgnoringCase('#' . $code, $content, $surface);
        }
    }

    /**
     * The tier of a private player has a name for those who may see the profile, never a number: no card, for the friend and
     * for herself neither
     */
    public function testAPrivatePlayersSkillTierHasNoCard(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "INSERT INTO player_skill (id, player_id, pieces_count, skill_score, skill_tier, skill_percentile, confidence, qualifying_puzzles_count, computed_at)
             VALUES (gen_random_uuid(), :id, 500, 0.8, 5, 87.64, 'high', 12, " . TestClock::SQL_NOW . ')',
            ['id' => self::OWNER],
        );
        $url = '/en/skill-tier/card/' . self::OWNER;

        foreach ([PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE, self::FRIEND, self::OWNER] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'player-card']);
            $card = (string) $browser->getResponse()->getContent();
            self::assertResponseStatusCodeSame(404, $viewer);
            self::assertDoesNotMatchRegularExpression('/12\.4|87\.6|Expert|' . self::OWNER_NAME . '/', $card);

            $profile = $this->get($browser, '/en/player-profile/' . self::OWNER);
            self::assertStringNotContainsString($url, $profile);
            self::assertStringNotContainsString('Top 12.4%', $profile);
        }

        $database->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::OWNER]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertStringContainsString('Top 12.4%', $this->get($browser, $url, ['HTTP_TURBO_FRAME' => 'player-card']), 'No canary: a public player has no card.');
    }

    /**
     * What waits for a moderator on a puzzle: its page and its window; the form of "Suggest a change" says that
     * something waits, never whose it is. Who suggested it follows their profile's setting - only moderators see everybody.
     */
    public function testTheWaitingListNamesHerToTheFriendHerselfAndModeratorsOnly(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        foreach (['puzzle_change_request' => PuzzleReportFixture::CHANGE_REQUEST_PENDING, 'puzzle_merge_request' => PuzzleReportFixture::MERGE_REQUEST_PENDING] as $table => $id) {
            $database->executeStatement("UPDATE {$table} SET reporter_id = :owner WHERE id = :id", ['owner' => self::OWNER, 'id' => $id]);
        }
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);

        $list = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '/pending-proposals';
        $window = ['HTTP_TURBO_FRAME' => 'modal-frame'];
        $surfaces = [
            'page' => [$list, []],
            'window' => [$list, $window],
        ];

        foreach ($surfaces as $surface => [$url, $server]) {
            TestingLogin::asPlayer($browser, self::STRANGERS['member']);
            $content = $this->get($browser, $url, $server);
            self::assertStringNotContainsString(self::OWNER_NAME, $content, "The {$surface} names a private player to a stranger.");
            self::assertStringNotContainsString(self::OWNER, $content, "The {$surface} carries the private player's id.");
            self::assertStringNotContainsStringIgnoringCase('#' . $code, $content, "The {$surface} carries the private player's code.");
            self::assertSame(2, substr_count($content, 'Hidden Puzzler'), "The {$surface} does not list both suggestions - no canary.");

            foreach (['friend' => self::FRIEND, 'herself' => self::OWNER, 'moderator' => PlayerFixture::PLAYER_ADMIN] as $who => $viewer) {
                TestingLogin::asPlayer($browser, $viewer);
                $content = (string) preg_replace('/\s+/', ' ', $this->get($browser, $url, $server));
                self::assertSame(2, substr_count($content, 'Reported by: ' . self::OWNER_NAME), "The {$surface} does not name her to: {$who}.");
            }
        }

        foreach ([self::STRANGERS['member'], self::FRIEND, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);
            $form = $this->get($browser, '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '/suggest-change', $window);
            self::assertStringContainsString('We are checking whether this is the same puzzle', $form, 'The form does not say that a report waits - no canary.');
            self::assertStringNotContainsString(self::OWNER_NAME, $form);
            self::assertStringNotContainsString(self::OWNER, $form);
        }
    }

    /**
     * Whom a player lent a puzzle to and borrowed one from (docs/features/collections/loan-names.md): with her on the other side
     * the row and the lending list say "Lent" and "Borrowed", as of somebody who deleted their account
     */
    public function testSomebodyElsesLoansNameHerToTheFriendOnly(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $lender = PlayerFixture::PLAYER_WITH_STRIPE;
        $database->update('player', ['lend_borrow_list_visibility' => 'public', 'unsolved_puzzles_visibility' => 'public'], ['id' => $lender]);
        $database->update('lent_puzzle', ['current_holder_player_id' => self::OWNER, 'puzzle_id' => PuzzleFixture::PUZZLE_1000_03], ['id' => LentPuzzleFixture::LENT_04]);
        $database->update('lent_puzzle', ['owner_player_id' => self::OWNER, 'puzzle_id' => PuzzleFixture::PUZZLE_300], ['id' => LentPuzzleFixture::LENT_06]);
        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
        self::assertIsString($code);
        $pages = ['/en/collection/' . CollectionFixture::COLLECTION_PUBLIC, '/en/unsolved-puzzles/' . $lender, '/en/lend-borrow-list/' . $lender];

        foreach (['guest' => null, 'member' => PlayerFixture::PLAYER_ADMIN, 'player' => PlayerFixture::PLAYER_REGULAR] as $who => $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($pages as $url) {
                $content = $this->get($browser, $url);
                self::assertStringNotContainsString(self::OWNER_NAME, $content, "{$who}, {$url}");
                self::assertStringNotContainsString(self::OWNER, $content, "{$who}, {$url}");
                self::assertStringNotContainsStringIgnoringCase('#' . $code, $content, "{$who}, {$url}");

                if (CollectionListAnswers::areFetchedBy($url)) {
                    $answers = CollectionListAnswers::everything($browser, $url, [PuzzleFixture::PUZZLE_1000_03, PuzzleFixture::PUZZLE_300]);
                    self::assertStringContainsString(PuzzleFixture::PUZZLE_1000_03, $answers, "{$who}, {$url}");

                    foreach ([self::OWNER_NAME, self::OWNER, $code] as $hers) {
                        self::assertStringNotContainsStringIgnoringCase($hers, $answers, "{$who}, what {$url} fetches");
                    }
                }
            }
        }

        foreach (['friend' => self::FRIEND, 'the lender' => $lender] as $who => $viewer) {
            TestingLogin::asPlayer($browser, $viewer);

            foreach ($pages as $url) {
                $content = $this->get($browser, $url);
                self::assertStringContainsString('Lent to ' . self::OWNER_NAME, $content, "No canary: {$who}, {$url}");
                self::assertStringContainsString('From ' . self::OWNER_NAME, $content, "No canary: {$who}, {$url}");

                if (CollectionListAnswers::areFetchedBy($url)) {
                    $browser->request('GET', CollectionListAnswers::address($url) . '/data.json');
                    self::assertStringContainsStringIgnoringCase(self::OWNER_NAME, (string) $browser->getResponse()->getContent(), "No canary: {$who}, the data of {$url}");
                }
            }
        }
    }

    /**
     * The card of a round on the lock screen, read by whoever holds the partner's phone
     */
    public function testTheCardOfARoundNeverNamesHer(): void
    {
        self::createClient();
        $this->pairInARound(PlayerFixture::PLAYER_REGULAR, self::OWNER, self::OWNER_NAME);
        $said = $this->everythingTheRoundCardSaysTo(PlayerFixture::PLAYER_REGULAR);

        self::assertStringNotContainsString(self::OWNER_NAME, $said);
        self::assertStringNotContainsString(self::OWNER, $said);
    }

    /**
     * The people of a stopwatch (docs/features/stopwatch.md "Together"): who prepares one with her reads her code, hat and glasses,
     * in the list and in what the window offers - the friend her name
     */
    public function testThePeopleOfAStopwatchNameHerForTheFriendOnly(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $database = self::getContainer()->get(Connection::class);
            $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
            self::assertIsString($code);

            foreach ([...self::STRANGERS, 'friend' => self::FRIEND] as $who => $viewer) {
                $userId = $database->fetchOne('SELECT user_id FROM player WHERE id = :id', ['id' => $viewer]);
                self::assertIsString($userId);
                $stopwatchId = Uuid::uuid7();
                self::getContainer()->get(MessageBusInterface::class)->dispatch(new PrepareStopwatch($stopwatchId, $userId, null, ['#' . $code]));
                $database->executeStatement('UPDATE player SET favorite_players = :people WHERE id = :id', ['people' => json_encode([self::OWNER]), 'id' => $viewer]);
                TestingLogin::asPlayer($browser, $viewer);

                foreach (
                    [
                        'the list' => '/en/stopwatch-people/' . $stopwatchId,
                        'the window' => '/en/stopwatch-people/new',
                        'under the clock' => '/en/stopwatch/' . $stopwatchId,
                        'among the other stopwatches' => '/en/stopwatch?new=1',
                    ] as $surface => $address
                ) {
                    $html = $this->get($browser, $address);
                    self::assertStringContainsString($who === 'friend' ? self::OWNER_NAME : '#' . strtoupper($code), $html, "{$surface}, {$who}: she is not there - no canary.");

                    if ($who !== 'friend') {
                        self::assertStringNotContainsString(self::OWNER_NAME, $html, "{$surface}, {$who}");
                        self::assertStringNotContainsString(self::OWNER, $html, "{$surface}, {$who}: her id");
                    }
                }

                // The line under the saved result
                $timeId = Uuid::uuid7();
                self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleSolvingTime(timeId: $timeId, userId: $userId, puzzleId: PuzzleFixture::PUZZLE_1500_01, competitionId: null, time: '03:21:0' . strlen((string) $who) % 10, comment: null, finishedPuzzlesPhoto: null, groupPlayers: ['#' . $code], finishedAt: null, firstAttempt: false, unboxed: false, createdVia: SolvingTimeSource::Stopwatch));
                $line = $browser->request('GET', '/en/time-added/' . $timeId)->filter('[data-testid="result-counts-for"]')->text();
                self::assertStringContainsString($who === 'friend' ? self::OWNER_NAME : 'Hidden Puzzler', $line, 'as among the people of the result right above');
                self::assertStringNotContainsString($who === 'friend' ? 'Hidden Puzzler' : strtoupper($code), $line);
            }
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * A stopwatch to join (docs/features/stopwatch.md "Joining"): she shows the code herself, so it says who starts - without her face
     * and her id. On the list of somebody else nobody is named
     */
    public function testHerStopwatchToJoinShowsNoFace(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $browser->disableReboot();
            $database = self::getContainer()->get(Connection::class);
            $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
            self::assertIsString($code);
            $database->executeStatement("UPDATE player SET avatar = 'avatars/her-face.jpg' WHERE id = :id", ['id' => self::OWNER]);
            [, $hers] = $this->stopwatchToJoin(self::OWNER);
            [, $amongOthers] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR, ['#' . $code]);

            foreach ([...self::STRANGERS, 'friend' => self::FRIEND] as $who => $viewer) {
                TestingLogin::asPlayer($browser, $viewer);
                $html = $this->get($browser, '/s/' . $hers);
                self::assertStringContainsString(self::OWNER_NAME, $html, $who);
                self::assertSame($who === 'friend', str_contains($html, 'her-face'), $who);

                if ($who !== 'friend') {
                    self::assertStringNotContainsString(self::OWNER, $html, $who);
                }

                $html = $this->get($browser, '/s/' . $amongOthers);
                self::assertStringContainsString('2 at the table', $html, "{$who}: she is not on it - no canary.");
                self::assertStringNotContainsString(self::OWNER_NAME, $html, $who);
                self::assertStringNotContainsString('#' . strtoupper($code), $html, $who);
            }
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * One clock on several phones (docs/features/stopwatch.md "The same clock"): who joined saves the result for all, the friend with her
     * in it. A stranger gets no form, and the page they are led to has not even her code
     */
    public function testTheFormOfASharedClockHasHerForTheFriendOnly(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'everybody');

        try {
            $browser = self::createClient();
            $browser->disableReboot();
            $code = self::getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
            self::assertIsString($code);

            foreach ([...self::STRANGERS, 'friend' => self::FRIEND] as $who => $viewer) {
                $owner = $viewer === PlayerFixture::PLAYER_ADMIN ? PlayerFixture::PLAYER_WITH_STRIPE : PlayerFixture::PLAYER_ADMIN;
                $id = $this->stopwatchOnPhones($owner, [self::OWNER, $viewer]);
                $user = self::getContainer()->get(Connection::class)->fetchOne('SELECT user_id FROM player WHERE id = ?', [$owner]);
                self::assertIsString($user);
                self::getContainer()->get(MessageBusInterface::class)->dispatch(new StartStopwatch(Uuid::fromString($id), $user, null, 60_000));
                TestingLogin::asPlayer($browser, $viewer);
                $browser->request('GET', '/en/save-stopwatch/' . $id);

                // A stranger gets no form at all: without her it would be a wrong result, so the owner saves
                if ($who !== 'friend') {
                    self::assertResponseRedirects('/en/stopwatch/' . $id, message: (string) $who);
                    $browser->followRedirect();
                }

                self::assertResponseIsSuccessful();
                self::assertSame($who === 'friend', str_contains((string) $browser->getResponse()->getContent(), '#' . strtoupper($code)), (string) $who);

                // Stopped and saved by her: in the row, in what the script is given, in the window, in the list of stopwatches and in the message
                $pages = $this->pagesAfterStopAndSavingBy($browser, self::OWNER, $id);

                foreach ($who === 'friend' ? [] : $pages as $address => $content) {
                    self::assertDoesNotMatchRegularExpression('/#' . $code . '\b|\/@?' . $code . '\b/i', $content, "{$who}: {$address}");
                    self::assertStringNotContainsString(self::OWNER, $content, "{$who}: {$address}");
                }

                self::assertSame($who === 'friend', str_contains($pages['/en/stopwatch/' . $id], self::OWNER_NAME), (string) $who);
                self::assertSame($who === 'friend', str_contains($pages['saved: /en/save-stopwatch/' . $id], self::OWNER_NAME . ' saved it already.'), (string) $who);

                // Who owns the stopwatch reads her code on their own list, also when she came by the code: never her name or the way to her
                TestingLogin::asPlayer($browser, $owner);
                $browser->request('GET', '/en/stopwatch/' . $id);
                $content = (string) $browser->getResponse()->getContent();
                self::assertStringContainsString('#' . strtoupper($code), $content, "{$who}: its owner");
                self::assertStringNotContainsString(self::OWNER_NAME, $content, "{$who}: its owner");
                self::assertStringNotContainsString(self::OWNER, $content, "{$who}: its owner");
            }
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * Everybody at their own pace (docs/features/stopwatch.md "Own pace"): beside her at the table she is another puzzler, with the time
     * her clock stands at. The friend reads her name
     */
    public function testAmongTheOthersAtTheirPaceSheIsAnotherPuzzler(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $browser->disableReboot();
            $code = self::getContainer()->get(Connection::class)->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::OWNER]);
            self::assertIsString($code);

            foreach ([...self::STRANGERS, 'friend' => self::FRIEND] as $who => $viewer) {
                $owner = $viewer === PlayerFixture::PLAYER_ADMIN ? PlayerFixture::PLAYER_WITH_STRIPE : PlayerFixture::PLAYER_ADMIN;
                $id = $this->stopwatchForEach($owner, [self::OWNER, $viewer]);
                TestingLogin::asPlayer($browser, $viewer);
                $html = $this->othersOnTheirPace($browser, $id);

                self::assertSame($who === 'friend', str_contains($html, self::OWNER_NAME), (string) $who);
                self::assertSame($who !== 'friend', str_contains($html, 'another puzzler'), (string) $who);

                if ($who !== 'friend') {
                    self::assertStringNotContainsString(self::OWNER, $html, $who);
                    self::assertStringNotContainsString(strtoupper($code), $html, $who);
                }
            }
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * "Eva wants to puzzle with you" (docs/features/stopwatch.md "The invitation"): she asks herself, so it says who - with hat and
     * glasses, without her id. On the shelf nobody has a face
     */
    public function testHerInvitationNamesHerWithoutAFace(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $browser->disableReboot();
            $database = self::getContainer()->get(Connection::class);
            $database->executeStatement("UPDATE player SET avatar = 'avatars/her-face.jpg' WHERE id = :id", ['id' => self::OWNER]);

            foreach ([...self::STRANGERS, 'friend' => self::FRIEND] as $who => $viewer) {
                $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $viewer]);
                self::assertIsString($code);
                $this->stopwatchToJoin(self::OWNER, ['#' . $code]);
                $this->sendInvitations();
                TestingLogin::asPlayer($browser, $viewer);

                $row = $browser->request('GET', '/en/notifications')->filter('[data-testid="stopwatch-invitation-notification"]')->html();
                self::assertStringContainsString(self::OWNER_NAME . ' wants to puzzle with you', $row, (string) $who);
                self::assertSame($who === 'friend', str_contains($row, 'her-face'), (string) $who);
                self::assertSame($who === 'friend', str_contains($row, self::OWNER), (string) $who);

                $row = $browser->request('GET', '/en/stopwatch?new=1')->filter('[data-testid="stopwatch-invitation"]')->html();
                self::assertStringContainsString(self::OWNER_NAME . ' wants to puzzle with you', $row, (string) $who);
                self::assertStringNotContainsString('her-face', $row, (string) $who);
                self::assertStringNotContainsString(self::OWNER, $row, (string) $who);
            }
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }
}

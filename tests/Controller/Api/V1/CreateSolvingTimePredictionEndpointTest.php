<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Api\V1;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerPaceHistoryWriter;
use Symfony\Component\Messenger\MessageBusInterface;
use SpeedPuzzling\Web\Value\PredictorKind;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Message\FitPredictionModel;
use SpeedPuzzling\Web\Message\FitGroupPredictionModel;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleIntelligenceFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OAuth2TestHelper;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * POST /api/v1/me/solving-times answers with the prediction that applied *before*
 * the solve (what the website's added-time recap shows) and with the parsed
 * time_seconds. The gates are the recap page's: solo time, time present, the token
 * owner a member who has not opted out - plus the API's own rule that reading a
 * prediction takes PAT or results:read, the write scope alone does not.
 *
 * Fixtures (.claude/fixtures.md): PLAYER_WITH_STRIPE is a member with one solo solve
 * of PUZZLE_500_01 (2100 s) and a 500-piece baseline; PLAYER_REGULAR is not a member
 * and has three solo solves of PUZZLE_500_02. Nobody has solved PUZZLE_500_04.
 *
 * Query budgets: the write path is not free - the created time's PuzzleSolved
 * event runs the statistics / intelligence recalculations, the wishlist removal
 * and the notifications synchronously, and how much it does depends on the data
 * (repeat solves recompute improvement ratios, subscribers get notification rows).
 * The WRITE_PATH_* constants are the request-only counts of each scenario measured
 * 2026-08-19 with the prediction switched off (PAT authentication included), so the
 * ceilings pin only what this feature adds: owner profile + the stored prediction for an
 * eligible request, owner profile at most otherwise, for a group time the add's frozen pair/team try (GROUP_SHOWN_PREDICTION) and its stored row. Since
 * prediction history (2026-09-30) every solo create also records its live prediction in
 * the handler - for everybody, members or not - which LIVE_PREDICTION_RECORDING covers.
 *
 * @phpstan-type Prediction array{predicted_seconds: null|int, range_low_seconds: null|int, range_high_seconds: null|int, range80_low_seconds: null|int, range80_high_seconds: null|int, is_personalized: bool, personal_solve_count: null|int, predicted_attempt_number: null|int, last_time_seconds: null|int}
 * @phpstan-type SolvingTimeResponse array{time_id: string, puzzle_id: string, time_seconds: null|int, finished_at: null|string, first_attempt: bool, unboxed: bool, comment: null|string, round_id: null|string}
 */
final class CreateSolvingTimePredictionEndpointTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string ENDPOINT = '/api/v1/me/solving-times';

    /** PLAYER_WITH_STRIPE, solo, PUZZLE_500_01 (one earlier solve - the create recomputes improvement ratios) */
    private const int WRITE_PATH_MEMBER_SOLO_500_01 = 29;

    /** PLAYER_WITH_STRIPE, solo, PUZZLE_500_04 (first solve of the puzzle) */
    private const int WRITE_PATH_MEMBER_SOLO_500_04 = 28;

    /** PLAYER_REGULAR, solo, PUZZLE_500_02 (three earlier solves, a subscriber to notify) */
    private const int WRITE_PATH_NON_MEMBER_SOLO_500_02 = 35;

    /**
     * PLAYER_WITH_STRIPE, duo with a guest, PUZZLE_500_01. Two of these belong to pairs & teams: the pair is
     * looked up and, being new, created (one statement for the team and its members) - a pair that already
     * exists costs the lookup only.
     */
    private const int WRITE_PATH_MEMBER_GROUP_500_01 = 23;

    /**
     * ApiTokenOwner::profile(), memoised - once per request at most - plus the token owner's
     * blocklist, which GetPlayerProfile::byId() consults (HiddenPlayers, also once per request)
     */
    private const int OWNER_PROFILE_QUERIES = 2;

    /**
     * SolvingTimePredictor in the add handler: a savepoint pair + GetPlayerPrediction::forPuzzle (personal:
     * solves, pieces, player ratio, global ratios; statistical: solves + 1)
     */
    private const int LIVE_PREDICTION_RECORDING = 2 + 5;

    /**
     * SolvingTimePredictor in the add handler for a back-dated time (prediction-history.md "Back-dated adds"): a
     * savepoint pair + the fits (ReconstructionScopeProvider) + PredictionReconstructor::reconstructUnsaved() for one
     * repeat (the player's solves, the pace-history readiness, the fit's parameters) - measured 2026-12-09 at 2 + 4 with an
     * unfitted model; + 1 for a cold global ratio snapshot of the solve's month (a cache pool, 7 days)
     */
    private const int BACK_DATED_RECONSTRUCTION = 2 + 4 + 1;

    /**
     * GroupShownPredictor in the add handler (pair-team-predictions README "As built (step 3)"): a savepoint pair + the
     * one forward statement (GetLineUpEstimateInputs) - no INSERT when nothing is predicted (no fitted pair/team model)
     */
    private const int GROUP_SHOWN_PREDICTION = 2 + 1;

    /** GetSolvingTimePrediction::byTimeId - the response reads what the handler stored (a pair/team: GetGroupShownPrediction) */
    private const int STORED_PREDICTION_QUERIES = 1;

    /**
     * The add handler's duplicate guards on every create (docs/features/duplicate-results.md, Layer 1): the
     * advisory lock on the id, the id lookup + GetRecentIdenticalSolvingTime
     */
    private const int DUPLICATE_GUARD_QUERIES = 3;

    /**
     * The detection right after the save (DetectDuplicateResultsOnSave, docs/features/duplicate-results.md): its
     * savepoint pair + the scoped candidate query - a result without a twin costs nothing more
     */
    private const int SAVE_TIME_DUPLICATE_DETECTION = 3;

    /**
     * The add handler dispatches RecalculateBadgesForPlayer + AwardXpForSolvingTime (docs/features/badges.md,
     * docs/features/xp-levels/README.md). Both are async, their handlers never run in-request - but every dispatch
     * inside the open transaction costs a SAVEPOINT + RELEASE pair from the doctrine_transaction middleware
     */
    private const int BADGES_AND_XP_DISPATCHES = 2 * 2;

    /**
     * Home's feed (docs/features/home-feed/phase-2-feed.md): the sync PuzzleSolved handler only queues RecordResultInFeed
     * on async - a savepoint pair of the doctrine_transaction middleware around the dispatch (the INSERT into
     * messenger_messages in production; in memory here)
     */
    private const int FEED_DISPATCH = 2;

    /**
     * To do lists (docs/features/collections/types-and-look.md "What it costs"): the sync handler only queues
     * SettleToDoItems on async, as the feed does - nothing is looked up while a result is saved
     */
    private const int TO_DO_DISPATCH = 2;

    /**
     * The member has one earlier solo solve of the puzzle: the prediction is the
     * personalised one that applied before this time - the new time is excluded,
     * so personal_solve_count is the count *before* it and last_time_seconds the
     * earlier solve, not the one just posted.
     */
    public function testMemberSoloTimeWithHistoryGetsThePredictionThatAppliedBefore(): void
    {
        $browser = self::createClient();
        $this->authenticatePat($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->startCountingQueries($browser);
        $this->post($browser, ['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '25:10']);

        $this->assertResponseIsSuccessful();
        $this->assertQueryCountAtMost(
            $browser,
            self::WRITE_PATH_MEMBER_SOLO_500_01 + self::DUPLICATE_GUARD_QUERIES + self::SAVE_TIME_DUPLICATE_DETECTION + self::BADGES_AND_XP_DISPATCHES + self::FEED_DISPATCH + self::TO_DO_DISPATCH + self::LIVE_PREDICTION_RECORDING + self::OWNER_PROFILE_QUERIES + self::STORED_PREDICTION_QUERIES,
            'Member solo create with a personal prediction (PAT)',
        );
        $response = $this->decode($browser);

        $this->assertSame(1510, $response['time_seconds']);
        $this->assertSame(PuzzleFixture::PUZZLE_500_01, $response['puzzle_id']);

        $prediction = $this->prediction($browser);
        $this->assertNotNull($prediction);
        $this->assertTrue($prediction['is_personalized']);
        $this->assertSame(1, $prediction['personal_solve_count']);
        $this->assertSame(2, $prediction['predicted_attempt_number']);
        $this->assertSame(2100, $prediction['last_time_seconds']);
        $this->assertIsInt($prediction['predicted_seconds']);
        $this->assertGreaterThan(0, $prediction['predicted_seconds']);
        $this->assertIsInt($prediction['range_low_seconds']);
        $this->assertIsInt($prediction['range_high_seconds']);
        $this->assertLessThanOrEqual($prediction['predicted_seconds'], $prediction['range_low_seconds']);
        $this->assertGreaterThanOrEqual($prediction['predicted_seconds'], $prediction['range_high_seconds']);

        // time_seconds is what the handler stored - same parser, same number
        $this->assertSame(1510, $this->storedSeconds($browser, $response['time_id']));
    }

    /**
     * No earlier solve of this puzzle, but a 500-piece baseline and a scored puzzle:
     * the statistical (baseline x difficulty) prediction applied before the solve.
     * "Before" is strict: the puzzle needs 5 difficulty indices *without* the new time
     * (until 2026-09-30 the response was computed after the create's recalculation had
     * already counted the new time, so four seeded solvers were enough). Only four other
     * fixture players have a 500-piece baseline, so a fifth solver is created with one.
     */
    public function testMemberWithoutHistoryGetsTheStatisticalPrediction(): void
    {
        $browser = self::createClient();

        // The difficulty indices divide by the solvers' pace history - written before the puzzle's solves
        $fifthSolver = $this->seedPlayerWith500PiecePace($browser, 2400);
        $this->writePaceHistory($browser);

        foreach (
            [
            PlayerFixture::PLAYER_REGULAR => 1900,
            PlayerFixture::PLAYER_PRIVATE => 1650,
            PlayerFixture::PLAYER_ADMIN => 2050,
            PlayerFixture::PLAYER_WITH_FAVORITES => 2950,
            $fifthSolver => 2300,
            ] as $playerId => $seconds
        ) {
            $this->seedSoloSolve($browser, $playerId, PuzzleFixture::PUZZLE_500_04, $seconds);
        }

        $this->authenticatePat($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->startCountingQueries($browser);
        $this->post($browser, ['puzzle_id' => PuzzleFixture::PUZZLE_500_04, 'time' => '1:23:45']);

        $this->assertResponseIsSuccessful();
        $this->assertQueryCountAtMost(
            $browser,
            self::WRITE_PATH_MEMBER_SOLO_500_04 + self::DUPLICATE_GUARD_QUERIES + self::SAVE_TIME_DUPLICATE_DETECTION + self::BADGES_AND_XP_DISPATCHES + self::FEED_DISPATCH + self::TO_DO_DISPATCH + self::LIVE_PREDICTION_RECORDING + self::OWNER_PROFILE_QUERIES + self::STORED_PREDICTION_QUERIES,
            'Member solo create with a statistical prediction (PAT)',
        );
        $response = $this->decode($browser);

        $this->assertSame(5025, $response['time_seconds']);

        $prediction = $this->prediction($browser);
        $this->assertNotNull($prediction);
        $this->assertFalse($prediction['is_personalized']);
        $this->assertNull($prediction['personal_solve_count']);
        $this->assertNull($prediction['predicted_attempt_number']);
        $this->assertNull($prediction['last_time_seconds']);
        $this->assertIsInt($prediction['predicted_seconds']);
        $this->assertGreaterThan(0, $prediction['predicted_seconds']);
        $this->assertIsInt($prediction['range_low_seconds']);
        $this->assertIsInt($prediction['range_high_seconds']);
        // The stored 80 % range (model v3) around the 50 % window
        $this->assertIsInt($prediction['range80_low_seconds']);
        $this->assertIsInt($prediction['range80_high_seconds']);
        $this->assertLessThanOrEqual($prediction['range_low_seconds'], $prediction['range80_low_seconds']);
        $this->assertGreaterThanOrEqual($prediction['range_high_seconds'], $prediction['range80_high_seconds']);
    }

    /**
     * A back-dated time (solved three days ago, after the member's solve of six days ago) gets its reconstruction in the
     * same request - the response reads the stored prediction, never one computed on read, and nothing is left for the
     * background.
     */
    public function testBackDatedTimeGetsItsReconstructionStoredInTheSameRequest(): void
    {
        $browser = self::createClient();
        $this->authenticatePat($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->startCountingQueries($browser);
        $this->post($browser, ['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '25:10', 'finished_at' => TestClock::now()->modify('-3 days')->format('Y-m-d')]);

        $this->assertResponseIsSuccessful();
        $this->assertQueryCountAtMost(
            $browser,
            self::WRITE_PATH_MEMBER_SOLO_500_01 + self::DUPLICATE_GUARD_QUERIES + self::SAVE_TIME_DUPLICATE_DETECTION + self::BADGES_AND_XP_DISPATCHES + self::FEED_DISPATCH + self::TO_DO_DISPATCH + self::BACK_DATED_RECONSTRUCTION + self::OWNER_PROFILE_QUERIES + self::STORED_PREDICTION_QUERIES,
            'Member back-dated solo create with its reconstructed prediction (PAT)',
        );
        $response = $this->decode($browser);

        $prediction = $this->prediction($browser);
        $this->assertNotNull($prediction);
        $this->assertTrue($prediction['is_personalized']);
        $this->assertSame(2, $prediction['predicted_attempt_number']);
        $this->assertSame(2100, $prediction['last_time_seconds']);

        /** @var false|array{prediction_source: null|string, predicted_seconds: null|int} $stored */
        $stored = $this->connection($browser)->fetchAssociative('SELECT prediction_source, predicted_seconds FROM puzzle_solving_time WHERE id = :id', ['id' => $response['time_id']]);
        $this->assertNotFalse($stored);
        $this->assertSame('reconstructed', $stored['prediction_source']);
        $this->assertSame($stored['predicted_seconds'], $prediction['predicted_seconds']);
    }

    /**
     * Members-only, like the recap page: a non-member gets null even with three
     * earlier solves of the puzzle to predict from. time_seconds is filled anyway.
     */
    public function testNonMemberGetsNoPrediction(): void
    {
        $browser = self::createClient();
        $this->authenticatePat($browser, PlayerFixture::PLAYER_REGULAR);

        $this->startCountingQueries($browser);
        $this->post($browser, ['puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'time' => '25:10']);

        $this->assertResponseIsSuccessful();
        $this->assertQueryCountAtMost(
            $browser,
            self::WRITE_PATH_NON_MEMBER_SOLO_500_02 + self::DUPLICATE_GUARD_QUERIES + self::SAVE_TIME_DUPLICATE_DETECTION + self::BADGES_AND_XP_DISPATCHES + self::FEED_DISPATCH + self::TO_DO_DISPATCH + self::LIVE_PREDICTION_RECORDING + self::OWNER_PROFILE_QUERIES,
            'Non-member solo create (PAT)',
        );
        $response = $this->decode($browser);

        $this->assertNull($this->prediction($browser));
        $this->assertSame(1510, $response['time_seconds']);
    }

    /**
     * A pair/team time answers with its own frozen prediction (docs/features/pair-team-predictions/README.md "As built
     * (step 3)") in the same object as solo - never a solo number. Here no pair/team model is fitted, so nothing was
     * stored and every field is empty; the add itself is untouched.
     */
    public function testGroupTimeWithoutAFittedPairModelGetsAnEmptyPrediction(): void
    {
        $browser = self::createClient();
        $this->authenticatePat($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->startCountingQueries($browser);
        $this->post($browser, [
            'puzzle_id' => PuzzleFixture::PUZZLE_500_01,
            'time' => '20:00',
            'group_players' => ['Guest Puzzler'],
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertQueryCountAtMost(
            $browser,
            self::WRITE_PATH_MEMBER_GROUP_500_01 + self::DUPLICATE_GUARD_QUERIES + self::SAVE_TIME_DUPLICATE_DETECTION + self::BADGES_AND_XP_DISPATCHES + self::FEED_DISPATCH + self::TO_DO_DISPATCH
            + self::GROUP_SHOWN_PREDICTION + self::OWNER_PROFILE_QUERIES + self::STORED_PREDICTION_QUERIES,
            'Member group create (PAT) - the frozen pair/team prediction tried, owner profile + the stored row read',
        );
        $response = $this->decode($browser);

        $prediction = $this->prediction($browser);
        $this->assertNotNull($prediction);
        $this->assertNull($prediction['predicted_seconds']);
        $this->assertNull($prediction['range_low_seconds']);
        $this->assertNull($prediction['personal_solve_count']);
        $this->assertFalse($prediction['is_personalized']);
        $this->assertSame(1200, $response['time_seconds']);
    }

    /**
     * With a fitted pair/team model the pair's add stores its prediction, and the response returns exactly that row
     */
    public function testGroupTimeGetsItsFrozenPrediction(): void
    {
        $browser = self::createClient();
        $container = $browser->getContainer();
        $container->get(PuzzleIntelligenceRecalculator::class)->recalculate();
        $container->get(MessageBusInterface::class)->dispatch(new FitPredictionModel());
        $container->get(MessageBusInterface::class)->dispatch(new FitGroupPredictionModel());
        // The fixtures' few results fit no windows: give the stored fit some (nothing is stored without one)
        $container->get(Connection::class)->executeStatement(
            "UPDATE group_prediction_fit SET parameters = jsonb_set(jsonb_set(jsonb_set(parameters, '{quantiles}', '{\"all\": [-0.4, -0.15, 0.15, 0.4]}'), '{mean_absolute_z}', '{\"all\": 0.1}'), '{scale_bands}', '[]') WHERE model_version = 2",
        );
        $container->get(EntityManagerInterface::class)->clear();
        $this->authenticatePat($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->post($browser, [
            'puzzle_id' => PuzzleFixture::PUZZLE_1000_01,
            'time' => '58:00',
            'group_players' => ['#player1'],
        ]);

        $this->assertResponseIsSuccessful();
        $response = $this->decode($browser);
        $prediction = $this->prediction($browser);
        $this->assertNotNull($prediction);

        /** @var Connection $database */
        $database = $container->get(Connection::class);
        /** @var array{predicted_seconds: int, range50_low: int, range50_high: int, range80_low: int, range80_high: int, basis: string}|false $row */
        $row = $database->fetchAssociative(
            'SELECT predicted_seconds, range50_low, range50_high, range80_low, range80_high, basis FROM solving_time_prediction WHERE time_id = :id AND predictor = :p',
            ['id' => $response['time_id'], 'p' => PredictorKind::GroupShown->value],
        );
        $this->assertNotFalse($row, 'The add stored the pair\'s prediction');
        $this->assertSame($row['predicted_seconds'], $prediction['predicted_seconds']);
        $this->assertSame($row['basis'] === 'own_time', $prediction['is_personalized']);
        $this->assertNull($prediction['personal_solve_count']);
        $this->assertNull($prediction['last_time_seconds']);

        if ($prediction['range_low_seconds'] !== null) {
            $this->assertSame($row['range50_low'], $prediction['range_low_seconds']);
            $this->assertSame($row['range80_high'], $prediction['range80_high_seconds']);
        }
    }

    public function testOptedOutMemberGetsNoPrediction(): void
    {
        $browser = self::createClient();
        $this->optOutOfTimePredictions($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->authenticatePat($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->startCountingQueries($browser);
        $this->post($browser, ['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '25:10']);

        $this->assertResponseIsSuccessful();
        $this->assertQueryCountAtMost(
            $browser,
            self::WRITE_PATH_MEMBER_SOLO_500_01 + self::DUPLICATE_GUARD_QUERIES + self::SAVE_TIME_DUPLICATE_DETECTION + self::BADGES_AND_XP_DISPATCHES + self::FEED_DISPATCH + self::TO_DO_DISPATCH + self::LIVE_PREDICTION_RECORDING + self::OWNER_PROFILE_QUERIES,
            'Opted-out member solo create (PAT)',
        );
        $response = $this->decode($browser);

        $this->assertNull($this->prediction($browser));
        $this->assertSame(1510, $response['time_seconds']);
    }

    /**
     * The write scope lets a token create the time, not read the owner's insights:
     * like every other prediction object it takes PAT or results:read.
     */
    public function testOAuth2TokenWithWriteScopeOnlyGetsNoPrediction(): void
    {
        $browser = self::createClient();
        $this->authenticateOAuth2($browser, PlayerFixture::PLAYER_WITH_STRIPE, ['solving-times:write']);

        $this->post($browser, ['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '25:10']);

        $this->assertResponseIsSuccessful();
        $response = $this->decode($browser);

        $this->assertNull($this->prediction($browser));
        $this->assertSame(1510, $response['time_seconds']);
    }

    public function testOAuth2TokenWithWriteAndResultsReadScopesGetsThePrediction(): void
    {
        $browser = self::createClient();
        $this->authenticateOAuth2($browser, PlayerFixture::PLAYER_WITH_STRIPE, ['solving-times:write', 'results:read']);

        $this->post($browser, ['puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'time' => '25:10']);

        $this->assertResponseIsSuccessful();
        $this->decode($browser);

        $prediction = $this->prediction($browser);
        $this->assertNotNull($prediction);
        $this->assertTrue($prediction['is_personalized']);
        $this->assertSame(1, $prediction['personal_solve_count']);
        $this->assertSame(2100, $prediction['last_time_seconds']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideTimes(): iterable
    {
        yield 'HH:MM:SS' => ['1:23:45', 5025];
        yield 'MM:SS' => ['25:10', 1510];
        yield 'zero-padded hours' => ['00:25:00', 1500];
    }

    #[DataProvider('provideTimes')]
    public function testTimeSecondsIsTheParsedTime(string $time, int $expectedSeconds): void
    {
        $browser = self::createClient();
        $this->authenticatePat($browser, PlayerFixture::PLAYER_REGULAR);

        $this->post($browser, ['puzzle_id' => PuzzleFixture::PUZZLE_1000_01, 'time' => $time]);

        $this->assertResponseIsSuccessful();
        $response = $this->decode($browser);

        $this->assertSame($expectedSeconds, $response['time_seconds']);
        $this->assertSame($expectedSeconds, $this->storedSeconds($browser, $response['time_id']));
    }

    /**
     * PUT shares the response class; the field exists there too, always null - the
     * "before" prediction is a property of creating a time.
     */
    public function testUpdateResponseKeepsPredictionNull(): void
    {
        $browser = self::createClient();
        $this->authenticatePat($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request(
            'PUT',
            self::ENDPOINT . '/' . PuzzleSolvingTimeFixture::TIME_05,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode(['time' => '00:34:00', 'comment' => 'Updated via API']),
        );

        $this->assertResponseIsSuccessful();

        $this->assertNull($this->prediction($browser));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function post(KernelBrowser $browser, array $payload): void
    {
        $browser->request(
            'POST',
            self::ENDPOINT,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }

    private function authenticatePat(KernelBrowser $browser, string $playerId): void
    {
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, $playerId));
    }

    /**
     * @param array<non-empty-string> $scopes
     */
    private function authenticateOAuth2(KernelBrowser $browser, string $playerId, array $scopes): void
    {
        $token = OAuth2TestHelper::createAccessToken(
            $browser,
            OAuth2ClientFixture::WRITE_CLIENT_ID,
            $playerId,
            $scopes,
        );

        OAuth2TestHelper::addBearerToken($browser, $token);
    }

    private function seedSoloSolve(KernelBrowser $browser, string $playerId, string $puzzleId, int $seconds, int $daysAgo = 30): void
    {
        $entityManager = $this->entityManager($browser);

        $player = $entityManager->find(Player::class, $playerId);
        $this->assertNotNull($player);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        $this->assertNotNull($puzzle);

        $solvedAt = TestClock::now()->modify("-{$daysAgo} days");

        $entityManager->persist(new PuzzleSolvingTime(
            id: Uuid::uuid7(),
            secondsToSolve: $seconds,
            player: $player,
            puzzle: $puzzle,
            trackedAt: $solvedAt,
            verified: true,
            team: null,
            finishedAt: $solvedAt,
            comment: null,
            finishedPuzzlePhoto: null,
            firstAttempt: true,
            unboxed: false,
        ));
        $entityManager->flush();
        $entityManager->clear();
    }

    /**
     * A new player with five 500-piece first attempts 100 days ago: a pace the indices of their later solves divide by.
     */
    private function seedPlayerWith500PiecePace(KernelBrowser $browser, int $paceSeconds): string
    {
        $entityManager = $this->entityManager($browser);
        $player = new Player(Uuid::uuid7(), 'pred' . bin2hex(random_bytes(3)), null, null, TestClock::now());
        $entityManager->persist($player);
        $entityManager->flush();
        $entityManager->clear();

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03, PuzzleIntelligenceFixture::INTEL_PUZZLE_A, PuzzleIntelligenceFixture::INTEL_PUZZLE_B] as $index => $puzzleId) {
            $this->seedSoloSolve($browser, $player->id->toString(), $puzzleId, $paceSeconds, 100 - $index);
        }

        return $player->id->toString();
    }

    private function writePaceHistory(KernelBrowser $browser): void
    {
        /** @var ContainerInterface $container */
        $container = $browser->getContainer();
        /** @var PlayerPaceHistoryWriter $writer */
        $writer = $container->get(PlayerPaceHistoryWriter::class);
        $writer->sync();
    }

    private function optOutOfTimePredictions(KernelBrowser $browser, string $playerId): void
    {
        $entityManager = $this->entityManager($browser);

        $player = $entityManager->find(Player::class, $playerId);
        $this->assertNotNull($player);

        $player->changeTimePredictionsOptedOut(true);
        $entityManager->flush();
        $entityManager->clear();
    }

    private function storedSeconds(KernelBrowser $browser, string $timeId): int
    {
        /** @var ContainerInterface $container */
        $container = $browser->getContainer();

        /** @var Connection $database */
        $database = $container->get(Connection::class);

        /** @var int|string|false $seconds */
        $seconds = $database->fetchOne('SELECT seconds_to_solve FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        $this->assertNotFalse($seconds);

        return (int) $seconds;
    }

    private function connection(KernelBrowser $browser): Connection
    {
        /** @var ContainerInterface $container */
        $container = $browser->getContainer();

        /** @var Connection $database */
        $database = $container->get(Connection::class);

        return $database;
    }

    private function entityManager(KernelBrowser $browser): EntityManagerInterface
    {
        /** @var ContainerInterface $container */
        $container = $browser->getContainer();

        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get('doctrine.orm.entity_manager');

        return $entityManager;
    }

    /**
     * The prediction object of the response - the key must always be present,
     * null when the token is not entitled to one.
     *
     * @return null|Prediction
     */
    private function prediction(KernelBrowser $browser): null|array
    {
        $response = $this->decodeRaw($browser);
        $this->assertArrayHasKey('prediction', $response);

        if ($response['prediction'] === null) {
            return null;
        }

        /** @var Prediction $prediction */
        $prediction = $response['prediction'];

        return $prediction;
    }

    /**
     * @return SolvingTimeResponse
     */
    private function decode(KernelBrowser $browser): array
    {
        /** @var SolvingTimeResponse $decoded */
        $decoded = $this->decodeRaw($browser);

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeRaw(KernelBrowser $browser): array
    {
        $content = $browser->getResponse()->getContent();
        $this->assertIsString($content);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SuspiciousTimes;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\SuspiciousTimeReference;
use SpeedPuzzling\Web\Message\FitGroupPredictionModel;
use SpeedPuzzling\Web\Query\GetOtherLineUpsAsFast;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SingleTimeSuspicionCheck;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SuspiciousTimesFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence\FitsThePredictionModel;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OtherLineUpsRequest;
use SpeedPuzzling\Web\Value\PaceReference;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\SolveMoment;
use SpeedPuzzling\Web\Value\SuspicionGroupEntry;
use SpeedPuzzling\Web\Value\SuspicionPiecesRange;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/suspicious-time-review.md, "Pairs and teams while typing": the add/edit form asks about a pair's or team's
 * time far faster than these people would need together - and says nothing about people the viewer may see no estimate for.
 *
 * The fixtures' pair: PLAYER_REGULAR + PLAYER_PRIVATE, 1:00:00 on PUZZLE_1000_01 (TIME_12) and 1:06:40 on PUZZLE_1000_03.
 */
final class PairAndTeamTimeQuestionTest extends WebTestCase
{
    use FitsThePredictionModel;
    use OverridesFeatureFlagEnv;

    private const int FAR_TOO_FAST = 900;
    private const int AS_USUAL = 3600;

    private KernelBrowser $browser;
    private Connection $database;
    private string $partner;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $container = self::getContainer();
        $this->database = $container->get(Connection::class);

        /** @var PuzzleIntelligenceRecalculator $recalculator */
        $recalculator = $container->get(PuzzleIntelligenceRecalculator::class);
        $recalculator->recalculate();
        $this->fitPredictionModel();

        /** @var MessageBusInterface $bus */
        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new FitGroupPredictionModel());
        $container->get(EntityManagerInterface::class)->clear();

        // The fixtures' few results fit no windows, and one of the pair blocks the other
        $this->database->executeStatement(
            "UPDATE group_prediction_fit SET parameters = jsonb_set(jsonb_set(jsonb_set(parameters, '{quantiles}', '{\"all\": [-0.4, -0.15, 0.15, 0.4]}'), '{mean_absolute_z}', '{\"all\": 0.1}'), '{scale_bands}', '[]') WHERE model_version = :v",
            ['v' => GroupPredictionModel::MODEL_VERSION],
        );
        $this->database->executeStatement('DELETE FROM user_block');

        $this->partner = '#' . $this->codeOf(PlayerFixture::PLAYER_PRIVATE);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testAPairFarTooFastIsAskedAndTheAnswerCountsForThesePeopleOnly(): void
    {
        $notice = new Crawler($this->liveCheck())->filter('.pace-notice');

        self::assertStringContainsString('You entered 00:15:00 - together you would usually need about 0', $notice->text());
        self::assertStringContainsString('Were there more of you?', $notice->text());
        self::assertStringNotContainsString('Did you puzzle with someone?', $notice->text());
        self::assertStringNotContainsString('your usual time', $notice->text());

        [$fields, $timeId] = $this->addForm(0, 15);
        $crawler = $this->submitAdd($fields, $timeId, [$this->partner]);
        $this->assertResponseStatusCodeSame(422);
        $key = self::paceKeyIn($crawler);
        self::assertSame($key, self::paceKeyIn(new Crawler($this->liveCheck())), 'The live check and the submit ask the same question');

        // Another partner is another question
        self::assertStringNotContainsString('Thank you for checking', $this->liveCheck(['group_players' => [$this->partner, 'Grandma'], 'pace_confirmed' => $key]));
        self::assertStringContainsString('Thank you for checking', $this->liveCheck(['pace_confirmed' => $key]));

        $this->submitAdd($fields, $timeId, [$this->partner], $key);
        $this->assertResponseRedirects('/en/time-added/' . $timeId);
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM suspicious_time_confirmation WHERE time_id = :id', ['id' => $timeId]), 'The moderators see that the player was asked');
    }

    public function testAnOrdinaryTimeTogetherIsSavedWithoutAQuestion(): void
    {
        $html = $this->liveCheck(['seconds' => self::AS_USUAL]);
        self::assertStringContainsString('data-pace-checked', $html, 'Judged');
        self::assertStringNotContainsString('Please check the time', $html);

        [$fields, $timeId] = $this->addForm(1, 0);
        $this->submitAdd($fields, $timeId, [$this->partner]);
        $this->assertResponseRedirects('/en/time-added/' . $timeId);
    }

    /**
     * Typing one time after another finds where the question starts, so the question alone would tell how fast they are
     */
    public function testNobodyElsesPaceIsGivenAway(): void
    {
        // A private player the viewer never puzzled with: the pair's results become somebody else's
        $this->database->executeStatement('DELETE FROM puzzling_team_member WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertStringNotContainsString('data-pace-checked', $this->liveCheck());
        self::assertStringNotContainsString('data-pace-checked', $this->liveCheck(['group_players' => [$this->partner, 'Grandma']]));
        self::assertStringNotContainsString('data-pace-checked', $this->liveCheck(['group_players' => ['#NOSUCHCODE', $this->partner]]));

        // The limit of the known pace depends on nobody: asked, without a word about what they would need
        $this->storeDuoReference();
        self::assertStringNotContainsString('Please check the time', $this->liveCheck());
        $notice = new Crawler($this->liveCheck(['seconds' => 660]))->filter('.pace-notice')->text();
        self::assertStringContainsString('This is faster than almost any time recorded for 1000 pieces.', $notice);
        self::assertStringNotContainsString('together you would usually need', $notice);
    }

    public function testAFirstResultWithAGuestIsComparedWithTheViewersOwnPace(): void
    {
        self::assertStringContainsString('together you would usually need', $this->liveCheck(['group_players' => ['Grandma']]));
    }

    public function testABlockEitherWayLeavesTheTimeUnasked(): void
    {
        $this->database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (gen_random_uuid(), :blocker, :blocked, :at)',
            ['blocker' => PlayerFixture::PLAYER_PRIVATE, 'blocked' => PlayerFixture::PLAYER_REGULAR, 'at' => TestClock::now()->format('Y-m-d H:i:s')],
        );

        self::assertStringNotContainsString('data-pace-checked', $this->liveCheck());
    }

    public function testAnUnboxedSolveHasNoExpectation(): void
    {
        self::assertStringNotContainsString('data-pace-checked', $this->liveCheck(['unboxed' => '1']));
        self::assertStringContainsString('Please check the time', $this->liveCheck(['unboxed' => '0']));
    }

    /**
     * The result being corrected says nothing about what the pair needs: 10 minutes saved by mistake must not make 15
     * minutes look slow
     */
    public function testAnEditIsNotComparedWithTheResultItself(): void
    {
        $this->database->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = 600 WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_12]);
        $edited = ['time' => PuzzleSolvingTimeFixture::TIME_12, 'puzzle' => PuzzleFixture::PUZZLE_1000_01];

        self::assertStringContainsString('Please check the time', $this->liveCheck($edited));
        self::assertStringNotContainsString('Please check the time', $this->liveCheck([...$edited, 'seconds' => self::AS_USUAL]));

        // A new result of theirs on the puzzle is compared with it
        self::assertStringNotContainsString('Please check the time', $this->liveCheck(['puzzle' => PuzzleFixture::PUZZLE_1000_01]));
    }

    public function testOtherPairsAsFastOnThePuzzleKeepItQuiet(): void
    {
        $pairs = [SuspiciousTimesFixture::TIME_PARTNERS_PAIR, SuspiciousTimesFixture::TIME_SLOW_PAIR];

        foreach ($pairs as $timeId) {
            $this->database->executeStatement(
                'UPDATE puzzle_solving_time SET puzzle_id = :puzzle, seconds_to_solve = 1000 WHERE id = :id',
                ['puzzle' => PuzzleFixture::PUZZLE_1000_02, 'id' => $timeId],
            );
        }

        self::assertStringContainsString('Please check the time', $this->liveCheck(), 'The same pair twice is one pair');

        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET puzzling_team_id = (SELECT id FROM puzzling_team WHERE id NOT IN (SELECT puzzling_team_id FROM puzzle_solving_time WHERE puzzling_team_id IS NOT NULL AND puzzle_id = :puzzle) AND id <> (SELECT puzzling_team_id FROM puzzle_solving_time WHERE id = :own) ORDER BY id LIMIT 1) WHERE id = :id',
            ['puzzle' => PuzzleFixture::PUZZLE_1000_02, 'own' => PuzzleSolvingTimeFixture::TIME_12, 'id' => $pairs[1]],
        );

        self::assertStringNotContainsString('Please check the time', $this->liveCheck());

        // One of them is the result being edited, saved under other people until now: not somebody else's
        /** @var GetOtherLineUpsAsFast $others */
        $others = self::getContainer()->get(GetOtherLineUpsAsFast::class);
        $request = static fn (null|string $edited): OtherLineUpsRequest => new OtherLineUpsRequest('entry', PuzzleFixture::PUZZLE_1000_02, PuzzlingType::Duo, null, self::FAR_TOO_FAST, $edited);
        self::assertSame(['entry'], $others->among([$request(null)]));
        self::assertSame([], $others->among([$request($pairs[1])]));
    }

    public function testAnEarlierFarTooSlowResultOfThePairIsNoExpectation(): void
    {
        $this->database->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = 36000 WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_12]);
        $again = ['puzzle' => PuzzleFixture::PUZZLE_1000_01, 'seconds' => self::AS_USUAL];
        self::assertStringContainsString('Please check the time', $this->liveCheck($again));

        $this->database->executeStatement(
            "UPDATE suspicious_time_case SET time_id = :time, direction = 'slow', status = 'pending' WHERE id = :id",
            ['time' => PuzzleSolvingTimeFixture::TIME_12, 'id' => SuspiciousTimesFixture::CASE_PENDING_SLOW],
        );
        self::assertStringNotContainsString('Please check the time', $this->liveCheck($again));
    }

    public function testAnEstimateThatCannotBeReadNeverBlocksTheSave(): void
    {
        // json, but not the fit: reading it throws
        $this->database->executeStatement("UPDATE group_prediction_fit SET parameters = '\"broken\"' WHERE model_version = :v", ['v' => GroupPredictionModel::MODEL_VERSION]);

        // Only the estimate is lost: the entry is still judged (null = the whole check failed)
        $judged = self::getContainer()->get(SingleTimeSuspicionCheck::class)->forEntry(
            PlayerFixture::PLAYER_REGULAR,
            PuzzleFixture::PUZZLE_1000_02,
            self::FAR_TOO_FAST,
            PuzzlingType::Duo,
            2,
            null,
            SolveMoment::of(TestClock::now(), TestClock::now()),
            group: new SuspicionGroupEntry(self::getContainer()->get(GetPlayerProfile::class)->byId(PlayerFixture::PLAYER_REGULAR), [$this->partner], unboxed: false),
        );
        self::assertNotNull($judged);
        self::assertFalse($judged->isRaised());

        self::assertStringNotContainsString('data-pace-checked', $this->liveCheck());

        [$fields, $timeId] = $this->addForm(0, 15);
        $this->submitAdd($fields, $timeId, [$this->partner]);
        $this->assertResponseRedirects('/en/time-added/' . $timeId);
    }

    public function testTheSwitchOffLeavesTheSlowFloorOnly(): void
    {
        $this->overrideFeatureFlagEnv('TIME_QUESTION_TOGETHER', false);

        self::assertStringNotContainsString('data-pace-checked', $this->liveCheck());

        // A far too slow pair is asked about as before
        TestingLogin::asPlayer($this->browser, SuspiciousTimesFixture::PLAYER_PARTNER);
        self::assertStringContainsString('Please check the time', $this->liveCheck([
            'puzzle' => SuspiciousTimesFixture::PUZZLE_MARATHON, 'seconds' => 540000, 'group_players' => ['#flagged1'],
        ]));
    }

    /**
     * @param array<string, string|int|list<string>> $parameters
     */
    private function liveCheck(array $parameters = []): string
    {
        $this->browser->request('GET', '/en/first-try-check?' . http_build_query([
            'puzzle' => PuzzleFixture::PUZZLE_1000_02,
            'seconds' => self::FAR_TOO_FAST,
            'group_players' => [$this->partner],
            'first_attempt' => '0',
            'date' => TestClock::now()->format('d.m.Y'),
            'pace' => '1',
            ...$parameters,
        ]));
        $this->assertResponseIsSuccessful();

        return (string) $this->browser->getResponse()->getContent();
    }

    /**
     * @return array{array<string, string>, string}
     */
    private function addForm(int $hours, int $minutes): array
    {
        $crawler = $this->browser->request('GET', '/en/puzzle-add');
        $this->assertResponseIsSuccessful();

        return [[
            '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => PuzzleFixture::PUZZLE_1000_02,
            'timeHours' => (string) $hours,
            'timeMinutes' => (string) $minutes,
            'timeSeconds' => '0',
            'finishedAt' => TestClock::now()->format('d.m.Y'),
            'collection' => '__system_collection__',
        ], (string) $crawler->filter('input[name="time_id"]')->attr('value')];
    }

    /**
     * @param array<string, string> $fields
     * @param list<string> $groupPlayers
     */
    private function submitAdd(array $fields, string $timeId, array $groupPlayers, string $paceConfirmed = ''): Crawler
    {
        return $this->browser->request('POST', '/en/puzzle-add', [
            'puzzle_add_form' => $fields,
            'time_id' => $timeId,
            'pace_confirmed' => $paceConfirmed,
            'group_players' => $groupPlayers,
        ]);
    }

    /**
     * Pairs at 1000 pieces: 16 pieces per minute as a rule, hardly anybody above 80
     */
    private function storeDuoReference(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(SuspiciousTimeReference::of(new PaceReference(SuspicionPiecesRange::From999, PuzzlingType::Duo, 16.0, 80.0, 1000), TestClock::now()));
        $entityManager->flush();
    }

    private static function paceKeyIn(Crawler $crawler): string
    {
        return (string) $crawler->filter('[data-action="first-try-check#confirmPace"]')->attr('data-first-try-check-key-param');
    }

    private function codeOf(string $playerId): string
    {
        $code = $this->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($code);

        return $code;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function number(string $sql, array $parameters): int
    {
        $value = $this->database->fetchOne($sql, $parameters);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }
}

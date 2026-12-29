<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionNotEditable;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Message\SetUpOnlineTimingForRounds;
use SpeedPuzzling\Web\Message\SetUpOnlineVenue;
use SpeedPuzzling\Web\Results\OnlineTimingSetUp;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * "Online timing for all dates" (docs/features/online-competitions/venue-parts.md "As built: season") on the online series
 * Riverbend Virtual Contest, edited by its organisation's creator.
 */
final class SetUpOnlineTimingForRoundsHandlerTest extends KernelTestCase
{
    private const string SERIES = OrganizationFixture::SERIES_RIVERBEND_VIRTUAL;
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheTickedRoundsGetTheSettingsAndAllOthersStayAsTheyAre(): void
    {
        $first = $this->addDate(10);
        $second = $this->addDate(20);
        $solo = $this->addRound($first, 10);
        $notTicked = $this->addRound($first, 10);
        $pairs = $this->addRound($second, 20, "category = 'duo'");
        $begun = $this->addRound($second, -1);
        $clockSet = $this->addRound($second, 20, "stopwatch_status = 'running', stopwatch_started_at = " . TestClock::SQL_NOW);
        $noLimit = $this->addRound($second, 20, 'minutes_limit = NULL');
        $thisWeek = $this->addRound($second, -2, 'day_known = false, start_time_known = false');
        $this->addParticipant($first);
        $this->addParticipant($first);
        $selected = [$first => [$solo], $second => [$pairs, $begun, $clockSet, $noLimit, $thisWeek]];

        $result = $this->setUpRounds($selected);

        self::assertSame(3, $result->rounds);
        self::assertSame(array_fill(0, 3, 'Date in 20, Round'), $result->leftAlone);
        self::assertSame(2, $result->linksGiven);
        $rows = $this->onlineRounds();
        self::assertEqualsCanonicalizing([$solo, $pairs, $thisWeek], array_keys($rows));
        self::assertArrayNotHasKey($notTicked, $rows);

        foreach ($rows as $row) {
            self::assertSame(
                ['required', 'automatic', 'on', true, true, 'placed', 'penalty_5s', true, 21, self::ORGANISER, false, false],
                [$row['camera_mode'], $row['confirmation'], $row['detection_mode'], $row['video_enabled'], $row['participants_see_each_other'], $row['unfinished_measure'], $row['missing_piece_rule'], $row['publishes_itself'], $row['unofficial_days'], $row['enabled_by_id'], $row['studio_enabled'], $row['recording_enabled']],
            );
        }

        // Sent twice, then with other settings: the rounds have online timing already - nothing changes
        $tokens = $this->tokens($first);
        self::assertCount(2, array_filter($tokens));

        foreach ([OnlineCameraMode::Required, OnlineCameraMode::None] as $cameraMode) {
            $again = $this->setUpRounds($selected, cameraMode: $cameraMode);
            self::assertSame([0, 6, 0], [$again->rounds, count($again->leftAlone), $again->linksGiven]);
        }

        self::assertSame($rows, $this->onlineRounds());
        self::assertSame($tokens, $this->tokens($first));
    }

    /**
     * The lounge of an event new to online timing opens for whoever has finished; one that has an online round and never chose
     * keeps the first start (venue-parts.md §4 "As built: when it opens"). The same with "Screen share on the stage": on for the
     * new one, once however many of its rounds are set up
     */
    public function testOnlyAnEventNewToOnlineTimingGetsTheLoungesPreset(): void
    {
        $new = $this->addDate(10);
        $existing = $this->addDate(20);
        $newRound = $this->addRound($new, 10);
        $this->setUpRounds([$existing => [$this->addRound($existing, 20)]]);
        $this->database->executeStatement('UPDATE competition SET online_lounge_opens = NULL WHERE id = :id', ['id' => $existing]);
        $this->database->executeStatement('DELETE FROM online_stage_settings WHERE competition_id = :id', ['id' => $existing]);
        self::getContainer()->get('doctrine')->getManager()->clear();

        $this->setUpRounds([$new => [$newRound, $this->addRound($new, 10)], $existing => [$this->addRound($existing, 20)]]);

        $opens = $this->database->fetchAllKeyValue('SELECT id, online_lounge_opens FROM competition WHERE id IN (:new, :existing)', ['new' => $new, 'existing' => $existing]);
        self::assertSame('finished', $opens[$new] ?? null);
        self::assertArrayHasKey($existing, $opens);
        self::assertNull($opens[$existing]);
        $shares = $this->database->fetchAllAssociative('SELECT competition_id::text AS id, stage_screen_share AS shares FROM online_stage_settings WHERE competition_id IN (:new, :existing)', ['new' => $new, 'existing' => $existing]);
        self::assertSame([['id' => $new, 'shares' => true]], $shares);
    }

    public function testEveryEventNeedsItsOwnPermissionAndEveryRoundItsOwnEvent(): void
    {
        $date = $this->addDate(10);
        $round = $this->addRound($date, 10);
        $otherDate = $this->addDate(12);
        $otherRound = $this->addRound($otherDate, 12);
        $foreignDate = CompetitionSeriesFixture::EDITION_EJJ_69;
        $foreignRound = CompetitionSeriesFixture::ROUND_EJJ_69;

        $refused = [
            'an event of somebody else beside an own one' => [CompetitionNotEditable::class, self::ORGANISER, [$date => [$round], $foreignDate => [$foreignRound]]],
            'nobody of the team' => [CompetitionNotEditable::class, PlayerFixture::PLAYER_REGULAR, [$date => [$round]]],
            'a foreign round under an own event' => [CompetitionRoundNotFound::class, self::ORGANISER, [$date => [$round, $foreignRound]]],
            'another series, by an admin who may edit both' => [CompetitionRoundNotFound::class, PlayerFixture::PLAYER_ADMIN, [$date => [$round], $foreignDate => [$foreignRound]]],
            'a round of another date of the series' => [CompetitionRoundNotFound::class, self::ORGANISER, [$date => [$round, $otherRound]]],
            'a round deleted meanwhile' => [CompetitionRoundNotFound::class, self::ORGANISER, [$date => [$round, Uuid::uuid7()->toString()]]],
        ];

        foreach ($refused as $case => [$exception, $player, $rounds]) {
            try {
                $this->setUpRounds($rounds, $player);
                self::fail('Not refused: ' . $case);
            } catch (CompetitionNotEditable | CompetitionRoundNotFound $refusal) {
                self::assertSame($exception, $refusal::class, $case);
            }

            self::assertSame([], $this->onlineRounds(), 'All or nothing: ' . $case);
        }
    }

    public function testASeasonCostsStatementsPerDateAndNoReadPerRound(): void
    {
        $this->messageBus->dispatch(new SetUpOnlineVenue(Uuid::uuid7()->toString(), OrganizationFixture::ORGANIZATION_RIVERBEND));
        $rounds = [];

        for ($date = 0; $date < SetUpOnlineTimingForRounds::MAX_DATES; $date++) {
            $competitionId = $this->addDate(10 + $date);
            $rounds[$competitionId] = array_map(fn (): string => $this->addRound($competitionId, 10 + $date), range(1, 6));
        }

        self::getContainer()->get('doctrine')->getManager()->clear();
        $statements = self::getContainer()->get('doctrine.debug_data_holder');
        $statements->reset();

        $result = $this->setUpRounds($rounds);

        /** @var list<array{sql: string}> $executed */
        $executed = $statements->getData()['default'] ?? [];
        $sql = array_column($executed, 'sql');
        self::assertSame(144, $result->rounds);
        self::assertCount(144, $this->onlineRounds());
        $inserts = array_filter($sql, static fn (string $statement): bool => str_starts_with($statement, 'INSERT INTO online_round'));
        self::assertCount(144, $inserts);
        // Per date: its lock, the people without a link, the signal to its open pages, the presets of an event new to online
        // timing (one UPDATE for its lounge, one INSERT for its stage, the first time only) - the rest is read once
        self::assertLessThanOrEqual(24 * 7 + 13, count($sql) - count($inserts), implode("\n", array_unique($sql)));
    }

    public function testTheMessageLocksEveryEventInOneOrderAndHasALimit(): void
    {
        $message = $this->message(['bbbb' => ['2'], 'AAAA' => ['1', '1'], 'aaaa' => ['3']]);

        self::assertSame(['aaaa' => ['1', '3'], 'bbbb' => ['2']], $message->roundIds);
        self::assertSame(CompetitionParticipantsLock::key('aaaa'), $message->lockKey());
        self::assertSame([CompetitionParticipantsLock::key('bbbb')], $message->moreLockKeys());

        $this->expectException(InvalidArgumentException::class);
        $this->message(array_fill_keys(array_map(static fn (int $date): string => 'date-' . $date, range(0, SetUpOnlineTimingForRounds::MAX_DATES)), ['round']));
    }

    /**
     * @param array<string, list<string>> $rounds
     */
    private function setUpRounds(array $rounds, string $player = self::ORGANISER, OnlineCameraMode $cameraMode = OnlineCameraMode::Required): OnlineTimingSetUp
    {
        $result = $this->messageBus->dispatch($this->message($rounds, $player, $cameraMode))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(OnlineTimingSetUp::class, $result);

        return $result;
    }

    /**
     * @param array<string, list<string>> $rounds
     */
    private function message(array $rounds, string $player = self::ORGANISER, OnlineCameraMode $cameraMode = OnlineCameraMode::Required): SetUpOnlineTimingForRounds
    {
        return new SetUpOnlineTimingForRounds(
            seriesId: self::SERIES,
            actingPlayerId: $player,
            roundIds: $rounds,
            cameraMode: $cameraMode,
            confirmation: OnlineConfirmation::Automatic,
            detectionMode: OnlineDetectionMode::On,
            unfinishedMeasure: OnlineUnfinishedMeasure::PiecesPlaced,
            missingPieceRule: OnlineMissingPieceRule::PenaltyFiveSeconds,
            videoEnabled: true,
            participantsSeeEachOther: true,
            publishesItself: true,
            unofficialDays: 21,
        );
    }

    private function addDate(int $inDays): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            "INSERT INTO competition (id, name, slug, is_online, series_id, date_from, is_draft) VALUES (:id, :name, :id, true, :series, (" . TestClock::SQL_NOW . " + INTERVAL '{$inDays} days')::date, true)",
            ['id' => $id, 'name' => 'Date in ' . $inDays, 'series' => self::SERIES],
        );

        return $id;
    }

    private function addRound(string $competitionId, int $inDays, null|string $set = null): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) VALUES (:id, :competition, 'Round', 60, " . TestClock::SQL_NOW . " + INTERVAL '{$inDays} days', :id, 'solo')",
            ['id' => $id, 'competition' => $competitionId],
        );

        if ($set !== null) {
            $this->database->executeStatement("UPDATE competition_round SET {$set} WHERE id = :id", ['id' => $id]);
        }

        return $id;
    }

    private function addParticipant(string $competitionId): void
    {
        $this->database->executeStatement(
            "INSERT INTO competition_participant (id, name, competition_id, source) VALUES (:id, 'Nora Field', :competition, 'imported')",
            ['id' => Uuid::uuid7()->toString(), 'competition' => $competitionId],
        );
    }

    /**
     * @return array<string, array<string, mixed>> by round
     */
    private function onlineRounds(): array
    {
        /** @var array<string, array<string, mixed>> $rows */
        $rows = array_column($this->database->fetchAllAssociative(
            'SELECT online_round.* FROM online_round JOIN competition_round r ON r.id = online_round.round_id JOIN competition c ON c.id = r.competition_id WHERE c.series_id IN (:series, :other) ORDER BY online_round.id',
            ['series' => self::SERIES, 'other' => CompetitionSeriesFixture::SERIES_EJJ],
        ), null, 'round_id');

        return $rows;
    }

    /**
     * @return array<mixed>
     */
    private function tokens(string $competitionId): array
    {
        return $this->database->fetchAllKeyValue('SELECT id, online_token FROM competition_participant WHERE competition_id = :id ORDER BY id', ['id' => $competitionId]);
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineLiveState;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineEventType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Extra time on the hosts' pages (docs/features/online-competitions/extra-time.md "As built: PR 4"): the control room's
 * answer says who stopped and whether at the limit, the live board ranks with the mark and counts who is still going -
 * only in a round with extra time; every other round keeps its keys.
 *
 * The fixture's round has a 60-minute limit; the test clock stands still, so a round "started 65 minutes ago" is 5
 * minutes into its extra time.
 */
final class ExtraTimeHostsTest extends KernelTestCase
{
    use OnlineReviewSeeding;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::ENTRY_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::ENTRY_ANONYMOUS;
    private const int LIMIT_MS = 3_600_000;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testTheControlRoomHearsWhoStoppedAtTheLimitAndWhoLater(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $limitMs = $this->startOnlineRound(65 * 60) + self::LIMIT_MS;
        // Olivia: a stop taken back, then one 1:30 after the limit (within the 2-minute grace); Arthur: 3 minutes after
        $olivia = $this->onlineEntryOf(self::OLIVIA);
        $first = $this->phoneEvent($olivia, OnlineEventType::TimeUpStopped, $limitMs + 10_000);
        $this->phoneEvent($olivia, OnlineEventType::TimeUpStoppedUndone, $limitMs + 20_000, ['eventId' => $first]);
        $this->phoneEvent($olivia, OnlineEventType::TimeUpStopped, $limitMs + 90_000);
        $this->phoneEvent($this->onlineEntryOf(self::ARTHUR), OnlineEventType::TimeUpStopped, $limitMs + 180_000);

        $people = $this->liveParticipants();
        self::assertSame(['momentMs' => $limitMs + 90_000, 'atLimit' => true], $people[self::OLIVIA]['timeUpStop'] ?? null);
        self::assertSame(['momentMs' => $limitMs + 180_000, 'atLimit' => false], $people[self::ARTHUR]['timeUpStop'] ?? null);

        $this->setUpRound(extraMinutes: null);
        foreach ($this->liveParticipants() as $participant) {
            self::assertArrayNotHasKey('timeUpStop', $participant, 'A round without extra time keeps its keys');
        }
    }

    public function testTheBoardRanksWithTheMarkAndCountsWhoIsStillGoing(): void
    {
        $this->setUpRound(extraMinutes: 10);
        $startMs = $this->startOnlineRound(65 * 60);
        $limitMs = $startMs + self::LIMIT_MS;
        // Olivia finishes 2 minutes into the extra time, Arthur a minute before the limit, Nina is still at it
        $this->finishTap($this->onlineEntryOf(self::OLIVIA), $limitMs + 120_000);
        $this->finishTap($this->onlineEntryOf(self::ARTHUR), $limitMs - 60_000);
        $nina = $this->onlineEntryOf($this->enterParticipant('Nina Ninety')->id->toString());
        $nina->readyAt = new \DateTimeImmutable('@' . intdiv($startMs - 60_000, 1000));
        $this->entityManager()->flush();

        $board = $this->board();
        self::assertSame([[3540, null], [3720, true]], array_map(static fn (array $row): array => [$row['seconds'], $row['inExtraTime'] ?? null], $board['rows']));
        self::assertSame([1, 2], array_column($board['rows'], 'place'));
        self::assertSame(1, $board['counts']['stillGoing'] ?? null);

        // After the extra time: nobody is still going, no count
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_round SET stopwatch_started_at = :at WHERE id = :id',
            ['at' => TestClock::now()->modify('-75 minutes')->format('Y-m-d H:i:s'), 'id' => self::ROUND],
        );
        self::assertArrayNotHasKey('stillGoing', $this->board()['counts']);

        $this->setUpRound(extraMinutes: null);
        $board = $this->board();
        self::assertArrayNotHasKey('stillGoing', $board['counts']);
        foreach ($board['rows'] as $row) {
            self::assertArrayNotHasKey('inExtraTime', $row, 'A round without extra time keeps its keys');
        }
    }

    /**
     * @return array<string, array<string, mixed>> by entry id
     */
    private function liveParticipants(): array
    {
        $this->entityManager()->clear();
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        self::assertNotNull($onlineRound);
        $state = json_decode((string) json_encode(self::getContainer()->get(OnlineLiveState::class)->forRound($round, $onlineRound)), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertIsArray($state['participants'] ?? null);
        $people = [];

        foreach ($state['participants'] as $participant) {
            self::assertIsArray($participant);
            $entryId = $participant['entryId'] ?? null;
            self::assertIsString($entryId);
            /** @var array<string, mixed> $participant */
            $people[$entryId] = $participant;
        }

        return $people;
    }

    /**
     * @return array{rows: list<array<string, mixed>>, counts: array<string, int>}
     */
    private function board(): array
    {
        $this->entityManager()->clear();
        $board = self::getContainer()->get(OnlineBoard::class)->fresh(self::ROUND);
        self::assertNotNull($board);

        /** @var array{rows: list<array<string, mixed>>, counts: array<string, int>} $board */
        return $board;
    }

    private function setUpRound(null|int $extraMinutes): OnlineRound
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        $onlineRound->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $onlineRound->changeExtraTime($extraMinutes);
        $this->entityManager()->flush();

        return $onlineRound;
    }
}

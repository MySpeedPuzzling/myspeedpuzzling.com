<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Query\GetDuplicateCandidates;
use SpeedPuzzling\Web\Results\PuzzleMergeOverlapPerson;
use SpeedPuzzling\Web\Services\DuplicateResults\DuplicateClassifier;
use SpeedPuzzling\Web\Services\PuzzleMergeOverlap;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\SeriesEditionScenario;
use SpeedPuzzling\Web\Value\DuplicateTier;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The merge review's "People with results on more than one of these puzzles" (docs/features/puzzle-approvals.md):
 * the same time on two of the puzzles is judged exactly as the duplicate detection judges it once the merge has
 * moved the results onto one puzzle.
 */
final class PuzzleMergeOverlapTest extends KernelTestCase
{
    private SeriesEditionScenario $scenario;
    private string $puzzleA;
    private string $puzzleB;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->scenario = new SeriesEditionScenario(self::getContainer());
        $this->puzzleA = $this->scenario->puzzle('Overlap Lighthouse');
        $this->puzzleB = $this->scenario->puzzle('Overlap Lighthouse (again)');
    }

    public function testWhatTheMergeDoesWithEachPersonOnSeveralPuzzles(): void
    {
        // John: the same time on both, saved with another comment (most likely saved twice), a second solve of B,
        // and a first try on each puzzle
        $johnA = $this->add(PlayerFixture::PLAYER_REGULAR_USER_ID, $this->puzzleA, '00:50:00', '2026-09-10 20:30:00', firstAttempt: true);
        $johnB = $this->add(PlayerFixture::PLAYER_REGULAR_USER_ID, $this->puzzleB, '00:50:00', '2026-09-10 20:30:00', comment: 'Saved again');
        $this->add(PlayerFixture::PLAYER_REGULAR_USER_ID, $this->puzzleB, '00:41:00', '2026-10-01 18:00:00', firstAttempt: true);
        // Michael: the add form sent twice created the puzzle twice - identical copies seconds apart
        $this->add(PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, $this->puzzleA, '01:02:03', '2026-09-12 10:00:00');
        $this->add(PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, $this->puzzleB, '01:02:03', '2026-09-12 10:00:00');
        // Jane (private): two different times - two solves
        $this->add(PlayerFixture::PLAYER_PRIVATE_USER_ID, $this->puzzleA, '00:30:00', '2026-09-01 10:00:00');
        $this->add(PlayerFixture::PLAYER_PRIVATE_USER_ID, $this->puzzleB, '00:35:00', '2026-09-20 10:00:00');
        // Sarah: only one of the puzzles - nobody to talk about
        $this->add(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, $this->puzzleA, '00:50:00', '2026-09-10 20:30:00');

        $overlap = $this->overlapByPlayer();

        self::assertEqualsCanonicalizing(
            [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_PRIVATE],
            array_keys($overlap),
        );

        $john = $overlap[PlayerFixture::PLAYER_REGULAR];
        self::assertFalse($john->masked);
        self::assertSame('John Doe', $john->name);
        self::assertSame([$this->puzzleA, $this->puzzleB], array_keys($john->timesByPuzzle));
        self::assertCount(2, $john->timesByPuzzle[$this->puzzleB]);
        self::assertCount(1, $john->duplicates);
        self::assertSame($johnA, $john->duplicates[0]['older']->timeId);
        self::assertSame($johnB, $john->duplicates[0]['newer']->timeId);
        self::assertSame(DuplicateTier::Strong, $john->duplicates[0]['tier']);
        self::assertTrue($john->firstTryConflict);
        self::assertFalse($john->onlySeparateSolves());

        $michael = $overlap[PlayerFixture::PLAYER_WITH_FAVORITES];
        self::assertSame([DuplicateTier::Certain], array_column($michael->duplicates, 'tier'));
        self::assertFalse($michael->firstTryConflict);

        // Signed out = nobody revealed: the private player is a nameless row, still told apart
        $jane = $overlap[PlayerFixture::PLAYER_PRIVATE];
        self::assertTrue($jane->masked);
        self::assertSame([], $jane->duplicates);
        self::assertTrue($jane->onlySeparateSolves());
    }

    public function testPredictsWhatTheDuplicateDetectionFindsOnceTheResultsAreMoved(): void
    {
        $this->add(PlayerFixture::PLAYER_REGULAR_USER_ID, $this->puzzleA, '00:50:00', '2026-09-10 20:30:00');
        $this->add(PlayerFixture::PLAYER_REGULAR_USER_ID, $this->puzzleB, '00:50:00', '2026-09-10 20:30:00', comment: 'Saved again');
        $this->add(PlayerFixture::PLAYER_REGULAR_USER_ID, $this->puzzleB, '00:55:00', '2026-09-10 21:30:00');
        $this->add(PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, $this->puzzleA, '01:02:03', '2026-09-12 10:00:00');
        $this->add(PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, $this->puzzleB, '01:02:03', '2026-09-12 10:00:00');
        $this->add(PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, $this->puzzleB, '01:02:03', '2026-11-12 10:00:00', groupPlayers: ['A Guest']);

        $predicted = [];

        foreach ($this->overlapByPlayer() as $playerId => $person) {
            foreach ($person->duplicates as $duplicate) {
                $predicted[] = "{$playerId} {$duplicate['older']->timeId} {$duplicate['newer']->timeId} {$duplicate['tier']->value}";
            }
        }

        $database = self::getContainer()->get(Connection::class);
        /** @var array<string, string> $puzzleBefore time id => its puzzle before the merge */
        $puzzleBefore = $database->fetchAllKeyValue(
            'SELECT id, puzzle_id FROM puzzle_solving_time WHERE puzzle_id IN (:a, :b)',
            ['a' => $this->puzzleA, 'b' => $this->puzzleB],
        );

        // What the merge does to the results: every one onto one puzzle
        $database->executeStatement(
            'UPDATE puzzle_solving_time SET puzzle_id = :survivor WHERE puzzle_id = :merged',
            ['survivor' => $this->puzzleA, 'merged' => $this->puzzleB],
        );

        $detected = [];
        $classifier = new DuplicateClassifier();
        $candidates = self::getContainer()->get(GetDuplicateCandidates::class)->ofPeopleOnPuzzle(
            $this->puzzleA,
            [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES],
        );

        foreach ($candidates as $candidate) {
            $classification = $classifier->classify($candidate);

            // Twins that were on one puzzle already are cases today - the merge adds nothing there
            $samePuzzleBefore = $puzzleBefore[$candidate->older->timeId] === $puzzleBefore[$candidate->newer->timeId];

            if ($classification !== null && $samePuzzleBefore === false) {
                $detected[] = "{$candidate->personId} {$candidate->older->timeId} {$candidate->newer->timeId} {$classification->tier->value}";
            }
        }

        // John's pair (another solve that day makes it a practice session - possible), Michael's resent form (certain)
        // and his pair copy of another day saved right after it (possible)
        self::assertCount(3, $predicted);
        self::assertEqualsCanonicalizing($detected, $predicted);
    }

    public function testNobodyOnSeveralPuzzlesIsAnEmptyList(): void
    {
        $this->add(PlayerFixture::PLAYER_REGULAR_USER_ID, $this->puzzleA, '00:50:00', '2026-09-10 20:30:00');
        $this->add(PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, $this->puzzleB, '00:50:00', '2026-09-10 20:30:00');

        self::assertSame([], self::getContainer()->get(PuzzleMergeOverlap::class)->of([$this->puzzleA, $this->puzzleB]));
        self::assertSame([], self::getContainer()->get(PuzzleMergeOverlap::class)->of([$this->puzzleA]));
    }

    /**
     * @return array<string, PuzzleMergeOverlapPerson>
     */
    private function overlapByPlayer(): array
    {
        $overlap = [];

        foreach (self::getContainer()->get(PuzzleMergeOverlap::class)->of([$this->puzzleA, $this->puzzleB]) as $person) {
            $overlap[$person->playerId] = $person;
        }

        return $overlap;
    }

    /**
     * @param list<string> $groupPlayers
     */
    private function add(string $userId, string $puzzleId, string $time, string $finishedAt, bool $firstAttempt = false, null|string $comment = null, array $groupPlayers = []): string
    {
        $timeId = Uuid::uuid7();

        $this->scenario->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: $userId,
            puzzleId: $puzzleId,
            competitionId: null,
            time: $time,
            comment: $comment,
            finishedPuzzlesPhoto: null,
            groupPlayers: $groupPlayers,
            finishedAt: new DateTimeImmutable($finishedAt),
            firstAttempt: $firstAttempt,
            unboxed: false,
        ));

        return $timeId->toString();
    }
}

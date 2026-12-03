<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Query\GetMyRelaxSolves;
use SpeedPuzzling\Web\Results\MyRelaxSolve;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\PuzzlersGroup;
use SpeedPuzzling\Web\Value\PuzzlingType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "My attempts" on the puzzle page: the viewer's own relax solves of a puzzle - solo rows they own, pair/team rows they
 * are a member of; never a timed row, never someone else's
 */
final class GetMyRelaxSolvesTest extends KernelTestCase
{
    private GetMyRelaxSolves $query;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->query = $container->get(GetMyRelaxSolves::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
    }

    public function testOwnSoloRelaxSolve(): void
    {
        $solves = $this->query->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_1000_02);

        self::assertSame([PuzzleSolvingTimeFixture::TIME_46_RELAX_NO_FINISHED_AT], $this->timeIds($solves));
        self::assertSame(PuzzlingType::Solo, $solves[0]->puzzlingType);
        self::assertNull($solves[0]->finishedAt);
        self::assertTrue($solves[0]->editable);
    }

    public function testSomeoneElsesRelaxSolveIsNotMine(): void
    {
        self::assertSame([], $this->query->forPuzzle(PlayerFixture::PLAYER_PRIVATE, PuzzleFixture::PUZZLE_1000_02));
    }

    public function testTimedSolvesAreLeftOut(): void
    {
        // PLAYER_REGULAR solved PUZZLE_500_02 three times, all timed
        self::assertSame([], $this->query->forPuzzle(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02));
    }

    public function testPairRelaxSolveBelongsToEveryMember(): void
    {
        $timeId = $this->seedPairRelaxSolve(PuzzleFixture::PUZZLE_500_02, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE);

        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE] as $member) {
            $solves = $this->query->forPuzzle($member, PuzzleFixture::PUZZLE_500_02);

            self::assertSame([$timeId], $this->timeIds($solves));
            self::assertSame(PuzzlingType::Duo, $solves[0]->puzzlingType);
            self::assertTrue($solves[0]->editable);
        }

        self::assertSame([], $this->query->forPuzzle(PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_500_02));
    }

    public function testInvalidIdsAnswerNothing(): void
    {
        self::assertSame([], $this->query->forPuzzle('not-a-uuid', PuzzleFixture::PUZZLE_1000_02));
        self::assertSame([], $this->query->forPuzzle(PlayerFixture::PLAYER_REGULAR, 'not-a-uuid'));
    }

    /**
     * @param list<MyRelaxSolve> $solves
     * @return list<string>
     */
    private function timeIds(array $solves): array
    {
        return array_map(static fn (MyRelaxSolve $solve): string => $solve->timeId, $solves);
    }

    private function seedPairRelaxSolve(string $puzzleId, string $owner, string $partner): string
    {
        $puzzle = $this->entityManager->find(Puzzle::class, $puzzleId);
        $ownerPlayer = $this->entityManager->find(Player::class, $owner);
        $partnerPlayer = $this->entityManager->find(Player::class, $partner);
        self::assertNotNull($puzzle);
        self::assertNotNull($ownerPlayer);
        self::assertNotNull($partnerPlayer);

        $puzzlers = [];

        foreach ([$ownerPlayer, $partnerPlayer] as $participant) {
            $puzzlers[] = new Puzzler(
                playerId: $participant->id->toString(),
                playerName: $participant->name,
                playerCode: $participant->code,
                playerCountry: null,
                isPrivate: false,
            );
        }

        $id = Uuid::uuid7();
        $now = TestClock::now()->modify('-1 day');

        $this->entityManager->persist(new PuzzleSolvingTime(
            id: $id,
            secondsToSolve: null,
            player: $ownerPlayer,
            puzzle: $puzzle,
            trackedAt: $now,
            verified: true,
            team: new PuzzlersGroup(teamId: 'team-test-relax-pair', puzzlers: $puzzlers),
            finishedAt: $now,
            comment: null,
            finishedPuzzlePhoto: null,
            firstAttempt: false,
            unboxed: false,
        ));
        $this->entityManager->flush();
        $this->entityManager->clear();

        return $id->toString();
    }
}

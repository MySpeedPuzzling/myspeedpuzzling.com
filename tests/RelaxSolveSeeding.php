<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Services\PuzzlingTeamResolver;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\PuzzlersGroup;

/**
 * Relax solves - solved, no time (docs/features/relax-solves.md) - added inside a test, never as global fixtures: they
 * count in the statistics of every player and puzzle, so a global row would move numbers in unrelated tests. Through
 * the entity's constructor and a flush; DAMA rolls everything back with the test.
 */
trait RelaxSolveSeeding
{
    /**
     * A solo relax solve, or a pair's/team's when $puzzlers is given: player ids, or names of guests
     *
     * @param null|list<string> $puzzlers every member of the pair/team, the tracker included
     * @param null|int $daysAgo null = no date (finished_at cleared)
     */
    protected function seedRelaxSolve(
        string $trackerId,
        string $puzzleId,
        null|array $puzzlers = null,
        null|int $daysAgo = 3,
        null|string $photo = null,
        bool $suspicious = false,
        bool $firstAttempt = false,
    ): PuzzleSolvingTime {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $tracker = $entityManager->find(Player::class, $trackerId);
        self::assertNotNull($tracker);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($puzzle);

        $group = null;

        if ($puzzlers !== null) {
            $members = [];

            foreach ($puzzlers as $puzzler) {
                $player = Uuid::isValid($puzzler) ? $entityManager->find(Player::class, $puzzler) : null;
                $members[] = $player !== null
                    ? new Puzzler(playerId: $player->id->toString(), playerName: $player->name, playerCode: $player->code, playerCountry: null, isPrivate: false)
                    : new Puzzler(playerId: null, playerName: $puzzler, playerCode: null, playerCountry: null, isPrivate: false);
            }

            self::assertNotEmpty($members);
            $group = new PuzzlersGroup(teamId: null, puzzlers: $members);
        }

        $solvedAt = TestClock::now()->modify('-' . ($daysAgo ?? 30) . ' days');

        $time = new PuzzleSolvingTime(
            id: Uuid::uuid7(),
            secondsToSolve: null,
            player: $tracker,
            puzzle: $puzzle,
            trackedAt: $solvedAt,
            verified: false,
            team: $group,
            finishedAt: $daysAgo === null ? null : $solvedAt,
            comment: null,
            finishedPuzzlePhoto: $photo,
            firstAttempt: $firstAttempt,
            unboxed: false,
            suspicious: $suspicious,
            puzzlingTeam: self::getContainer()->get(PuzzlingTeamResolver::class)->resolve($group),
        );
        $entityManager->persist($time);
        $entityManager->flush();

        return $time;
    }
}

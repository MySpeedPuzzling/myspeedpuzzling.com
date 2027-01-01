<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Entity\StopwatchPerson;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyStarted;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Repository\StopwatchRepository;
use SpeedPuzzling\Web\Value\StopwatchStatus;

/**
 * Everybody at their own pace (StopwatchKind::Each): only the start is common, and everybody who joined gets an ordinary stopwatch
 * of their own that begins with it. From there on it is theirs, and its handlers know nothing of the others
 */
readonly final class StopwatchCommonStart
{
    /** Later than that the others are in the middle of it */
    private const int SECONDS_TO_GO_BACK = 60;

    public function __construct(
        private StopwatchRepository $stopwatchRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private StopwatchNews $stopwatchNews,
        private GetUserBlocks $getUserBlocks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The owner tapped Start. With a block between the two, made while they waited, their page has lost the stopwatch already
     * (GetStopwatchToJoin): a clock that runs on their phone would come from nowhere
     */
    public function forEverybody(Stopwatch $shared): void
    {
        $joined = [];

        foreach ($this->stopwatchPersonRepository->withThoseGone($shared) as $person) {
            if ($person->isJoined() && $person->player !== null) {
                $joined[$person->player->id->toString()] = $person;
            }
        }

        $blocked = $this->getUserBlocks->blockedEitherWay($shared->player->id->toString(), array_keys($joined));

        foreach ($joined as $playerId => $person) {
            if (in_array($playerId, $blocked, true)) {
                $person->leaves($this->clock->now());
            } else {
                $this->giveClock($person);
            }
        }
    }

    /**
     * Somebody joined one that runs. Who left and comes back finds the clock they had
     */
    public function forLatecomer(StopwatchPerson $person): void
    {
        if ($person->ownStopwatch !== null) {
            $person->hasClock($person->ownStopwatch);

            return;
        }

        $this->giveClock($person);
    }

    /**
     * A clock with a common start is set back to 0:00 or deleted by the one it belongs to: they are off the list
     */
    public function withoutClock(Stopwatch $own): void
    {
        $person = $this->stopwatchPersonRepository->withClock($own);

        if ($person === null) {
            return;
        }

        if ($person->isJoined()) {
            $this->stopwatchNews->tell($person->stopwatch, $this->stopwatchPersonRepository->withThoseGone($person->stopwatch), except: $own->player);
        }

        $person->givesUpTheirClock($this->clock->now());
    }

    /**
     * "Back to 0:00" for everybody takes the others' clocks away. Only when nobody loses anything: right after the start and while all
     * of them still run. The moment the server hears of it counts, not that of the tap: one that waited on a phone without a
     * connection would stop a table in the middle of its puzzles
     *
     * @param list<StopwatchPerson> $everybody
     * @return list<Stopwatch>
     *
     * @throws StopwatchAlreadyStarted
     */
    public function clocksThatMayGo(Stopwatch $shared, array $everybody): array
    {
        $clocks = [];

        foreach ($everybody as $person) {
            if ($person->isJoined() && $person->ownStopwatch !== null) {
                // Nobody stops theirs in this very moment
                $clocks[] = $this->stopwatchRepository->getForPeople($person->ownStopwatch->id->toString());
            }
        }

        if ($clocks === []) {
            return [];
        }

        $isTooLate = $shared->startedAt() === null || $this->clock->now() >= self::lastMomentToGoBack($shared->startedAt());

        if ($isTooLate || array_any($clocks, static fn (Stopwatch $clock): bool => $clock->status !== StopwatchStatus::Running || $clock->lapCount() > 1)) {
            throw new StopwatchAlreadyStarted();
        }

        return $clocks;
    }

    private static function lastMomentToGoBack(DateTimeImmutable $startedAt): DateTimeImmutable
    {
        return $startedAt->modify(sprintf('+%d seconds', self::SECONDS_TO_GO_BACK));
    }

    private function giveClock(StopwatchPerson $person): void
    {
        // Only a player can join, a guest is a name
        if ($person->player === null) {
            return;
        }

        $own = Stopwatch::withTheStartOf(
            $person->stopwatch,
            Uuid::uuid7(),
            $person->player,
            $this->puzzleFor($person->stopwatch, $person->player),
            $person->doneAfterMilliseconds,
        );

        $this->stopwatchRepository->save($own);
        $person->hasClock($own);
    }

    /**
     * A puzzle a competition keeps secret from them is not named on their own stopwatch either: they choose one later
     */
    private function puzzleFor(Stopwatch $shared, Player $player): null|Puzzle
    {
        if ($shared->puzzle === null) {
            return null;
        }

        try {
            $this->secretPuzzleAccess->assertPuzzleUsableBy($shared->puzzle, $player->id->toString());
        } catch (PuzzleNotFound) {
            return null;
        }

        return $shared->puzzle;
    }
}

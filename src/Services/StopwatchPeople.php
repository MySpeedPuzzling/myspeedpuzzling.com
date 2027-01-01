<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Entity\StopwatchPerson;
use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\TooManyStopwatchPeople;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StopwatchPersonRepository;
use SpeedPuzzling\Web\Value\TeamComposition;

/**
 * Puts people into a stopwatch, read exactly as the add form reads them (PuzzlersGrouping): what the list holds is what the
 * result gets later
 */
readonly final class StopwatchPeople
{
    public function __construct(
        private PuzzlersGrouping $puzzlersGrouping,
        private PlayerRepository $playerRepository,
        private StopwatchPersonRepository $stopwatchPersonRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Who is in it already stays once
     *
     * @param list<string> $people "#CODE" or the name of a guest
     *
     * @return list<StopwatchPerson> who is new on the list, or back on it
     *
     * @throws TooManyStopwatchPeople
     */
    public function add(Stopwatch $stopwatch, Player $addedBy, array $people): array
    {
        try {
            $group = $this->puzzlersGrouping->assembleGroup($stopwatch->player, $people);
        } catch (CanNotAssembleEmptyGroup) {
            // Only the owner's own code
            return [];
        }

        $everybody = $this->stopwatchPersonRepository->withThoseGone($stopwatch);
        $position = $everybody === [] ? 0 : $everybody[count($everybody) - 1]->position + 1;
        $keys = [];
        $gone = [];

        foreach ($everybody as $person) {
            if ($person->isGone()) {
                $gone[$person->memberKey()] = $person;
            } else {
                $keys[] = $person->memberKey();
            }
        }

        /** @var array<int, StopwatchPerson> $new by their place in the list */
        $new = [];

        foreach ($group->puzzlers ?? [] as $puzzler) {
            if ($puzzler->playerId === $stopwatch->player->id->toString()) {
                continue;
            }

            $guestName = TeamComposition::cleanGuestName($puzzler->playerName ?? '');

            // "#" alone
            if ($puzzler->playerId === null && $guestName === '') {
                continue;
            }

            $person = new StopwatchPerson(
                id: Uuid::uuid7(),
                stopwatch: $stopwatch,
                player: $puzzler->playerId !== null ? $this->playerRepository->get($puzzler->playerId) : null,
                guestName: $puzzler->playerId === null ? $guestName : null,
                addedBy: $addedBy,
                addedAt: $this->clock->now(),
                position: $position,
            );

            if (in_array($person->memberKey(), $keys, true)) {
                continue;
            }

            $keys[] = $person->memberKey();
            $new[$position] = $gone[$person->memberKey()] ?? $person;
            $position++;
        }

        // Before anybody is changed: too many adds nobody
        if (count($keys) > PuzzlersGrouping::MOST_CO_PUZZLERS) {
            throw new TooManyStopwatchPeople();
        }

        foreach ($new as $place => $person) {
            if ($person->isGone()) {
                $person->comesBack($place);
            }

            $this->stopwatchPersonRepository->save($person);
        }

        return array_values($new);
    }
}

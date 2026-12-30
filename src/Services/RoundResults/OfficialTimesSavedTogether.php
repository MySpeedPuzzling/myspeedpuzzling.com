<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\RoundResults;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetOwnResultsOnPuzzles;
use SpeedPuzzling\Web\Results\OwnOfficialTime;
use SpeedPuzzling\Web\Results\OwnResultOnPuzzle;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeFormCheck;
use SpeedPuzzling\Web\Services\UnfinishedResults\UnfinishedResultForm;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * Which official times get a tick on "Your official times" and are saved together, without the add form
 * (docs/features/competitions-management/official-results.md "Several at once"): only those about which the form would
 * have nothing to ask. The page and the save (AddOfficialTimeToProfileHandler) both ask here, so a tick that was offered
 * is refused only when something changed meanwhile.
 *
 * Added one by one instead - the page never says why:
 *  - a pair's or team's: who was there is the player's to check;
 *  - one that may be a time they have already, that links one, or that waits to be shown;
 *  - any other result of theirs on that puzzle, or an unclaimed imported one with the same time: is it the same solve,
 *    and which was the first try? Two official times on one puzzle ask the same;
 *  - a time the form asks about ("Is it right?");
 *  - a round whose day is not known: the player knows it, the round does not.
 */
readonly final class OfficialTimesSavedTogether
{
    // Each is saved in a transaction of its own, all in one request
    public const int AT_ONCE = 20;

    public function __construct(
        private GetOwnResultsOnPuzzles $getOwnResultsOnPuzzles,
        private SuspiciousTimeFormCheck $suspiciousTimeFormCheck,
        private UnfinishedResultForm $unfinishedResultForm,
    ) {
    }

    /**
     * @param list<OwnOfficialTime> $times all of the event's
     * @param int $atLeast fewer than these: none - one time alone has its own button
     * @param list<string> $except rows without a tick (OfficialTimeChoice::key())
     * @return list<OwnOfficialTime> the same ones, in the same order
     */
    public function mark(array $times, string $competitionId, string $playerId, string $playerCode, int $atLeast = 1, array $except = []): array
    {
        $onPuzzle = array_count_values(array_map(static fn (OwnOfficialTime $time): string => strtolower($time->puzzleId), $times));
        $candidates = array_filter(
            $times,
            fn (OwnOfficialTime $time): bool => $time->isToAdd()
                && in_array($time->choice()->key(), $except, true) === false
                && $time->round->category === RoundCategory::Solo
                && $time->round->dayKnown
                && $onPuzzle[strtolower($time->puzzleId)] === 1
                && ($time->seconds !== null || ($time->piecesPlaced !== null && $this->unfinishedResultForm->isEnabled())),
        );

        if ($candidates === [] || count($candidates) < $atLeast) {
            return $times;
        }

        $own = $this->getOwnResultsOnPuzzles->of($playerId, $competitionId, array_values(array_map(
            static fn (OwnOfficialTime $time): string => strtolower($time->puzzleId),
            $candidates,
        )));

        $candidates = array_filter($candidates, function (OwnOfficialTime $time) use ($own, $playerId, $playerCode): bool {
            if (array_any($own[strtolower($time->puzzleId)] ?? [], static fn (OwnResultOnPuzzle $result): bool => $result->isUnclaimed === false || $result->hasResultOf($time))) {
                return false;
            }

            return $time->seconds === null || $this->suspiciousTimeFormCheck->forNewResult(
                viewerPlayerId: $playerId,
                viewerCode: $playerCode,
                puzzleId: $time->puzzleId,
                groupPlayers: [],
                solvedAt: new DateTimeImmutable($time->round->localStartsAt()->format('Y-m-d')),
                seconds: $time->seconds,
            )?->isRaised() !== true;
        });

        if (count($candidates) < $atLeast) {
            return $times;
        }

        return array_values(array_map(
            static fn (OwnOfficialTime $time, int $index): OwnOfficialTime => isset($candidates[$index]) ? $time->savedTogether() : $time,
            $times,
            array_keys($times),
        ));
    }

    /**
     * The very result is on the player's profile already - this tap, or one before it, has done its work
     */
    public function isOnProfile(OwnOfficialTime $time, string $competitionId, string $playerId): bool
    {
        return array_any(
            $this->getOwnResultsOnPuzzles->of($playerId, $competitionId, [strtolower($time->puzzleId)])[strtolower($time->puzzleId)] ?? [],
            static fn (OwnResultOnPuzzle $result): bool => $result->isOnProfileAs($time),
        );
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;

/**
 * What came of the partners somebody named at check-in (VenueTeamWriter): what the check-in's record keeps for a
 * take-back, the personal links that lead to another pair/team now, and whom they are in with, per round
 *
 * @phpstan-import-type CameWith from OnlineCheckInRequest
 */
readonly final class VenueTeamsMade
{
    /**
     * @param list<CameWith> $cameWith
     * @param list<string> $changedTokens
     * @param list<array{round: string, names: list<string>}> $partners the organiser's names - only for somebody who is in
     * @param list<string> $notMade round ids: a partner's phone joined the round a moment ago - a host decides
     */
    public function __construct(
        public array $cameWith = [],
        public array $changedTokens = [],
        public array $partners = [],
        public array $notMade = [],
        /** @var list<array{round: string, names: list<string>}> who has nobody to play with since somebody left their pair */
        public array $leftAlone = [],
    ) {
    }

    /**
     * How many people nobody had on the list came of it
     */
    public function newPeople(): int
    {
        return count(array_filter(array_merge(...array_column($this->cameWith, 'participants')), static fn (array $one): bool => $one['created']));
    }
}

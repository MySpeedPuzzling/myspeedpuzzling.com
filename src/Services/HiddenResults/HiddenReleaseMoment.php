<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HiddenResults;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;
use SpeedPuzzling\Web\Query\GetHiddenUntilRounds;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Value\HiddenUntil;

/**
 * The moment a hidden result may keep (save and Change time): a set time inside the window again, a round looked up
 * again with GetHiddenUntilRounds (the list the form showed may be old) at its start as stored now.
 */
readonly final class HiddenReleaseMoment
{
    public function __construct(
        private GetHiddenUntilRounds $getHiddenUntilRounds,
        private CompetitionRoundRepository $competitionRoundRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{HiddenUntil, null|CompetitionRound}
     * @throws InvalidHiddenUntil
     */
    public function confirm(HiddenUntil $hiddenUntil, string $playerId): array
    {
        $now = $this->clock->now();

        if ($hiddenUntil->roundId === null) {
            return [HiddenUntil::at($hiddenUntil->releaseAt, $hiddenUntil->timezone ?? 'UTC', $now), null];
        }

        $round = $this->getHiddenUntilRounds->pickable($playerId, $hiddenUntil->roundId, $now);

        if ($round === null) {
            throw new InvalidHiddenUntil(InvalidHiddenUntil::ROUND_NOT_PICKABLE);
        }

        return [
            HiddenUntil::ofRound($round->roundId, $round->startsAt, $now),
            $this->competitionRoundRepository->get($round->roundId),
        ];
    }
}

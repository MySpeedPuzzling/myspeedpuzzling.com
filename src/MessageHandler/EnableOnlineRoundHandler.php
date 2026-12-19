<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineTimingNotAvailable;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePersonalLinks;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineTimingAvailability;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Turns online timing on for a round (docs/features/online-competitions/README.md): its OnlineRound with the defaults
 * (the simple timer with automatic confirmation - join-link.md D3, D4 -, detection off, no video, pieces left, complete
 * puzzle required; publishing its results by itself when the event's organisation has a venue - venue-parts.md §2), and a
 * personal link for every participant of the event who is going and has none. Again on a round that has it = only the missing links.
 */
#[AsMessageHandler]
readonly final class EnableOnlineRoundHandler
{
    public function __construct(
        private CompetitionRoundRepository $competitionRoundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private PlayerRepository $playerRepository,
        private OnlinePersonalLinks $onlinePersonalLinks,
        private ClockInterface $clock,
        private OnlineVenueRepository $onlineVenueRepository,
    ) {
    }

    /**
     * @return int how many participants got a personal link
     *
     * @throws CompetitionRoundNotFound
     * @throws OnlineTimingNotAvailable
     */
    public function __invoke(EnableOnlineRound $message): int
    {
        $round = $this->competitionRoundRepository->get($message->roundId);
        $competition = $round->competition;
        $competitionId = $competition->id->toString();

        // The caller was authorised for this competition only
        if ($competitionId !== strtolower($message->competitionId)) {
            throw new CompetitionRoundNotFound();
        }

        $availability = OnlineTimingAvailability::ofRound($round);

        if ($availability->isAvailable() === false) {
            throw new OnlineTimingNotAvailable($availability);
        }

        $now = $this->clock->now();

        if ($this->onlineRoundRepository->ofRound($round->id->toString()) === null) {
            $onlineRound = new OnlineRound(
                id: Uuid::uuid7(),
                round: $round,
                enabledAt: $now,
                enabledBy: $this->playerRepository->get($message->actingPlayerId),
            );
            // join-link.md D3, D4: a round turned on from now on is the simple timer, its times recorded automatically -
            // the camera stays one switch away (the database default `required` / `review` keeps the older rounds)
            $onlineRound->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
            // venue-parts.md §2 "Publishing", §5: a round of an organisation with a venue publishes its results by
            // itself and takes unofficial results for VENUE_UNOFFICIAL_DAYS after its end
            $organization = $competition->organization ?? $competition->series?->organization;

            if ($organization !== null && $this->onlineVenueRepository->findOfOrganization($organization->id->toString()) !== null) {
                $onlineRound->changePublishing(true);
                $onlineRound->changeUnofficialDays(OnlineRound::VENUE_UNOFFICIAL_DAYS);
            }

            $this->onlineRoundRepository->save($onlineRound);
        }

        return $this->onlinePersonalLinks->giveMissing($competitionId, $now);
    }
}

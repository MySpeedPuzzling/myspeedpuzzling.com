<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use SpeedPuzzling\Web\Message\AskToStage;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Services\Stage\StageGuestRules;
use SpeedPuzzling\Web\Services\Stage\StageGuests;
use SpeedPuzzling\Web\Services\Stage\StageGuestLeaves;
use SpeedPuzzling\Web\Services\Stage\StageSpotlight;
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use SpeedPuzzling\Web\Value\StudioPlace;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Ask to the stage" (docs/features/online-competitions/venue-parts.md §3 "People on the stage"): a StudioInvite with
 * `place = stage`. Refused (StudioInviteRefused, nothing written) by the same rules as their "Join" (StageGuestRules:
 * nobody still solving - the lounge's own rule -, taken out, a closed lounge, outside the hall), while they have an open
 * invitation to the stage that day (`already_invited`), and when StageGuests::MAX people stand on the stage or are asked
 * already (`stage_full`). Returns the new invitation; the controller tells the person's page once it is committed.
 */
#[AsMessageHandler]
readonly final class AskToStageHandler
{
    public function __construct(
        private CompetitionRoundRepository $competitionRoundRepository,
        private CompetitionParticipantRepository $competitionParticipantRepository,
        private StudioInviteRepository $studioInviteRepository,
        private PlayerRepository $playerRepository,
        private StageGuestRules $stageGuestRules,
        private StageSpotlight $stageSpotlight,
        private StageGuestLeaves $stageGuestLeaves,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws StudioInviteRefused
     */
    public function __invoke(AskToStage $message): StudioInvite
    {
        $round = $this->competitionRoundRepository->get($message->roundId);
        $participant = $this->competitionParticipantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);
        $day = $this->stageGuestRules->dayOf($message->competitionId, $message->scope, $round)
            ?? throw new CompetitionRoundNotFound();
        $participantId = $participant->id->toString();

        $this->stageGuestRules->assertMayStand($day, $participant, $round, $message->identity);

        $now = $this->clock->now();
        $host = $this->playerRepository->get($message->hostPlayerId);
        $shown = $this->stageSpotlight->tidy($day, $this->stageSpotlight->stageOf($day), $host);
        $places = count($shown);

        foreach ($this->studioInviteRepository->openOnStage($day->roundIds()) as $open) {
            $theirs = $open->participant->id->toString() === $participantId;

            if ($open->isOpenAt($now) === false) {
                $open->expire();

                continue;
            }

            $joined = $open->statusAt($now) === StudioInviteStatus::Joined;
            $guestId = $open->participant->id->toString();

            // Joined, but off the stage since (solving again, muted, gone, taken out - StageGuests): over as by a host's
            // Thank you - the lounge camera the stage turned on goes with it - and the place is free
            if ($joined && in_array($guestId, $shown, true) === false) {
                $this->stageGuestLeaves->leave($day, $open, $host);

                continue;
            }

            if ($theirs) {
                throw StudioInviteRefused::alreadyInvited($open);
            }

            // Asked and not answered yet: their place is kept for the two minutes
            if ($joined === false) {
                $places++;
            }
        }

        if ($places >= StageGuests::MAX) {
            throw StudioInviteRefused::because(StudioInviteRefused::STAGE_FULL);
        }

        $invite = new StudioInvite(
            id: Uuid::isValid($message->inviteId) ? Uuid::fromString($message->inviteId) : Uuid::uuid7(),
            round: $round,
            participant: $participant,
            invitedBy: $host,
            invitedAt: $now,
            place: StudioPlace::Stage,
        );
        $this->studioInviteRepository->save($invite);

        return $invite;
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * "You have a spot at …" (docs/features/competitions-management/registration.md "A spot from the waitlist"): beside the
 * e-mail that says the same, for somebody with an account. Nothing for a draft - its page answers 404 - nor once the event
 * is over: switching the management off then empties the waitlist too, and gives nobody a spot. Nothing for an organiser who
 * gives one to themselves.
 *
 * Called in the transaction of the change (persist only).
 */
readonly final class SpotGivenNotifications
{
    public function __construct(
        private NotificationRepository $notificationRepository,
        private ClockInterface $clock,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * @param list<CompetitionRound> $rounds the ones they got a spot in, where people choose their rounds
     */
    public function tell(CompetitionParticipant $participant, array $rounds = []): void
    {
        $competition = $participant->competition;
        $now = $this->clock->now();

        $player = $participant->player;

        if ($player === null || $competition->isPubliclyVisible() === false || $competition->isOver($now)) {
            return;
        }

        if ($this->retrieveLoggedUserProfile->getProfile()?->playerId === $player->id->toString()) {
            return;
        }

        $round = count($rounds) === 1 ? $rounds[0] : null;
        $told = $this->notificationRepository->findSpotGiven($participant, $round);

        // Given, taken back and given again: the same line, on top once more
        if ($told !== null) {
            $told->happenedAgain($now);

            return;
        }

        $this->notificationRepository->save(new Notification(
            id: Uuid::uuid7(),
            player: $player,
            type: NotificationType::SpotGiven,
            notifiedAt: $now,
            targetCompetitionRound: $round,
            targetCompetitionParticipant: $participant,
        ));
    }
}

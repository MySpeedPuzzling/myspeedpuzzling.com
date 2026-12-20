<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Query\GetCompetitionOrganisers;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * "Somebody solved Round 1 in advance", "Somebody asks to solve it" (docs/features/online-competitions/venue-parts.md §7): to the event's organisers,
 * in-app only, one while unread per organiser and round. It names nobody: who it was is read on the hosts' page only.
 * Called under the participants' lock (SendAdvanceRun), so two recordings sent at once leave one notification.
 */
readonly final class AdvanceRecordingNotifications
{
    public function __construct(
        private NotificationRepository $notificationRepository,
        private GetCompetitionOrganisers $getCompetitionOrganisers,
        private PlayerRepository $playerRepository,
    ) {
    }

    public function sent(OnlineAdvanceRun $run, DateTimeImmutable $now): void
    {
        $this->tell(NotificationType::AdvanceRecordingSent, $run->onlineEntry->entry->round, $run->onlineEntry->entry->participant->player?->id->toString(), $now);
    }

    /**
     * A name waits at the round's private address for a host's answer (AskToSolveInAdvance - under the same lock)
     */
    public function asked(CompetitionRound $round, null|string $askerId, DateTimeImmutable $now): void
    {
        $this->tell(NotificationType::AdvanceSolveAsked, $round, $askerId, $now);
    }

    private function tell(NotificationType $type, CompetitionRound $round, null|string $byPlayerId, DateTimeImmutable $now): void
    {
        foreach ($this->getCompetitionOrganisers->playerIds($round->competition->id->toString()) as $organiserId) {
            if ($byPlayerId === $organiserId || $this->notificationRepository->hasUnreadOfRound($organiserId, $round->id->toString(), $type)) {
                continue;
            }

            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $this->playerRepository->get($organiserId),
                type: $type,
                notifiedAt: $now,
                targetCompetitionRound: $round,
            ));
        }
    }
}

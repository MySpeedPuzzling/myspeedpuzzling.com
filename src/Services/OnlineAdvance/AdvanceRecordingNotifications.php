<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Query\GetCompetitionOrganisers;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * "Somebody solved Round 1 in advance" (docs/features/online-competitions/venue-parts.md §7): to the event's organisers,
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
        $round = $run->onlineEntry->entry->round;
        $sender = $run->onlineEntry->entry->participant->player?->id->toString();

        foreach ($this->getCompetitionOrganisers->playerIds($round->competition->id->toString()) as $organiserId) {
            if ($sender === $organiserId || $this->notificationRepository->hasUnreadAdvanceRecordingSent($organiserId, $round->id->toString())) {
                continue;
            }

            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $this->playerRepository->get($organiserId),
                type: NotificationType::AdvanceRecordingSent,
                notifiedAt: $now,
                targetCompetitionRound: $round,
            ));
        }
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\EventPhotos;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\GetCompetitionOrganisers;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * "New community photos at {event}" (docs/features/galleries.md §4.8, Q 9) - in-app only, no e-mail, no push
 * (PushComposer answers null for it). Called by RecordEventPhotoHandler in the transaction of the row it tells about,
 * under the event's lock (RecordEventPhoto is SerializedByLock), so uploads running side by side leave one notification.
 *
 * Every organiser of the event (GetCompetitionOrganisers - an admin only when on the team) but the uploader, at most one
 * unread per organiser and event. No actor: the notification names no uploader (a private one stays unnamed to the
 * organisers), and the notifications page's block filter on the actor never drops it for an organiser who blocked one
 * of the uploaders.
 */
readonly final class EventPhotoNotifications
{
    public function __construct(
        private NotificationRepository $notificationRepository,
        private GetCompetitionOrganisers $getCompetitionOrganisers,
        private PlayerRepository $playerRepository,
    ) {
    }

    public function added(Competition $competition, Player $uploader, DateTimeImmutable $now): void
    {
        $competitionId = $competition->id->toString();

        foreach ($this->getCompetitionOrganisers->playerIds($competitionId) as $organiserId) {
            if (strtolower($uploader->id->toString()) === strtolower($organiserId)) {
                continue;
            }

            if ($this->notificationRepository->hasUnreadEventCommunityPhotosAdded($organiserId, $competitionId)) {
                continue;
            }

            $this->notificationRepository->save(new Notification(
                id: Uuid::uuid7(),
                player: $this->playerRepository->get($organiserId),
                type: NotificationType::EventCommunityPhotosAdded,
                notifiedAt: $now,
                targetCompetition: $competition,
            ));
        }
    }
}

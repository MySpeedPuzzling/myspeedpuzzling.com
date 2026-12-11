<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\NotificationCounts;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use SpeedPuzzling\Web\Entity\Notification;

/**
 * Every bell row written through the entity - a new Notification, a reopened one (happenedAgain()), one read by a
 * result's thread (readBy()), a removed one - notes its reader for the live bell (NotificationCountChanges). The bulk
 * statements of NotificationRepository note theirs themselves.
 */
#[AsEntityListener(event: Events::postPersist, method: 'changed', entity: Notification::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'changed', entity: Notification::class)]
#[AsEntityListener(event: Events::postRemove, method: 'changed', entity: Notification::class)]
readonly final class NotificationCountListener
{
    public function __construct(
        private NotificationCountChanges $changes,
    ) {
    }

    public function changed(Notification $notification): void
    {
        $this->changes->changed($notification->player->id->toString());
    }
}

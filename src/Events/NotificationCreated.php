<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Events;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * A bell notification was created, or several of one kind for one player in the same save (MergedDomainEvent) - their pushes go
 * out from here (docs/features/mobile-apps/push-notifications.md). Not for the rows about an added time, which are inserted
 * in bulk with SQL: NotifyWhenPuzzleSolved asks for their push itself (PushTimeAddedWithYou, PushFollowedPlayerTime).
 */
readonly final class NotificationCreated implements MergedDomainEvent
{
    public function __construct(
        public UuidInterface $notificationId,
        public UuidInterface $playerId,
        public NotificationType $type,
        /** @var list<string> */
        public array $furtherNotificationIds = [],
    ) {
    }

    /**
     * @return non-empty-list<UuidInterface> in the order they were created
     */
    public function notificationIds(): array
    {
        // An event queued before 2026-12-30 was written without the further ones: the property is not set then
        $further = isset($this->furtherNotificationIds) ? $this->furtherNotificationIds : []; // @phpstan-ignore isset.initializedProperty

        return [$this->notificationId, ...array_map(Uuid::fromString(...), $further)];
    }

    public function mergeKey(): string
    {
        return $this->playerId->toString() . '|' . $this->type->value;
    }

    public function mergedWith(array $others): self
    {
        $further = $this->furtherNotificationIds;

        foreach ($others as $other) {
            if ($other instanceof self && $other->mergeKey() === $this->mergeKey()) {
                foreach ($other->notificationIds() as $notificationId) {
                    $further[] = $notificationId->toString();
                }
            }
        }

        return new self($this->notificationId, $this->playerId, $this->type, $further);
    }
}

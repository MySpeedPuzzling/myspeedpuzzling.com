<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;

/**
 * One push that went out to a player's phones (docs/features/mobile-apps/push-notifications.md "Opens"): written by
 * PushFanOut once the burst limit let it through - one row per push, not per device. Its id rides in the push's path
 * (`?pushed=<id>`) and the page request it opens sets `openedAt` (PushOpenedSubscriber → RecordPushOpened). Feeds the AI
 * export `pushes` - which kinds of push get opened. No text, no path, no device: what the push was about is the category,
 * the notification type and the notification's id (a chat message has neither type nor notification).
 */
#[Entity]
#[Index(columns: ['player_id'])]
class SentPush
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $openedAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public Player $player,
        #[Immutable]
        #[Column(enumType: PushCategory::class)]
        public PushCategory $category,
        // null = a chat message (no notification behind it)
        #[Immutable]
        #[Column(nullable: true, enumType: NotificationType::class)]
        public null|NotificationType $notificationType,
        // The bell row it came from - no foreign key: a notification whose target is gone is deleted, its push stays.
        // null for a chat message and for a followed player's time (those rows are written in bulk, the push never
        // learns their ids)
        #[Immutable]
        #[Column(type: UuidType::NAME, nullable: true)]
        public null|UuidInterface $notificationId,
        // How many of the player's phones it was sent to
        #[Immutable]
        #[Column(type: Types::SMALLINT)]
        public int $devices,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $sentAt,
    ) {
    }

    /**
     * The player opened the page this push points to from the push - only the first open counts (a reload, Back or a
     * return link carry the same marker again).
     */
    public function recordOpen(DateTimeImmutable $now): void
    {
        if ($this->openedAt !== null) {
            return;
        }

        $this->openedAt = $now;
    }
}

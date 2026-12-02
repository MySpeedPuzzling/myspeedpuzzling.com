<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreNotificationOutcome;

/**
 * One notification a store sent us (H §10.3): idempotency - a repeated delivery is answered without processing it again
 * - and the audit trail of the admin page. Apple `notificationUUID`, Google Pub/Sub `messageId`.
 */
#[Entity]
#[UniqueConstraint(name: 'store_notification_store_id', columns: ['store', 'notification_id'])]
// The reconcile's EXISTS, the admin list's last notification and the detail page look notifications up by subscription
#[Index(name: 'store_notification_store_key', columns: ['store', 'store_key'])]
class StoreNotification
{
    /** Null while it is being processed (or the process crashed mid-way - retried after PROCESSING_TIMEOUT) */
    #[Column(length: 24, nullable: true, enumType: StoreNotificationOutcome::class)]
    public null|StoreNotificationOutcome $outcome = null;

    #[Column(nullable: true)]
    public null|DateTimeImmutable $processedAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(length: 16, enumType: StoreKind::class)]
        public StoreKind $store,
        #[Immutable]
        #[Column(length: 128)]
        public string $notificationId,
        #[Immutable]
        #[Column(length: 48)]
        public string $type,
        #[Immutable]
        #[Column(length: 48, nullable: true)]
        public null|string $subtype,
        #[Immutable]
        #[Column(length: 16, nullable: true, enumType: StoreEnvironment::class)]
        public null|StoreEnvironment $environment,
        #[Immutable]
        #[Column(length: 1024, nullable: true)]
        public null|string $storeKey,
        #[Immutable]
        #[Column(nullable: true)]
        public null|DateTimeImmutable $signedAt,
        #[Column]
        public DateTimeImmutable $receivedAt,
    ) {
    }

    public const int PROCESSING_TIMEOUT_SECONDS = 300;

    public function isDone(): bool
    {
        return $this->outcome !== null && $this->outcome->isFinal();
    }

    /**
     * Another delivery of the same notification is being processed right now - the store should ask again later.
     */
    public function isInFlight(DateTimeImmutable $now): bool
    {
        return $this->outcome === null
            && $now->getTimestamp() - $this->receivedAt->getTimestamp() < self::PROCESSING_TIMEOUT_SECONDS;
    }

    public function restartProcessing(DateTimeImmutable $now): void
    {
        $this->outcome = null;
        $this->processedAt = null;
        $this->receivedAt = $now;
    }

    public function finish(StoreNotificationOutcome $outcome, DateTimeImmutable $now): void
    {
        $this->outcome = $outcome;
        $this->processedAt = $now;
    }
}

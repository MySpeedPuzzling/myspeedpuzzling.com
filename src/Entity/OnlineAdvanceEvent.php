<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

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
use SpeedPuzzling\Web\Doctrine\JsonbObjectArrayDoctrineType;
use SpeedPuzzling\Web\Value\OnlineEventType;

/**
 * Something the page of a solve recorded in advance did (docs/features/online-competitions/venue-parts.md §7): Done, its
 * undo, the pieces at time-up, the camera lost, the page hidden … - the events of a live round, in a table of their
 * own, so no reader of a live round can meet one (a Done in advance would be a finish on the board).
 */
#[Entity]
#[Index(name: 'online_advance_event_run', columns: ['run_id', 'client_ms'])]
class OnlineAdvanceEvent
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        // The phone's UUIDv7 - the same event sent again is the same row
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public OnlineAdvanceRun $run,
        #[Immutable]
        #[Column(length: 64)]
        public string $deviceId,
        #[Immutable]
        #[Column(length: 32, enumType: OnlineEventType::class)]
        public OnlineEventType $type,
        // The moment on the phone's synced clock
        #[Immutable]
        #[Column(type: Types::BIGINT)]
        public int $clientMs,
        // When the server got it - a Done that came late is late by this (OnlineLateReport)
        #[Immutable]
        #[Column(type: Types::BIGINT)]
        public int $receivedAtMs,
        #[Immutable]
        #[Column(type: JsonbObjectArrayDoctrineType::NAME, options: ['default' => '{}'])]
        public array $payload = [],
    ) {
    }
}

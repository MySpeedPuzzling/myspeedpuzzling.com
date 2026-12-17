<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * One device of an online entry that competes together with another one (docs/features/online-competitions/venue.md
 * §4): two phones, or a notebook and a phone - one films the puzzle, the other has the Done button, or one does both;
 * a pair's or team's partner phone is a device like any other. A row exists only for a device paired with a code
 * (OnlineDevicePairs - the server's record, never the page's word; its roles come with every `device.ready`) - a device
 * alone on its link, or one that opened the link without a code, has none and is treated exactly as before two devices.
 *
 * At most one camera and one sound device per entry - RecordOnlineEntryEventsHandler keeps that: a device taking the
 * camera (or the sound) takes it from the others. OnlineEntry::$activeDeviceId stays the camera device.
 * `rolesAtMs` is the device's moment of the `device.ready` that set the roles (its synced clock) - an older one arriving
 * late changes nothing. `lastSeenAt` is when its last events arrived (never the heartbeat - that one never asks
 * Postgres).
 */
#[Entity]
#[UniqueConstraint(columns: ['online_entry_id', 'device_id'])]
class OnlineEntryDevice
{
    #[Column]
    public bool $hasCamera = false;

    #[Column]
    public bool $hasControls = true;

    #[Column]
    public bool $hasSound = false;

    #[Column(type: Types::BIGINT)]
    public int $rolesAtMs;

    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $lastSeenAt;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public OnlineEntry $onlineEntry,
        #[Immutable]
        #[Column(length: 64)]
        public string $deviceId,
        int $rolesAtMs,
        DateTimeImmutable $seenAt,
    ) {
        $this->rolesAtMs = $rolesAtMs;
        $this->lastSeenAt = $seenAt;
    }

    /**
     * The roles its page said it has, at its moment `atMs` - false when an older declaration arrived late (nothing changes)
     */
    public function declareRoles(bool $camera, bool $controls, bool $sound, int $atMs): bool
    {
        if ($atMs < $this->rolesAtMs) {
            return false;
        }

        $this->hasCamera = $camera;
        $this->hasControls = $controls;
        $this->hasSound = $sound;
        $this->rolesAtMs = $atMs;

        return true;
    }

    /**
     * Another device took the camera from it
     */
    public function loseCamera(): void
    {
        $this->hasCamera = false;
    }

    /**
     * Another device took the sound from it
     */
    public function loseSound(): void
    {
        $this->hasSound = false;
    }

    public function seen(DateTimeImmutable $at): void
    {
        if ($at > $this->lastSeenAt) {
            $this->lastSeenAt = $at;
        }
    }
}

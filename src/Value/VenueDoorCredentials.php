<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What somebody brings to the online venue's door (VenueDoor): the passcode they typed, the door key a QR code brought
 * (OnlineVenueCookie::KEY_NAME), the remembered device's check-in (OnlineVenueCookie::known() - its signature already
 * checked, whether it still counts is VenueDoor's), the signed-in player, and whether that player hosts the event
 * (ONLINE_ROUNDS_MANAGE, decided by the caller).
 */
final readonly class VenueDoorCredentials
{
    public function __construct(
        public string $passcode = '',
        public null|string $doorKey = null,
        public null|string $playerId = null,
        public bool $host = false,
        public null|string $rememberedCheckInId = null,
        public null|int $rememberedSince = null,
    ) {
    }
}

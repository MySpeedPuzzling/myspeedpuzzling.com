<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/**
 * The account token a store purchase carries back to us (Apple `appAccountToken`, Google `obfuscatedAccountId`), H §10.1
 * (Jan's decision J5): a name-based UUID of the player id. The same player gets the same token on every device and
 * reinstall, the stores never see the player id (one-way, Google asks for exactly that), and Apple requires a UUID.
 *
 * Stored on `player.store_account_token` all the same: the notification receivers go token → player by a unique-index
 * lookup. Never accepted from a client as an identity - the server renders it for the signed-in player and compares
 * what the store echoes.
 */
final class StoreAccountToken
{
    /** Generated once (2026-12-02), never changed: a new namespace would orphan every purchase made so far */
    public const string NAMESPACE = 'c61cd887-c31e-4cb3-823f-2b55a53ec4f8';

    public static function forPlayer(UuidInterface $playerId): UuidInterface
    {
        return Uuid::uuid5(self::NAMESPACE, $playerId->toString());
    }
}

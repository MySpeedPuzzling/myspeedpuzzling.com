<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\StoreBilling;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\StoreAccountToken;

/**
 * H §10.1 (J5): the token is a UUIDv5 of the player id - the same on every device, never the id itself.
 */
final class StoreAccountTokenTest extends TestCase
{
    public function testTheTokenIsDerivedAndStable(): void
    {
        $playerId = Uuid::fromString('018d0000-0000-0000-0000-000000000001');

        $token = StoreAccountToken::forPlayer($playerId);

        self::assertSame('5', $token->toString()[14], 'a version 5 (name-based) UUID');
        self::assertTrue($token->equals(StoreAccountToken::forPlayer($playerId)));
        self::assertFalse($token->equals($playerId));
        self::assertFalse($token->equals(StoreAccountToken::forPlayer(Uuid::fromString('018d0000-0000-0000-0000-000000000002'))));
        // Pinned: changing the namespace would orphan every purchase made so far
        self::assertSame(Uuid::uuid5('c61cd887-c31e-4cb3-823f-2b55a53ec4f8', '018d0000-0000-0000-0000-000000000001')->toString(), $token->toString());
        // Google: obfuscatedAccountId ≤ 64 characters
        self::assertLessThanOrEqual(64, strlen($token->toString()));
    }

    public function testThePlayerKeepsTheSameToken(): void
    {
        $player = new Player(Uuid::uuid7(), 'code', null, 'Name', TestClock::now());

        $first = $player->ensureStoreAccountToken();

        self::assertTrue($first->equals($player->ensureStoreAccountToken()));
        self::assertTrue($first->equals(StoreAccountToken::forPlayer($player->id)));
    }
}

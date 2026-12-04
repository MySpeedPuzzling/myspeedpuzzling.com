<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Entity;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OAuth2\OAuth2UserConsent;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Tests\TestClock;

final class OAuth2UserConsentTest extends TestCase
{
    public function testWideningScopesKeepsAList(): void
    {
        $consent = new OAuth2UserConsent(
            id: Uuid::uuid7(),
            player: new Player(
                id: Uuid::uuid7(),
                code: 'test1',
                userId: null,
                name: null,
                registeredAt: TestClock::now(),
            ),
            clientIdentifier: 'client',
            scopes: ['profile:read', 'solving-times:write'],
            consentedAt: TestClock::now(),
        );

        // What the authorization subscriber passes when a client asks for one more scope
        $consent->updateScopes([...$consent->scopes, 'profile:read', 'solving-times:write', 'results:read']);

        // A list (keys 0..n-1), so the JSON column stores an array, not {"0": …, "4": …}
        self::assertSame(['profile:read', 'solving-times:write', 'results:read'], $consent->scopes);
        self::assertSame('["profile:read","solving-times:write","results:read"]', json_encode($consent->scopes));
    }
}

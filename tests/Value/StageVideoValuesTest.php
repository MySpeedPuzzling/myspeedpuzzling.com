<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\BroadcastLinkToken;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LiveVideoRoomKind;
use SpeedPuzzling\Web\Value\LiveVideoScope;

/**
 * The Stage's and the Broadcast's video values (venue-parts.md §3 "As built: A0"): the public stage meeting is a scope
 * of its own that no page may ask for by `room`, a commentator is `k:` (never `h:`), and a broadcast link is kept as a
 * hash only
 */
final class StageVideoValuesTest extends TestCase
{
    public function testThePublicStageMeetingIsItsOwnScopeAndNeverAskedForByAPage(): void
    {
        $scope = LiveVideoScope::fromValue('stage:018D0050-0000-0000-0000-000000000001:2026-10-14');

        self::assertSame(LiveVideoScope::STAGE, $scope->kind, 'a stored stage scope read as a hall would get the hall\'s voices');
        self::assertSame('stage:018d0050-0000-0000-0000-000000000001:2026-10-14', $scope->value);
        self::assertNull($scope->studioRoundId());
        self::assertNull($scope->tableId());

        self::assertSame(LiveVideoRoomKind::Hall, LiveVideoRoomKind::askable('hall'));
        self::assertSame(LiveVideoRoomKind::Studio, LiveVideoRoomKind::askable('studio'));
        self::assertNull(LiveVideoRoomKind::askable('stage'), 'a personal link would get a publishing key in front of the public');
        self::assertNull(LiveVideoRoomKind::askable('table'));
    }

    public function testACommentatorIsNeverAHost(): void
    {
        $identity = LiveVideoIdentity::commentator('0a1b2c3d4e5f6a7b');

        self::assertSame('k:0a1b2c3d4e5f6a7b', $identity);
        self::assertTrue(LiveVideoIdentity::isCommentator($identity));
        self::assertFalse(LiveVideoIdentity::isHost($identity), 'host_voices.js plays every h: that is not a call as a stage voice');
        self::assertFalse(LiveVideoIdentity::isViewer($identity));
    }

    public function testABroadcastLinkIsKeptAsAHashOnly(): void
    {
        $one = BroadcastLinkToken::generate();
        $other = BroadcastLinkToken::generate();

        self::assertSame(BroadcastLinkToken::LENGTH, strlen($one->token));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $one->token);
        self::assertNotSame($one->token, $other->token);
        self::assertSame(hash('sha256', $one->token), $one->hash);
        self::assertSame($one->hash, BroadcastLinkToken::hashOfRequested($one->token));
        self::assertNull(BroadcastLinkToken::hashOfRequested('short'));
        self::assertNull(BroadcastLinkToken::hashOfRequested(str_repeat('/', BroadcastLinkToken::LENGTH)));
    }
}

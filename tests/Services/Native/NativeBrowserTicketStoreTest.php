<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Native;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Native\NativeBrowserTicketStore;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class NativeBrowserTicketStoreTest extends TestCase
{
    public function testATicketWorksOnceForItsUrl(): void
    {
        $store = new NativeBrowserTicketStore(new ArrayAdapter(), new MockClock('2026-12-02 10:00:00'));
        $ticket = $store->issue('auth0|regular001', '/en/export/csv');

        $redeemed = $store->redeem($ticket);
        self::assertNotNull($redeemed);
        self::assertSame('/en/export/csv', $redeemed->path);
        self::assertSame('auth0|regular001', $redeemed->userIdentifier);

        self::assertNull($store->redeem($ticket), 'single use');
        self::assertNull($store->redeem('not-a-ticket'));
    }

    public function testATicketIsDeadAfterSixtySeconds(): void
    {
        $clock = new MockClock('2026-12-02 10:00:00');
        // The cache's own expiry is not the only guard: the payload carries the app clock's deadline
        $store = new NativeBrowserTicketStore(new ArrayAdapter(), $clock);
        $ticket = $store->issue('auth0|regular001', '/en/export/csv');

        $clock->modify('+61 seconds');

        self::assertNull($store->redeem($ticket));
    }
}

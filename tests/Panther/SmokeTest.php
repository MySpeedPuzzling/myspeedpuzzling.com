<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Panther;

final class SmokeTest extends AbstractPantherTestCase
{
    public function testHomepageLoadsSuccessfully(): void
    {
        $client = self::createBrowserClient();

        $client->request('GET', '/');

        self::assertSelectorExists('body');
        self::assertPageTitleContains('Speed Puzzling');
    }

    public function testLadderPageLoads(): void
    {
        $client = self::createBrowserClient();

        $client->request('GET', '/en/ladder/solo/500-pieces');

        self::assertSelectorExists('#times-board-rows [role="row"]');
    }
}

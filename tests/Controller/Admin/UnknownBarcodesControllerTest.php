<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use SpeedPuzzling\Web\Message\RecordEanScanMiss;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\ScanSurface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/barcode-scanner/scan-misses.md: "Unknown barcodes" - for admins and moderators (ModeratorAccessTest), not
 * for players; lists the missed codes with their brand and a way to add the puzzle.
 */
final class UnknownBarcodesControllerTest extends WebTestCase
{
    public function testAPlayerIsForbidden(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/admin/unknown-barcodes');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnAdminSeesTheMissedCodes(): void
    {
        $browser = self::createClient();
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(
            new RecordEanScanMiss(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_UNKNOWN, ScanSurface::Multiscan, Platform::Ios),
        );

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/unknown-barcodes');

        self::assertResponseIsSuccessful();
        $row = $crawler->filter('li[data-testid="unknown-barcode"][data-ean="' . PuzzleFixture::EAN_UNKNOWN . '"]');
        self::assertCount(1, $row);
        self::assertStringContainsString('Ravensburger', $row->text());
        self::assertStringContainsString('Multiscan', $row->text());
        self::assertStringContainsString('iOS App', $row->text());
        self::assertCount(1, $row->filter('a[href*="ean=' . PuzzleFixture::EAN_UNKNOWN . '"]'));
        self::assertSelectorTextContains('[data-testid="unknown-barcodes-stats"]', '1 missed scans in the last 7 days');

        $browser->request('GET', '/admin/unknown-barcodes?tab=resolved');
        self::assertResponseIsSuccessful();
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\RecordEanScanMiss;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\ScanInput;
use SpeedPuzzling\Web\Value\ScanSurface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/barcode-scanner/scan-misses.md: a barcode that finds no puzzle is recorded once per player and hour; a
 * known code, a misread of a known code and an invalid code are no misses.
 */
final class RecordEanScanMissHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
    }

    public function testAnUnknownCodeIsRecordedNormalized(): void
    {
        // UPC-A form with the leading zero the scanner reports: stored like the catalogue stores codes
        $this->miss(PlayerFixture::PLAYER_REGULAR, '0' . PuzzleFixture::EAN_UNKNOWN, ScanSurface::TimeForm, Platform::Android, ScanInput::Camera);

        $rows = $this->rows();
        self::assertCount(1, $rows);
        self::assertSame(PuzzleFixture::EAN_UNKNOWN, $rows[0]['ean']);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $rows[0]['player_id']);
        self::assertSame('time_form', $rows[0]['surface']);
        self::assertSame('android', $rows[0]['platform']);
        self::assertSame('camera', $rows[0]['input']);
    }

    public function testTheSameCodeOfThePlayerCountsOnceAnHour(): void
    {
        $this->miss(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_UNKNOWN);
        $this->miss(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_UNKNOWN, ScanSurface::Multiscan);
        // Another player's miss of the code is their own
        $this->miss(PlayerFixture::PLAYER_PRIVATE, PuzzleFixture::EAN_UNKNOWN);
        self::assertCount(2, $this->rows());

        $this->clock()->modify('+61 minutes');
        $this->miss(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_UNKNOWN);
        self::assertCount(3, $this->rows());
    }

    public function testAKnownCodeAnInvalidOneAndACorrectedMisreadAreNoMisses(): void
    {
        $this->miss(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_PUZZLE_300);
        // Stored with a space after the comma - still the puzzle's code
        $this->miss(PlayerFixture::PLAYER_REGULAR, '4005556197484');
        // A wrong check digit (a typo, a brand code) is no barcode
        $this->miss(PlayerFixture::PLAYER_REGULAR, '4005556555551');
        $this->miss(PlayerFixture::PLAYER_REGULAR, '12000255');

        self::assertSame([], $this->rows());
    }

    private function miss(string $playerId, string $ean, ScanSurface $surface = ScanSurface::GlobalSearch, Platform $platform = Platform::Web, null|ScanInput $input = null): void
    {
        $this->messageBus->dispatch(new RecordEanScanMiss($playerId, $ean, $surface, $platform, $input));
    }

    /**
     * @return list<array{ean: string, player_id: string, surface: string, platform: string, input: null|string}>
     */
    private function rows(): array
    {
        /** @var list<array{ean: string, player_id: string, surface: string, platform: string, input: null|string}> $rows */
        $rows = self::getContainer()->get(Connection::class)
            ->fetchAllAssociative('SELECT ean, player_id, surface, platform, input FROM ean_scan_miss ORDER BY scanned_at, id');

        return $rows;
    }

    private function clock(): MockClock
    {
        /** @var MockClock $clock the test environment's clock (config/services_test.php) */
        $clock = self::getContainer()->get('clock');

        return $clock;
    }
}

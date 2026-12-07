<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\LinkEanToPuzzle;
use SpeedPuzzling\Web\Message\RecordEanScanMiss;
use SpeedPuzzling\Web\Query\GetEanScanMisses;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\EanScanMissResolution;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\ScanSurface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/barcode-scanner/scan-misses.md: the "Unknown barcodes" lists - codes grouped, the brand guessed from the
 * prefix, and what came of a code derived from the catalogue as it is now.
 */
final class GetEanScanMissesTest extends KernelTestCase
{
    /** Valid codes the fixture catalogue does not carry: a Ravensburger one (4005556…) and one of no brand */
    private const string RAVENSBURGER_CODE = PuzzleFixture::EAN_UNKNOWN;

    private const string NO_BRAND_CODE = '9771234567003';

    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
    }

    public function testUnknownCodesAreGroupedWithTheBrandOfTheirPrefix(): void
    {
        $this->miss(PlayerFixture::PLAYER_REGULAR, self::NO_BRAND_CODE, ScanSurface::Multiscan, Platform::Ios);
        $this->miss(PlayerFixture::PLAYER_REGULAR, self::RAVENSBURGER_CODE, ScanSurface::TimeForm, Platform::Web);
        $this->miss(PlayerFixture::PLAYER_PRIVATE, self::RAVENSBURGER_CODE, ScanSurface::GlobalSearch, Platform::Android);

        $query = self::getContainer()->get(GetEanScanMisses::class);
        $groups = $query->unresolved();

        self::assertSame([self::RAVENSBURGER_CODE, self::NO_BRAND_CODE], array_map(static fn ($group): string => $group->ean, $groups), 'Most players first');
        self::assertSame(2, $groups[0]->players);
        self::assertSame(2, $groups[0]->scans);
        self::assertSame(['Ravensburger'], $groups[0]->brands);
        self::assertEqualsCanonicalizing([ScanSurface::TimeForm, ScanSurface::GlobalSearch], $groups[0]->surfaces);
        self::assertEqualsCanonicalizing([Platform::Web, Platform::Android], $groups[0]->platforms);
        self::assertFalse($groups[0]->proposalPending);
        self::assertSame([], $groups[1]->brands);

        $stats = $query->stats(self::getContainer()->get(ClockInterface::class)->now());
        self::assertSame(3, $stats->missesLast7Days);
        self::assertSame(2, $stats->codesLast30Days);
        self::assertSame(0, $stats->codesLast30DaysResolved);
        self::assertSame([], $query->resolvedSince($this->monthAgo()));
    }

    public function testACodeLinkedByThePlayerWhoMissedItIsResolved(): void
    {
        $this->miss(PlayerFixture::PLAYER_REGULAR, self::RAVENSBURGER_CODE);
        self::assertNull(self::getContainer()->get(Connection::class)->fetchOne('SELECT ean FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_1000_04]), 'Precondition: the puzzle has no EAN');

        // Multiscan's "link to a puzzle": an EAN-less puzzle takes the code at once (a self-approved change request)
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_1000_04, PlayerFixture::PLAYER_REGULAR, self::RAVENSBURGER_CODE));

        $query = self::getContainer()->get(GetEanScanMisses::class);
        self::assertSame([], $query->unresolved());

        $resolved = $query->resolvedSince($this->monthAgo());
        self::assertCount(1, $resolved);
        self::assertSame(EanScanMissResolution::LinkedByScanner, $resolved[0]->resolution);
        self::assertSame(PuzzleFixture::PUZZLE_1000_04, $resolved[0]->puzzleId);

        $stats = $query->stats(self::getContainer()->get(ClockInterface::class)->now());
        self::assertSame(1, $stats->codesLast30DaysResolved);
        self::assertSame(100, $stats->resolvedPercent());
    }

    public function testACodeSomebodyElsePutOnAPuzzleIsResolvedElsewhere(): void
    {
        $this->miss(PlayerFixture::PLAYER_PRIVATE, self::RAVENSBURGER_CODE);
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_1000_04, PlayerFixture::PLAYER_REGULAR, self::RAVENSBURGER_CODE));

        $resolved = self::getContainer()->get(GetEanScanMisses::class)->resolvedSince($this->monthAgo());
        self::assertCount(1, $resolved);
        self::assertSame(EanScanMissResolution::ElsewhereLater, $resolved[0]->resolution);
    }

    private function monthAgo(): \DateTimeImmutable
    {
        return self::getContainer()->get(ClockInterface::class)->now()->modify('-30 days');
    }

    private function miss(string $playerId, string $ean, ScanSurface $surface = ScanSurface::Multiscan, Platform $platform = Platform::Web): void
    {
        $this->messageBus->dispatch(new RecordEanScanMiss($playerId, $ean, $surface, $platform));
    }
}

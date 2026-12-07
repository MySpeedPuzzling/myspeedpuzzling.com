<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Manufacturer;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Query\FindPuzzlesByBrandCodeInEan;
use SpeedPuzzling\Web\Query\FindPuzzlesLikeIcecatProduct;
use SpeedPuzzling\Web\Results\IcecatProduct;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The read side of a missed scan's suggestions (docs/features/barcode-scanner/missed-scan-suggestions.md): the brand
 * code in the code, and Open Icecat's product matched to the catalogue - never a hidden puzzle nor a secret picture.
 */
final class FindPuzzlesByBrandCodeInEanTest extends KernelTestCase
{
    // Ravensburger 14482 "Asterix: In the Village"
    private const string SCANNED = '4005556144822';

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testEveryFormOfTheBrandCodeIsFound(): void
    {
        $plain = $this->puzzle('Asterix: In the Village', '14482');
        $withCheckDigit = $this->puzzle('Asterix im Dorf', '144822');
        $amongOthers = $this->puzzle('Asterix: Dans le village', 'RB-99999, 14482');

        $ids = $this->suggested(self::SCANNED);

        self::assertEqualsCanonicalizing([$plain, $withCheckDigit, $amongOthers], $ids);
    }

    public function testHiddenOrSecretPuzzlesAreNeverSuggested(): void
    {
        $later = new DateTimeImmutable('2030-01-01');
        $this->puzzle('Asterix (not out yet)', '14482', hideUntil: $later);
        $this->puzzle('Asterix (secret picture)', '14482', hideImageUntil: $later);

        self::assertSame([], $this->suggested(self::SCANNED));
    }

    public function testABoxConfirmedWithoutBarcodeIsNotIt(): void
    {
        $puzzleId = $this->puzzle('Asterix (no barcode)', '14482');
        $puzzle = $this->entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($puzzle);
        $puzzle->confirmEanAbsent(true, new DateTimeImmutable('2026-10-01'));
        $this->entityManager->flush();

        self::assertSame([], $this->suggested(self::SCANNED));
    }

    public function testAPuzzleWithABarcodeOrOfAnotherBrandIsNotIt(): void
    {
        $this->puzzle('Asterix (other edition)', '14482', ean: '4005556144815');
        $this->puzzle('Asterix (Trefl)', '14482', brand: ManufacturerFixture::MANUFACTURER_TREFL);
        $this->puzzle('Asterix (look-alike)', '4482');

        self::assertSame([], $this->suggested(self::SCANNED));
    }

    public function testACodeWithoutARuleSuggestsNothing(): void
    {
        $this->puzzle('Asterix: In the Village', '14482');

        // Valid barcode, no rule for its prefix
        self::assertSame([], $this->suggested('4006149000006'));
    }

    public function testOpenIcecatsProductNeverMatchesAHiddenPuzzle(): void
    {
        $visible = $this->puzzle('Asterix in the Village', '14482', ean: '4005556144815');
        $this->puzzle('Asterix in the Village', '14482', hideUntil: new DateTimeImmutable('2030-01-01'));
        $query = self::getContainer()->get(FindPuzzlesLikeIcecatProduct::class);
        $product = new IcecatProduct('Ravensburger', 'Asterix in the Village', 1000, '14482');

        $brands = $query->brands(self::SCANNED, $product);
        self::assertSame([ManufacturerFixture::MANUFACTURER_RAVENSBURGER], array_column($brands, 'id'));

        $ids = array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $query->byProduct($product, array_column($brands, 'id')));
        self::assertSame([$visible], $ids);
    }

    public function testOpenIcecatsBrandIsFoundByNameWithoutAPrefix(): void
    {
        $query = self::getContainer()->get(FindPuzzlesLikeIcecatProduct::class);

        // A code of no known prefix: the brand's name decides, case and spaces aside
        $brands = $query->brands('0012345678905', new IcecatProduct('  trefl ', null, null, null));

        self::assertSame([ManufacturerFixture::MANUFACTURER_TREFL], array_column($brands, 'id'));
    }

    /**
     * @return list<string>
     */
    private function suggested(string $code): array
    {
        $query = self::getContainer()->get(FindPuzzlesByBrandCodeInEan::class);

        return array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $query->byScannedCode($code));
    }

    private function puzzle(
        string $name,
        string $brandCode,
        null|string $ean = null,
        string $brand = ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
        null|DateTimeImmutable $hideUntil = null,
        null|DateTimeImmutable $hideImageUntil = null,
    ): string {
        $puzzle = new Puzzle(
            id: Uuid::uuid7(),
            piecesCount: 1000,
            name: $name,
            approved: true,
            manufacturer: $this->entityManager->find(Manufacturer::class, $brand),
            brandCodes: BrandCodeList::fromStored($brandCode),
            eans: EanList::fromStored($ean),
            hideImageUntil: $hideImageUntil,
            hideUntil: $hideUntil,
        );
        $this->entityManager->persist($puzzle);
        $this->entityManager->flush();

        return $puzzle->id->toString();
    }
}

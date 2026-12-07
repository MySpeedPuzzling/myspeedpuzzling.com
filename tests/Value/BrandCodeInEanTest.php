<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\BrandCodeInEan;

final class BrandCodeInEanTest extends TestCase
{
    /**
     * Pairs as production holds them on one puzzle (2026-12-07) - the code typed in every form players use.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function realPairs(): iterable
    {
        yield 'Ravensburger 5-digit (Asterix: In the Village)' => ['4005556144822', '14482'];
        yield 'Ravensburger 5-digit with the check digit' => ['4005556144822', '144822'];
        yield 'Ravensburger 120xxxxx' => ['4005555002550', '12000255'];
        yield 'Ravensburger 120xxxxx with the check digit, spaced' => ['4005555002550', '12 000 255 0'];
        yield 'Trefl' => ['5900511105568', '10556'];
        yield 'Castorland with its variant suffix' => ['5904438104116', 'C-104116-2'];
        yield 'Castorland plain' => ['5904438104116', 'C-104116'];
        yield 'Cobble Hill (UPC-A)' => ['625012801072', '80107'];
        yield 'Cobble Hill scanned as EAN-13' => ['0625012801072', '80107'];
        yield 'Eurographics (UPC-A)' => ['628136608466', '6000-0846'];
        yield 'Enjoy without its leading zero' => ['5949194017386', 'ENJOY-1738'];
        yield 'Jumbo without its leading zero' => ['8710126015445', '1544'];
        yield 'Dino' => ['8590878532984', 'DI532984'];
        yield 'Bluebird' => ['3663384911668', 'F-91166'];
        yield 'Bluebird -P, spaced' => ['3663384703263', '70 326 - P'];
    }

    #[DataProvider('realPairs')]
    public function testTheCodeCarriesTheBrandCode(string $scanned, string $storedCode): void
    {
        $brandCode = BrandCodeInEan::fromScannedCode($scanned);

        self::assertNotNull($brandCode);
        self::assertTrue($brandCode->matches($storedCode), "{$scanned} should carry {$storedCode}");
        self::assertStringContainsString($brandCode->searchFragment(), preg_replace('/\D/', '', $storedCode) ?? '');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lookAlikes(): iterable
    {
        yield 'another article of the brand' => ['5900511105568', '10557'];
        yield 'same digits, one missing at the start' => ['5900511105568', '0556'];
        yield 'a shorter number ending alike' => ['4005556144822', '482'];
        yield 'leading zero left out of a code with none' => ['5900511105568', '1055'];
        yield 'Ravensburger 120 with another article' => ['4005555002550', '12000256'];
        yield 'Ravensburger 120 code without its 120' => ['4005555002550', '00255'];
        yield 'Castorland another article' => ['5904438104116', 'C-104117-2'];
        yield 'Eurographics without its 6000' => ['628136608466', '0846'];
        yield 'letters only' => ['5900511105568', 'TREFL'];
    }

    #[DataProvider('lookAlikes')]
    public function testALookAlikeIsNotTheBrandCode(string $scanned, string $storedCode): void
    {
        $brandCode = BrandCodeInEan::fromScannedCode($scanned);

        self::assertNotNull($brandCode);
        self::assertFalse($brandCode->matches($storedCode), "{$scanned} must not carry {$storedCode}");
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function codesWithoutRule(): iterable
    {
        yield 'no valid barcode (wrong check digit)' => ['5900511105569'];
        yield 'a brand without a rule' => ['4006149000006'];
        yield 'a rule brand prefix with the wrong length' => ['59005111055'];
        yield 'not a number' => ['abc'];
        yield 'Cobble Hill prefix as a full EAN-13' => ['6250128010729'];
    }

    #[DataProvider('codesWithoutRule')]
    public function testCodesWithoutARuleGiveNothing(string $scanned): void
    {
        self::assertNull(BrandCodeInEan::fromScannedCode($scanned));
    }

    public function testThePrefixAndDigitsAreKept(): void
    {
        $brandCode = BrandCodeInEan::fromScannedCode('0625012801072');

        self::assertNotNull($brandCode);
        self::assertSame('625012', $brandCode->prefix);
        self::assertSame('625012801072', $brandCode->digits);
    }
}

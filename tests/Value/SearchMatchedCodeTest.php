<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\SearchMatchedCode;

final class SearchMatchedCodeTest extends TestCase
{
    private const string EANS = '4005556174812, 4005556197484';
    private const string BRAND_CODES = '17481, 19748-2';

    /**
     * @return iterable<string, array{null|string, null|string, bool, null|string}>
     */
    public static function searches(): iterable
    {
        yield 'nothing typed' => [null, null, false, null];
        yield 'a name' => ['london postcard', null, false, null];
        yield 'a whole brand code' => ['17481', '17481', false, '17481'];
        yield 'a brand code typed without its dash' => ['197482', '19748-2', false, '19748-2'];
        yield 'a whole EAN' => ['4005556197484', '4005556197484', true, '4005556197484'];
        yield 'an EAN with spaces and a leading zero' => ['04005 556 197484', '4005556197484', true, '4005556197484'];
        yield 'a brand code with the EAN check digit after it' => ['174812', '17481', false, '17481'];
        yield 'a part of an EAN, 5 digits or more' => ['55619', '4005556197484', true, '55619'];
        yield 'a code after the name' => ['london postcard 17481', '17481', false, '17481'];
        yield 'an EAN after the brand' => ['ravensburger 4005556197484', '4005556197484', true, '4005556197484'];
        yield 'a piece count is no code' => ['london postcard 17481 pieces', null, false, null];
        yield 'a part shorter than 5 matches no code' => ['1748', null, false, null];
    }

    #[DataProvider('searches')]
    public function testFindsTheCodeTheSearchMatched(null|string $search, null|string $code, bool $isEan, null|string $marked): void
    {
        $matched = SearchMatchedCode::find(self::EANS, self::BRAND_CODES, $search);

        if ($code === null) {
            self::assertNull($matched);

            return;
        }

        self::assertNotNull($matched);
        self::assertSame($code, $matched->code);
        self::assertSame($isEan, $matched->isEan);
        self::assertSame($marked, $matched->marked);
    }

    public function testAPuzzleWithoutCodesMatchesNothing(): void
    {
        self::assertNull(SearchMatchedCode::find(null, null, '4005556197484'));
    }

    public function testLettersInABrandCodeMatchInAnyCase(): void
    {
        $matched = SearchMatchedCode::find(null, 'RB-500-001', 'rb500001');

        self::assertNotNull($matched);
        self::assertSame('RB-500-001', $matched->code);
        self::assertFalse($matched->isEan);
    }

    /**
     * @return iterable<string, array{string, string, null|string, null|string}>
     */
    public static function codesLikeTheBrand(): iterable
    {
        yield 'the brand in capitals' => ['RAVENSBURGER', 'ravensburger', 'Ravensburger', null];
        yield 'a part of it' => ['RAVENSBURGER', 'ravensb', 'Ravensburger', null];
        yield 'with other words' => ['RAVENSBURGER', 'ravensburger 500', 'Ravensburger', null];
        yield 'written without the space' => ['COBBLEHILL', 'cobblehill', 'Cobble Hill', null];
        yield 'the real code beside it' => ['RAVENSBURGER, 37533', 'ravensburger 37533', 'Ravensburger', '37533'];
        yield 'a code that only begins with the brand' => ['RAVENSBURGER 2026', 'ravensburger', 'Ravensburger', 'RAVENSBURGER 2026'];
        yield 'another brand' => ['RAVENSBURGER', 'ravensburger', 'Trefl', 'RAVENSBURGER'];
        yield 'no brand' => ['RAVENSBURGER', 'ravensburger', null, 'RAVENSBURGER'];
    }

    #[DataProvider('codesLikeTheBrand')]
    public function testACodeThatIsOnlyTheBrandsNameIsNoCode(string $codes, string $search, null|string $brand, null|string $code): void
    {
        self::assertSame($code, SearchMatchedCode::find(null, $codes, $search, $brand)?->code);
    }
}

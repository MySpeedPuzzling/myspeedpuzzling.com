<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\DataImport;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\DataImport\ImportBrandResolver;
use SpeedPuzzling\Web\Value\DataImport\ImportBrandText;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ImportBrandResolverTest extends KernelTestCase
{
    use ImportPairingScenario;

    public function testABrandIsFoundWithoutTheWordsItsNameEndsIn(): void
    {
        self::bootKernel();
        $buffalo = $this->seedBrand('Zqbuffalo Games')->id->toString();
        $newYork = $this->seedBrand('Zqnew Amsterdam Puzzle Company')->id->toString();
        $pintoo = $this->seedBrand('3D-ZQ / Zqpintoo')->id->toString();
        // Two approved brands of one core: nobody's guess. One nobody approved: not guessed either
        $this->seedBrand('Zqtwin Puzzles');
        $this->seedBrand('Zqtwin Games');
        $this->seedBrand('Zqunapproved Puzzles', approved: false);

        $resolved = self::getContainer()->get(ImportBrandResolver::class)->resolve([
            'zqbuffalo', 'Zqnew Amsterdam Puzzle Co.', 'The Zqnew Amsterdam', 'Zqpintoo', 'Zqtwin', 'Zqtwin Puzzles', 'Zqunapproved', 'Puzzle', 'Games',
        ]);

        self::assertSame(
            ['zqbuffalo' => $buffalo, 'Zqnew Amsterdam Puzzle Co.' => $newYork, 'The Zqnew Amsterdam' => $newYork, 'Zqpintoo' => $pintoo],
            array_diff_key($resolved, ['Zqtwin Puzzles' => true]),
        );
        // The whole name always wins
        self::assertArrayHasKey('Zqtwin Puzzles', $resolved);
    }

    #[DataProvider('provideCores')]
    public function testTheCoreOfAName(string $brand, string $core): void
    {
        self::assertSame($core, ImportBrandText::core($brand));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideCores(): iterable
    {
        yield 'games' => ['Buffalo Games', 'buffalo'];
        yield 'several endings' => ['New York Puzzle Co.', 'newyork'];
        yield 'nothing to leave out' => ['Ravensburger', 'ravensburger'];
        yield 'too short a rest' => ['MB Puzzle', ''];
        yield 'only an ending' => ['Puzzles', 'puzzles'];
    }
}

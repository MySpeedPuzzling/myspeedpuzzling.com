<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Twig\OwnIconTwigExtension;
use SpeedPuzzling\Web\Value\PickRow;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Brands, puzzles and events get their rows from PHP, artists and players from a script: one markup, so one look
 */
final class PickRowParityTest extends TestCase
{
    /**
     * @param list<list<string>> $lines
     * @param ''|value-of<PickRow::SIGNS> $sign
     */
    #[DataProvider('rows')]
    public function testTheScriptBuildsTheSameRow(string $picture, array $lines, string $after, string $sign = ''): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, '--input-type=module', '-e', <<<'JS'
            import { readFileSync } from 'node:fs';
            const { file, row } = JSON.parse(readFileSync(0, 'utf8'));
            const { pickRow } = await import(file);
            process.stdout.write(pickRow(row));
            JS]);
        $process->setInput(json_encode([
            'file' => 'file://' . __DIR__ . '/../assets/pick_row.js',
            'row' => ['kind' => 'player', 'picture' => $picture, 'sign' => $sign, 'name' => 'Mara', 'lines' => $lines, 'after' => $after],
        ], JSON_THROW_ON_ERROR));
        $process->mustRun();

        $wrapped = match (true) {
            $sign !== '' => PickRow::sign($sign),
            $picture !== '' => '<span class="pick-row__picture">' . $picture . '</span>',
            default => '',
        };

        self::assertSame(PickRow::html('player', $wrapped, 'Mara', $lines, $after), $process->getOutput());
    }

    /**
     * @return iterable<string, array{0: string, 1: list<list<string>>, 2: string, 3?: value-of<PickRow::SIGNS>}>
     */
    public static function rows(): iterable
    {
        yield 'everything' => ['<img alt="" src="/a.jpg">', [['#MARA', 'Guest'], ['Also: Lina M.']], '<b>*</b>'];
        yield 'an empty fact and an empty line leave nothing behind' => ['', [['', '18 puzzles'], ['']], ''];
        yield 'only a name' => ['', [], ''];
        yield 'a brand without a logo' => ['', [['28 puzzles']], '', 'brand'];
    }

    public function testEverySignARowPointsToIsOnThePage(): void
    {
        foreach (PickRow::SIGNS as $sign) {
            self::assertSame(1, preg_match('~href="#([a-z-]+)"~', PickRow::sign($sign), $pointsTo));
            self::assertStringContainsString('<symbol id="' . $pointsTo[1] . '" viewBox="0 0 24 24"', OwnIconTwigExtension::pickRowSigns());
        }

        self::assertStringContainsString('{{ pick_row_signs() }}', (string) file_get_contents(__DIR__ . '/../templates/base.html.twig'));
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * What happened, on the admin pages (templates/admin/_happened.html.twig): the rows of a phone and the table of a computer
 * are made of the same values.
 */
final class HappenedListTest extends KernelTestCase
{
    private const array COLUMNS = [
        ['key' => 'at', 'name' => 'Started', 'place' => 'when', 'bare' => true],
        ['key' => 'who', 'name' => 'Player', 'place' => 'what', 'bare' => true],
        ['key' => 'file', 'name' => 'File'],
        ['key' => 'added', 'name' => 'Added', 'place' => 'more', 'numbers' => true],
        ['key' => 'reason', 'name' => 'Reason', 'empty' => '-'],
        ['key' => 'open', 'name' => 'Open', 'place' => 'action'],
    ];

    private const array ROWS = [
        ['at' => '25.12.2026', 'who' => 'Emma', 'file' => ['<b>my.csv', 'sheet 2', ''], 'added' => 0, 'reason' => null, 'open' => 'Open it'],
    ];

    #[DataProvider('provideWidths')]
    public function testARowSaysTheSameAsTheTable(string $from): void
    {
        $list = $this->render(['table_from' => $from]);

        $row = $list->filter('.d-' . $from . '-none li');
        self::assertCount(1, $row);
        self::assertSame('Emma', $row->filter('.happened-what')->text());
        self::assertSame('25.12.2026', $row->filter('.happened-when')->text());
        // 0 is a value, no reason is none
        // The line draws the dots between its facts itself: none is left at the start or the end of a line
        self::assertSame([['File <b>my.csv', 'sheet 2', 'Added 0']], $row->filter('div.happened-more.facts-line--auto')->each(
            static fn (Crawler $line): array => $line->children()->each(static fn (Crawler $fact): string => $fact->text()),
        ));
        self::assertStringNotContainsString('·', $list->text());
        self::assertStringEndsWith('Open it', $row->text());

        $table = $list->filter('.d-none.d-' . $from . '-block > table.small-table');
        self::assertSame(['Started', 'Player', 'File', 'Added', 'Reason', ''], $table->filter('th')->each(static fn (Crawler $cell): string => $cell->text()));
        self::assertSame(['25.12.2026', 'Emma', '<b>my.csv sheet 2', '0', '-', 'Open it'], $table->filter('td')->each(static fn (Crawler $cell): string => $cell->text()));
    }

    /** @return iterable<string, array{string}> */
    public static function provideWidths(): iterable
    {
        yield 'from 992 px' => ['lg'];
        yield 'from 1200 px' => ['xl'];
    }

    public function testRowsAtEveryWidthStandOnThePageOnce(): void
    {
        $list = $this->render([]);

        self::assertCount(1, $list->filter('li'));
        self::assertCount(0, $list->filter('table, .d-none, .d-lg-none, .d-xl-none'));
    }

    /** @param array<string, string> $more */
    private function render(array $more): Crawler
    {
        $twig = self::getContainer()->get(Environment::class);

        return new Crawler($twig->render('admin/_happened.html.twig', ['columns' => self::COLUMNS, 'rows' => self::ROWS] + $more));
    }
}

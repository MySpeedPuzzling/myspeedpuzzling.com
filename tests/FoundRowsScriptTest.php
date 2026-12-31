<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\PickRow;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A found player and a brand in a filter are the shared row of the lists under a field wherever they are found
 * (docs/design-system/forms.md "The list under a field"), never a row drawn by one page.
 */
final class FoundRowsScriptTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    /**
     * Scripts that draw a person in a list of their own => why
     */
    private const array OTHER_LISTS = [
        'comparison_add_controller.js' => 'its rows say the level and "added" too',
    ];

    public function testAPlayerHasTheFaceTheNameAndTheFactsUnderIt(): void
    {
        $rows = $this->rows('../assets/player_row.js', 'playerRow', [
            [['id' => 'a1', 'label' => 'Mara <b>Quill', 'code' => 'mara1', 'avatar' => '/mara.jpg?a=1&b=2'], ['facts' => ['Old Town'], 'after' => '<b>*</b>']],
            [['label' => null, 'code' => 'mara1', 'avatar' => null, 'country' => 'is'], []],
            [['label' => '#MARA1', 'code' => 'MARA1', 'hidden' => true, 'avatar' => '/never.jpg', 'country' => 'is'], ['facts' => ['']]],
            [['label' => 'Wanda Withoutaccount', 'code' => null], []],
        ]);

        self::assertSame([
            $this->row('player', '<img class="copuzzler-avatar" src="/mara.jpg?a=1&amp;b=2" alt="" loading="lazy">', 'Mara &lt;b&gt;Quill', [['#MARA1', 'Old Town']], '<b>*</b>'),
            // Without a name the code is the name, said once
            $this->row('player', '<span class="copuzzler-avatar copuzzler-avatar--icon" aria-hidden="true"><span class="fi fis fi-is"></span></span>', '#MARA1', []),
            $this->row('player', '<span class="copuzzler-avatar copuzzler-avatar--icon" aria-hidden="true"><i class="bi bi-person-circle"></i></span>', '#MARA1', []),
            $this->row('player', '<span class="copuzzler-avatar copuzzler-avatar--icon" aria-hidden="true"><i class="bi bi-person"></i></span>', 'Wanda Withoutaccount', []),
        ], $rows);
    }

    public function testABrandInAFilterHasItsLogoOrTheSignAndTheNumberUnderIt(): void
    {
        $words = ['message' => '{1}%count% puzzle|[0,Inf[%count% puzzles', 'locale' => 'en'];
        $rows = $this->rows('../assets/filter_option_row.js', 'filterOptionRow', [
            ['brand', ['name' => 'Moon & Sons', 'count' => 28, 'logo' => '/moon.png'], $words],
            ['brand', ['name' => 'Mole Hill', 'count' => 1, 'logo' => null], $words],
            ['artist', ['name' => 'Clara Brushwood', 'count' => 3], $words],
            ['artist', ['name' => 'The chosen one'], $words],
            // Neither a page from before nor another list gets an empty row
            ['brand', ['text' => 'Moon & Sons (28)'], $words],
            ['', ['name' => 'An event', 'count' => 3], $words],
        ]);

        self::assertSame([
            $this->row('brand', '<img alt="" src="/moon.png" loading="lazy" decoding="async">', 'Moon &amp; Sons', [['<span class="no-highlight">28 puzzles</span>']]),
            '<div>' . PickRow::html('brand', PickRow::sign('brand'), 'Mole Hill', [['<span class="no-highlight">1 puzzle</span>']]) . '</div>',
            $this->row('artist', '', 'Clara Brushwood', [['<span class="no-highlight">3 puzzles</span>']]),
            $this->row('artist', '', 'The chosen one', []),
            null,
            null,
        ], $rows);
    }

    public function testNoScriptDrawsAFoundPlayerByItself(): void
    {
        $byHand = [];
        $seen = 0;

        // The sheet of an event's participants has a table of its own until 28 February 2027
        foreach (new Finder()->files()->in(self::ROOT . '/assets/controllers')->name('*.js')->exclude('participants_sheet') as $file) {
            $script = $file->getContents();

            if (preg_match('/\boption: /', $script) !== 1 || preg_match('/player_face\.js|player_row\.js|player-search|playerSearch/', $script) !== 1 || isset(self::OTHER_LISTS[$file->getFilename()])) {
                continue;
            }

            $seen++;

            if (preg_match('/\b(playerRow|pickRow)\(/', $script) !== 1) {
                $byHand[] = $file->getFilename();
            }
        }

        self::assertGreaterThanOrEqual(5, $seen, 'The pickers of people are written in another way now: the guard sees none of them');
        self::assertSame([], $byHand, 'Use playerRow() of assets/player_row.js');
    }

    public function testEveryBrandAndArtistFilterSaysWhatItLists(): void
    {
        $silent = [];
        $seen = 0;

        foreach (new Finder()->files()->in(self::ROOT . '/templates')->name('*.twig') as $file) {
            // One field at a time: from its options to the end of its include or tag
            preg_match_all('/data-controller(?:\'?: \'|=")(tomselect-sync|marketplace-brand-filter)\b.*?(?:\}|>)/s', $file->getContents(), $fields, PREG_SET_ORDER);

            foreach ($fields as [$field, $controller]) {
                if ($controller === 'tomselect-sync' && preg_match('/\'(manufacturers|artists)\'|improvement-brand|moderation-brand|kind-value/', $field) !== 1) {
                    continue;
                }

                $seen++;

                if (preg_match('/data-' . $controller . '-kind-value\'?(?:: \'|=")(brand|artist)\b/', $field) !== 1) {
                    $silent[] = $file->getRelativePathname();
                }
            }
        }

        // The lists of one player fill theirs in the browser
        self::assertSame(2, substr_count((string) file_get_contents(self::ROOT . '/assets/controllers/collection_filter_controller.js'), '...this.rowsOf('));
        self::assertGreaterThanOrEqual(10, $seen, 'The filters are written in another way now: the guard does not see them');
        self::assertSame([], $silent);
    }

    /**
     * @param list<list<string>> $lines
     */
    private function row(string $kind, string $picture, string $name, array $lines, string $after = ''): string
    {
        return '<div>' . PickRow::html($kind, $picture === '' ? '' : '<span class="pick-row__picture">' . $picture . '</span>', $name, $lines, $after) . '</div>';
    }

    /**
     * @param list<list<mixed>> $calls
     * @return list<null|string>
     */
    private function rows(string $file, string $function, array $calls): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, '--input-type=module', '-e', <<<'JS'
            import { readFileSync } from 'node:fs';
            const { file, name, calls } = JSON.parse(readFileSync(0, 'utf8'));
            const module = await import(file);
            const escape = (value) => String(value).replace(/[&<>"]/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[char]));
            process.stdout.write(JSON.stringify(calls.map((call) => module[name](...call, escape))));
            JS]);
        $process->setInput(json_encode(['file' => 'file://' . __DIR__ . '/' . $file, 'name' => $function, 'calls' => array_map(static fn (array $call): array => array_map(static fn (mixed $value): mixed => $value === [] ? (object) [] : $value, $call), $calls)], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<null|string> $rows */
        $rows = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $rows;
    }
}

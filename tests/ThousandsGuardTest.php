<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Never a comma (nor a point) between the thousands: "18380", from 100000 "1 234 567" (Value\PlainNumber). A template
 * prints a number with `|plain_number`, a script with plainNumber() of assets/plain_number.js. `format_number` and
 * `locale_number` write "18,380" in English and "18.380" in German.
 *
 * The numbers here only fall: fewer than the number is fine, more or a new file is not. The admin is not looked at.
 */
final class ThousandsGuardTest extends TestCase
{
    /** @var array<string, array{int, string}> template => how many at most, and why they stay */
    private const array STAY = [
        '_achievement_info_modal.html.twig' => [1, 'the number on a medal, always four digits'],
        'competitor_page/_round.html.twig' => [1, 'a place in words ("3rd")'],
        'components/Players/Facts.html.twig' => [1, 'a value with decimals'],
        'home_feed/cards/listing.html.twig' => [1, 'a price'],
        'homepage.html.twig' => [2, 'exact numbers beside the rounded ones ("49,000+"), RoundedDownCount'],
        'insights/frames/pairs.html.twig' => [2, 'a value with decimals'],
        'insights/frames/rating.html.twig' => [9, 'a value with decimals'],
        'insights/frames/top.html.twig' => [1, 'a value with decimals'],
        'marketplace/_offer_price.html.twig' => [1, 'a price'],
        'methodology/index.html.twig' => [3, 'a value with decimals'],
        'my_data/_results.html.twig' => [1, 'a value with decimals'],
        'puzzle_result/_pace.html.twig' => [2, 'a value with decimals'],
        'puzzled/_macros.html.twig' => [2, 'Puzzled 2026: waits for a decision'],
        'puzzled/slides/_community.html.twig' => [2, 'Puzzled 2026: waits for a decision'],
        'puzzled/slides/_pieces.html.twig' => [2, 'Puzzled 2026: waits for a decision'],
        'puzzled/slides/_single.html.twig' => [1, 'Puzzled 2026: waits for a decision'],
        'puzzled/slides/_speed.html.twig' => [2, 'Puzzled 2026: waits for a decision'],
        'result_page/month.html.twig' => [1, 'a place in words ("3rd")'],
        'round_results/_official_row.html.twig' => [1, 'a place in words ("3rd")'],
    ];

    /** @var array<string, int> template => how many at most: the import and the search, not moved yet */
    private const array NOT_YET = [
        'data_import/_add_row.html.twig' => 3,
        'data_import/_adding_live.html.twig' => 2,
        'data_import/_catalogue_puzzle.html.twig' => 3,
        'data_import/_chooser.html.twig' => 4,
        'data_import/_file_size.html.twig' => 2,
        'data_import/_flow_footer.html.twig' => 1,
        'data_import/_flow_header.html.twig' => 1,
        'data_import/_flow_text.html.twig' => 2,
        'data_import/_group_cards.html.twig' => 9,
        'data_import/_import_puzzle_said.html.twig' => 2,
        'data_import/_not_ready.html.twig' => 7,
        'data_import/_on_profile_rows.html.twig' => 2,
        'data_import/_pages.html.twig' => 2,
        'data_import/_parsed_row.html.twig' => 2,
        'data_import/_photos_card.html.twig' => 5,
        'data_import/_pile_choose.html.twig' => 8,
        'data_import/_pile_counts.html.twig' => 2,
        'data_import/_pile_not_found.html.twig' => 3,
        'data_import/_pile_probably.html.twig' => 10,
        'data_import/_pile_working.html.twig' => 1,
        'data_import/_puzzle_tile.html.twig' => 2,
        'data_import/_sheet_state.html.twig' => 4,
        'data_import/_sheets_table.html.twig' => 6,
        'data_import/_to_fix.stream.html.twig' => 1,
        'data_import/_to_fix_all_no_time.html.twig' => 2,
        'data_import/_to_fix_count.html.twig' => 1,
        'data_import/_to_fix_group.html.twig' => 4,
        'data_import/_to_fix_left_out.html.twig' => 3,
        'data_import/add.html.twig' => 31,
        'data_import/add_list.html.twig' => 9,
        'data_import/add_said.html.twig' => 4,
        'data_import/add_times.html.twig' => 5,
        'data_import/added_rows.html.twig' => 4,
        'data_import/batch.html.twig' => 15,
        'data_import/columns.html.twig' => 11,
        'data_import/detail.html.twig' => 5,
        'data_import/group_answer.html.twig' => 3,
        'data_import/guide/_puzzle.html.twig' => 1,
        'data_import/guide/index.html.twig' => 2,
        'data_import/index.html.twig' => 2,
        'data_import/layouts.html.twig' => 2,
        'data_import/not_added_rows.html.twig' => 5,
        'data_import/not_added_times.html.twig' => 15,
        'data_import/puzzles.html.twig' => 14,
        'data_import/row.html.twig' => 1,
        'data_import/sheet.html.twig' => 5,
        'data_import/sheet_rows.html.twig' => 3,
        'data_import/undo.html.twig' => 9,
        'data_import/undo_confirm.html.twig' => 8,
        // Another session's
        'site_search/_filters.html.twig' => 1,
        'site_search/_results.html.twig' => 1,
    ];

    /** @var array<string, string> script => why it writes numbers itself */
    private const array SCRIPTS = [
        'plain_number.js' => 'the one for scripts',
        'controllers/barcode_scanner_controller.js' => 'the zoom, a value with decimals',
        'controllers/store_subscription_controller.js' => 'prices and lengths with their unit',
        'controllers/count_up_controller.js' => 'the old homepage, for pages still open or cached (docs/TODO.md)',
        'analytics-studio/format.js' => 'the page for commentators, moves with the Studio',
        'puzzled/story_controller.js' => 'Puzzled 2026: waits for a decision',
        'controllers/data_import_adding_controller.js' => 'the import, not moved yet',
        'controllers/data_import_progress_controller.js' => 'the import, not moved yet',
        'controllers/data_import_setup_controller.js' => 'the import, not moved yet',
    ];

    private const string TEMPLATES = __DIR__ . '/../templates';
    private const string ASSETS = __DIR__ . '/../assets';

    public function testNoTemplateWritesACommaBetweenTheThousands(): void
    {
        $tooMany = [];

        foreach (new Finder()->files()->in(self::TEMPLATES)->exclude('admin')->name('*.twig')->sortByName() as $file) {
            $template = (string) preg_replace('~\{#.*?#\}~s', '', $file->getContents());
            $found = (int) preg_match_all('~\|\s*(?:format_number|locale_number)\b~', $template);
            $path = $file->getRelativePathname();

            if ($found > (self::STAY[$path][0] ?? self::NOT_YET[$path] ?? 0)) {
                $tooMany[$path] = $found;
            }
        }

        self::assertSame([], $tooMany, 'Print the number with |plain_number');
    }

    public function testNoScriptFormatsNumbersItself(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(self::ASSETS)->name('*.js')->sortByName() as $file) {
            if (str_contains($file->getContents(), 'Intl.NumberFormat')) {
                $found[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], array_values(array_diff($found, array_keys(self::SCRIPTS))), 'Use plainNumber() of assets/plain_number.js');
    }
}

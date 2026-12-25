<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A second button is white (`btn-outline-secondary`, `btn-outline-primary`), a deleting one is `btn-delete`, a way out
 * `btn-quiet`, a word that does something `link-button` (assets/styles/components/_buttons.scss, DESIGN.md "Buttons").
 * Bootstrap's `btn-link` and its coloured outlines are the old look: what is left stands here, and its number only falls.
 */
final class OldButtonGuardTest extends TestCase
{
    private const string OLD = '/(?<![\w-])btn-(?:link|accent|outline-(?:accent|danger|dark|info|success|warning))(?![\w-])/';

    /** Admin pages, and the pages and scripts of a competition that runs live: their buttons are not decided yet */
    private const string OTHER_PAGES = '#^(
        templates/(admin|analytics_studio|compete|competition_toolkit|live_results|official_results|online_[a-z]+
        |sandbox|unofficial_results|manage_round_stopwatch)[/.]
        |templates/round_results/_organizer_claims_menu\.
        |assets/(displays|online)/
        |assets/controllers/(live_results|online_[a-z]+|results_desk)_controller\.js$
    )#x';

    private const string SHEET = 'the participants sheet: small on purpose between the cells, or on its dark bar';
    private const string PAYMENT = 'the green of paid, checked in and moved up in the participants sheet';

    /** @var array<string, array{int, string}> file => [how many, why it still looks like this] */
    private const array LEFT = [
        'assets/participants_sheet/sheet_grid.js' => [1, self::SHEET],
        'assets/participants_sheet/sheet_toasts.js' => [1, self::SHEET],
        'assets/participants_sheet/views/people_view.js' => [2, self::SHEET . '; ' . self::PAYMENT],
        'assets/participants_sheet/views/person_editor.js' => [1, self::PAYMENT],
        'templates/stopwatch.html.twig' => [1, 'stop in the list of stopwatches: its colour is not decided yet'],
    ];

    public function testNoNewButtonInTheOldLook(): void
    {
        $found = [];
        $root = dirname(__DIR__);

        foreach (new Finder()->files()->in([$root . '/templates', $root . '/assets'])->name(['*.html.twig', '*.js'])->sortByName() as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);

            if (preg_match(self::OTHER_PAGES, $path) === 1) {
                continue;
            }

            // A comment may name the old look
            $code = (string) preg_replace(['/\{#.*?#\}/s', '~/\*.*?\*/~s', '~^\s*//.*$~m'], '', $file->getContents());
            $count = (int) preg_match_all(self::OLD, $code);

            if ($count > 0) {
                $found[$path] = $count;
            }
        }

        $left = array_map(static fn (array $entry): int => $entry[0], self::LEFT);

        self::assertSame([], array_diff_assoc($found, $left), 'An old button look: use btn-outline-secondary, btn-delete, btn-quiet or link-button (DESIGN.md "Buttons"). When fewer are left, lower the number in LEFT.');
        self::assertSame([], array_diff_key($left, $found), 'Not there any more: take it off LEFT.');
    }

    public function testNoRedButtonOnTheAdminPages(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(dirname(__DIR__) . '/templates/admin')->name('*.html.twig')->sortByName() as $file) {
            if (preg_match('/(?<![\w-])btn-(?:outline-)?danger(?![\w-])/', $file->getContents()) === 1) {
                $found[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $found, 'What rejects, removes or takes back is white with red words: btn-delete (DESIGN.md "Buttons").');
    }
}

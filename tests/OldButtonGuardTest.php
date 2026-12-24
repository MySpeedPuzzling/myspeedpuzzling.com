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

    private const string FORM = 'the forms of a time and of a puzzle: their turn comes with the form fields';
    private const string SCAN = 'scanning several puzzles: its turn comes with the form fields';
    private const string FILTERS = 'goes with the filters of this page';
    private const string SHEET = 'the participants sheet: small on purpose between the cells, or on its dark bar';
    private const string GUEST = 'the quiet ways out of a registration without an account, a page younger than this list';
    private const string PAYMENT = 'the green of paid, checked in and moved up in the participants sheet';

    /** @var array<string, array{int, string}> file => [how many, why it still looks like this] */
    private const array LEFT = [
        'assets/controllers/copuzzler_picker_controller.js' => [3, self::FORM],
        'assets/controllers/time_form_autocomplete_controller.js' => [6, self::FORM],
        'assets/participants_sheet/sheet_grid.js' => [1, self::SHEET],
        'assets/participants_sheet/sheet_toasts.js' => [1, self::SHEET],
        'assets/participants_sheet/views/people_view.js' => [2, self::SHEET . '; ' . self::PAYMENT],
        'assets/participants_sheet/views/person_editor.js' => [1, self::PAYMENT],
        'templates/_copuzzler_picker.html.twig' => [2, self::FORM],
        'templates/_solving_time_form.html.twig' => [4, self::FORM],
        'templates/comparison/_line_up.html.twig' => [4, self::FILTERS],
        'templates/comparison/_preview_banner.html.twig' => [1, self::FILTERS],
        'templates/competition_picker/_series_preview.html.twig' => [2, self::FORM],
        'templates/components/MultiscanTray.html.twig' => [12, self::SCAN],
        'templates/guest_registration/link.html.twig' => [1, self::GUEST],
        'templates/guest_registration/sent.html.twig' => [2, self::GUEST],
        'templates/messaging/_system_message_bubble.html.twig' => [1, 'a message of the system in a conversation, its colours are not decided yet'],
        'templates/multiscan/_box_entry.html.twig' => [2, self::SCAN],
        'templates/photo_stash/_kept_photo_input.html.twig' => [1, self::FORM],
        'templates/puzzle-report/_report_duplicate_form.html.twig' => [1, self::FORM],
        'templates/puzzle/_code_inputs.html.twig' => [1, self::FORM],
        'templates/puzzle/_codes_help_link.html.twig' => [1, self::FORM],
        'templates/puzzle/_names_editor.html.twig' => [1, self::FORM],
        'templates/result_photos/_form_row.html.twig' => [1, self::FORM],
        'templates/stopwatch.html.twig' => [2, 'start and stop in the list of stopwatches: their colours are not decided yet'],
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
}

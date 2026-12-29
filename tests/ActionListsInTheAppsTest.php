<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * In the apps a list behind ⋯ is Apple's menu or Google's sheet (docs/design-system/action-lists.md "In the apps"). These can
 * show icon, words, a second line, a lock, "New" and a heading - nothing else. A list with more in it says
 * `data-native-list="page"` and stands here with its reason, so a new one is decided on purpose.
 */
final class ActionListsInTheAppsTest extends TestCase
{
    private const array THE_PAGES_OWN = [
        'collections/_display_mode.html.twig' => 'a sentence over the choices, and whose estimates',
        'live_event_pill/_pill.html.twig' => 'the live dot and a clock that counts on',
        'participants_sheet/_tools_menu.html.twig' => 'an organiser page, unchanged until March 2027',
        'players/_header.html.twig' => 'a field for another country',
        'puzzle_picker/_solving.html.twig' => 'faces',
        'round_results/_organizer_claims_menu.html.twig' => 'an organiser page, unchanged until March 2027',
    ];

    public function testEveryListAPhoneCannotShowSaysSo(): void
    {
        $marked = [];
        $fields = [];

        foreach (self::lists() as [$template, $tag, $lines]) {
            if (str_contains($tag, 'data-native-list="page"')) {
                $marked[] = $template;
            } elseif (preg_match('/<input(?![^>]*type="hidden")|<select|<textarea|form_widget|form_row|avatar|_choice_row/', $lines) === 1) {
                $fields[] = $template;
            }
        }

        sort($marked);

        self::assertSame(array_keys(self::THE_PAGES_OWN), $marked);
        self::assertSame([], $fields, 'A field or a face in a list the phone is to show: give it data-native-list="page"');
    }

    public function testTheSuggestionsUnderASearchFieldNeverComeHere(): void
    {
        $script = (string) file_get_contents(__DIR__ . '/../assets/action_list.js');

        // The suggestions under a search field (Tom Select) are no Bootstrap dropdown and never come here
        self::assertStringContainsString("querySelector(':scope > .action-list')", $script);
        self::assertStringNotContainsString('ts-dropdown', $script);
    }

    /**
     * @return iterable<array{string, string, string}> template, the opening tag, what stands in the list
     */
    private static function lists(): iterable
    {
        $directory = __DIR__ . '/../templates';

        foreach (new Finder()->files()->in($directory)->name('*.twig')->notPath('action_list') as $file) {
            preg_match_all('/<ul class="[^"]*\\baction-list\\b[^"]*"[^>]*>(.*?)<\/ul>/s', $file->getContents(), $lists, PREG_SET_ORDER);

            foreach ($lists as $list) {
                yield [$file->getRelativePathname(), substr($list[0], 0, (int) strpos($list[0], '{{') ?: 200), $list[1]];
            }
        }
    }
}

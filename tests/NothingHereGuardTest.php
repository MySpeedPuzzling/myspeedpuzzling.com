<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A list with nothing in it is `_nothing_here.html.twig` on every page (docs/design-system/nothing-here.md), never a grey line of the page's own.
 * A small part of a page says it in a small line (`_status_line.html.twig`, or `fs-sm` where it belongs to a field): those are not looked for here.
 */
final class NothingHereGuardTest extends TestCase
{
    /** Grey lines that stay, and why. The list only shrinks */
    private const array GREY_LINES = [
        'bracket.html.twig' => 'the bracket of an online event too, after 28 February 2027 (docs/TODO.md)',
        'competitor_page/list.html.twig' => 'behind the QR code of an online event too, after 28 February 2027 (docs/TODO.md)',
        'my_fields/_values_form.html.twig' => 'a part of a window with a form',
        'event_parts/_more_puzzles.html.twig' => 'on the page of an online event too, after 28 February 2027 (docs/TODO.md)',
        'free_trial_started.html.twig' => 'no list: what the trial does not ask for',
        'api_usage.html.twig' => 'in the place of a chart, inside its card',
    ];

    public function testNoPageDrawsAnEmptyListOfItsOwn(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->notPath(['admin', 'emails'])->name('*.twig') as $file) {
            // The whole sentence in grey and nothing else on the line, its text named "empty", "none" or "no_…"
            if (preg_match('/<p class="text-muted(?: m[tby]-\d)*"[^>]*>\{\{ \'[a-z_.]*(?:empty|\.none(?:_\w+)?|\.no_\w+)\'\|trans/', $file->getContents()) === 1) {
                $found[] = $file->getRelativePathname();
            }
        }

        self::assertEqualsCanonicalizing(array_keys(self::GREY_LINES), $found, 'Take _nothing_here.html.twig');
    }
}

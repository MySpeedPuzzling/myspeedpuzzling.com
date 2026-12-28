<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Grey words are `$text-soft` (5.9:1 on white), never the pale greys `$quiet` (`$gray-600`, 3.6:1) and `$pale` (`$gray-500`, 2.1:1): those are
 * for icons, marks, empty pictures, lines and what is switched off (DESIGN.md "Colors").
 *
 * A pale grey `color:` passes when its selector says that it is an icon, a picture or switched off; anything else stands in
 * MARKS with the reason. New words: use `$text-soft`, never a new line here.
 */
final class PaleGreyWordsGuardTest extends TestCase
{
    private const string STYLES = __DIR__ . '/../assets/styles/';

    /** The online event's pages, displays and the embedded tables have greys of their own; _colours.scss gives the greys their names */
    private const string OTHER_SHEETS = '~^(_colours|online_|compete|display|analytics_studio|puzzled_story|standing_embed|_compete-)~';

    private const string PALE = '(?:(?:\$|--cz-)gray-[56]00|\$(?:quiet|pale)(?![\w-]))';

    private const string SAYS_NO_WORDS = '~(\.bi\S*|\bi|i:first-child|icon\S*|chevron|thumb|picture|-go|__lock|-locked|remove|clear|handle|empty|:disabled\)?|\.disabled|is-disabled|disabled-color|::before|::after|::placeholder)$~';

    /** Selector => what it is. Not for words. */
    private const array MARKS = [
        // Icons and icon buttons
        '&--unavailable' => 'the icon of a player who is gone',
        '&--wait' => 'the icon of a membership that waits',
        '&__hide' => 'the cross that hides a suggestion',
        '&.is-static' => 'the clapping hands nobody can press',
        '.rx-glyph' => 'the clapping hands',
        '.post-action' => 'the bubble and the pencil under a result',
        '.ep-upload-menu .btn' => 'three dots',
        '.hf-menu-button' => 'three dots',
        '.puzzle-row-menu-button' => 'three dots',
        '.ps-actions > .dropdown-toggle' => 'three dots',
        '.progress-help-link' => 'a question mark',
        '.stopwatch-shelf-delete' => 'a bin',
        '.lg-mark-missing' => 'the icon "one of them was missing"',
        '.btn-dislike' => 'a thumb',
        // Dashes and separators
        '&--none' => 'a dash',
        '&__none' => 'a dash',
        '.lpp-none' => 'a dash or a question mark',
        '.lg-missed' => 'a dash, a missed week',
        '.lg-missed.lg-struck' => 'a dash, a missed week',
        '.player-strip-sep' => 'a separator',
        '.stopwatch-separator' => 'the colon of the clock',
        // Switched off
        '&.is-none' => 'an action that fits no scanned puzzle',
        '.lw-week-label' => 'a week without puzzling',
        '&.nextMonthDay' => 'a day of the next month',
        // Elsewhere
        '.token.cdata, .token.comment, .token.doctype, .token.prolog' => 'the colours of code',
        '.competitor-round-clock-note' => 'the competitor\'s own page, changes with the pages of the online event',
        '.competitor-round.is-phase-stopped .competitor-round-clock-time' => 'the competitor\'s own page, changes with the pages of the online event',
    ];

    public function testWordsAreNeverPaleGrey(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(self::STYLES)->name('*.scss')->sortByName() as $file) {
            $path = $file->getRelativePathname();

            if (preg_match(self::OTHER_SHEETS, $path) === 1) {
                continue;
            }

            foreach (self::paleColours($file->getContents()) as $line => $selector) {
                if (preg_match(self::SAYS_NO_WORDS, $selector) !== 1 && !isset(self::MARKS[$selector])) {
                    $found[] = "{$path}:{$line} {$selector}";
                }
            }
        }

        self::assertSame([], $found, 'Pale grey words, use $text-soft');
    }

    public function testTheSharedMutedTextIsTheDarkerGrey(): void
    {
        $variables = file_get_contents(self::STYLES . '_variables.scss');

        self::assertIsString($variables);

        foreach (['text-muted', 'blockquote-footer-color', 'form-text-color', 'breadcrumb-active-color'] as $name) {
            self::assertMatchesRegularExpression('~^\$' . $name . ':\s+\$text-soft !default;~m', $variables);
        }
    }

    public function testTheGuardSeesAPaleWord(): void
    {
        $scss = <<<'SCSS'
            .card {
                // color: $gray-600;
                border-color: $gray-600;
                &__note { color: $gray-600; }
                .bi { color: $gray-600; }
                &:not(#{$x}) small {
                    color: rgba($gray-500, .9) !important;
                }
            }
            $card-muted: $gray-600;
            .panel {
                border-color: $pale;
                &__hint { color: $quiet; }
                small { color: $pale !important; }
            }
            $panel-soft: $pale;
            SCSS;

        self::assertSame([4 => '&__note', 5 => '.bi', 7 => '&:not(#) small', 10 => '$card-muted', 13 => '&__hint', 14 => 'small', 16 => '$panel-soft'], self::paleColours($scss));
    }

    /**
     * @return array<int, string> line => the innermost selector, or the name of a variable that hands the pale grey on
     */
    private static function paleColours(string $scss): array
    {
        $found = [];
        $selectors = [];

        foreach (explode("\n", $scss) as $index => $line) {
            $line = (string) preg_replace(['~(?<!:)//.*$~', '~#\{\$\w+\}~'], ['', '#'], $line);

            if (preg_match('~^\s*(\$[\w-]*(?:muted|soft|quiet|faint|text|color))\s*:\s*' . self::PALE . '~', $line, $variable) === 1) {
                $found[$index + 1] = $variable[1];
            }

            foreach (preg_split('~([{};])~', $line, flags: PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if ($part === '}') {
                    array_pop($selectors);
                } elseif ($part === '{') {
                    $selectors[] = $before ?? '';
                } elseif (preg_match('~^\s*color\s*:.*' . self::PALE . '~', $part) === 1) {
                    $found[$index + 1] = $selectors[array_key_last($selectors) ?? 0] ?? '';
                }

                $before = trim($part);
            }
        }

        return $found;
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One found entry of a picker's list - brand, puzzle, event (docs/design-system/forms.md "The list under a field"): a picture of
 * 44 px, the name, the facts under it. Artists and players get the same markup in the browser (assets/pick_row.js, held equal by
 * PickRowParityTest), the look is _pick-row.scss.
 *
 * Built in PHP and as short as it can be: the brand and puzzle lists hold thousands of rows (PuzzleChoicesBuilder).
 * **Everything passed in is HTML**: what a player typed is escaped by the caller.
 */
final class PickRow
{
    /** What stands where a brand or an event has no logo: base.html.twig prints each drawing once, a row only points to it */
    public const array SIGNS = ['brand', 'event'];

    /**
     * @param string $picture picture(), sign(), or '' for a list in which nothing has a picture
     * @param list<list<string>> $lines facts by line; a line breaks between its facts, and an empty fact is left out
     * @param string $after what stands beside the name ("live")
     */
    public static function html(string $kind, string $picture, string $name, array $lines, string $after = ''): string
    {
        $words = '<span class="pick-row__name">' . $name . '</span>' . $after;

        foreach ($lines as $facts) {
            $facts = array_filter($facts, static fn (string $fact): bool => $fact !== '');

            if ($facts !== []) {
                // The space keeps them apart for a search in the plain text, the dot between them is drawn
                $words .= '<span class="pick-row__facts"><span>' . implode('</span> <span>', $facts) . '</span></span>';
            }
        }

        return '<span class="pick-row pick-row--' . $kind . '">' . $picture . '<span class="pick-row__words">' . $words . '</span></span>';
    }

    public static function picture(string $url, bool $lazy = false): string
    {
        return '<span class="pick-row__picture"><img alt="" src="' . $url . '"' . ($lazy ? ' loading="lazy" decoding="async"' : '') . '></span>';
    }

    /**
     * @param value-of<self::SIGNS> $icon
     */
    public static function sign(string $icon): string
    {
        return '<span class="pick-row__picture pick-row__picture--sign"><svg aria-hidden="true"><use href="#own-icon-' . $icon . '"/></svg></span>';
    }
}

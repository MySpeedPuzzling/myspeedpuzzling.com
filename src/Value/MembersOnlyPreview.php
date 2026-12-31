<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The made-up shapes behind a members-only lock (templates/members_only/_preview.html.twig, drawn in _members-only.scss).
 * The same for everybody, without a word or a number.
 */
enum MembersOnlyPreview: string
{
    /** The coloured range of a prediction */
    case Zones = 'zones';

    /** Everybody's times as bars, one of them marked */
    case Histogram = 'histogram';

    /** Times going down over the tries or months */
    case Line = 'line';

    /** A level and a bar for each trait of a puzzle */
    case Traits = 'traits';

    /** The next one to catch up with: a picture, a name, a bar */
    case Rank = 'rank';

    /** Days as small squares, some of them busier */
    case Heat = 'heat';

    /** Three puzzles below each other, lent or just scanned: a picture, two lines, who has it */
    case Loans = 'loans';

    /** Three offers side by side: a picture, two lines, a price */
    case Offers = 'offers';

    /** Puzzles of each of the last twelve months as bars - small, on the player card */
    case Months = 'months';

    /** What somebody wrote: a round picture and two lines of words */
    case Words = 'words';

    /** How many equal parts the shape is made of; their sizes and colours are in the stylesheet. */
    public function parts(): int
    {
        return match ($this) {
            self::Zones => 5,
            self::Histogram => 15,
            self::Line => 0,
            self::Traits, self::Words => 3,
            self::Rank => 4,
            self::Heat => 56,
            self::Loans, self::Offers => 9,
            self::Months => 12,
        };
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/** What a window about somebody's own pair or team is for (WholeTeamWindow) - `do` in its address */
enum WholeTeamStep: string
{
    public const string FIELD = 'do';

    // Somebody more on a free place
    case Add = 'add';
    case TeamName = 'team-name';
    // Who else is to be in it, while it waits for its places
    case People = 'people';
    // Somebody the captain wrote down: their link, and what can be done about them
    case Person = 'person';
    case PersonName = 'person-name';
    case TakeOff = 'take-off';
    case Answer = 'answer';
    case HandOver = 'hand-over';
    // A teammate leaves it, or the captain says what becomes of it
    case End = 'end';

    public function isAboutSomebody(): bool
    {
        return in_array($this, [self::Person, self::PersonName, self::TakeOff, self::Answer], true);
    }

    /** What stands on the page around the card changes with it: rounds, payment */
    public function changesThePage(): bool
    {
        return $this === self::HandOver || $this === self::End;
    }
}

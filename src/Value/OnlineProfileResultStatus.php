<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What became of an online result on its way to the profile (OnlineProfileResult, docs/features/online-competitions/
 * venue-parts.md §1 "The result goes to the profile"):
 * - `added`: an ordinary result of the player with `timeId`;
 * - `hidden`: a hidden result (SaveHiddenResult with `timeId` = the future result's id) - the organiser keeps the puzzle
 *   secret; it comes out at the reveal by the hidden results' own release;
 * - `refused`: the add said no for good (a first try taken, too fast, …) - the round page's "Add to my profile" and the
 *   prefilled form stay the player's way;
 * - `removed`: taken off the profile again by us - "Keep puzzling", the switch turned off, the official result taken
 *   back before anybody touched it. The next confirmed result adds anew with a new id.
 */
enum OnlineProfileResultStatus: string
{
    case Added = 'added';
    case Hidden = 'hidden';
    case Refused = 'refused';
    case Removed = 'removed';

    /**
     * A result of ours stands under `timeId` (shown or waiting for its moment)
     */
    public function standsOnProfile(): bool
    {
        return $this === self::Added || $this === self::Hidden;
    }
}

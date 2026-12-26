<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Names somebody typed, as a choice of one: do they fit the shared switch (templates/_seg_switch.html.twig) on one line of the
 * narrowest phone? Two to four, and their letters plus four for each (a number beside it, the room around) make 40 at most: 32
 * letters for two names, 28 for three, 24 for four. A Japanese letter is as wide as two. Anything else is a button that opens
 * the list.
 */
final class ShortNames
{
    private const int ROOM = 40;
    private const int AROUND_A_NAME = 4;

    /**
     * @param array<string> $names
     */
    public static function fitTheSwitch(array $names): bool
    {
        $count = count($names);

        return $count >= 2
            && $count <= 4
            && mb_strwidth(implode('', $names)) + $count * self::AROUND_A_NAME <= self::ROOM;
    }
}

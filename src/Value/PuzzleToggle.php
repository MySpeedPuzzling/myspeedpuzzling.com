<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Request;

/**
 * How a wishlist change was sent (its field `toggle`): by one tap on the puzzle page's heart - its message then offers Undo -
 * or by that Undo, which needs no message. Null = the ⋯ menu, a dialog, a list.
 */
enum PuzzleToggle: string
{
    case Tap = 'tap';
    case Undo = 'undo';

    public static function sentBy(Request $request): null|self
    {
        return self::tryFrom($request->request->getString('toggle'));
    }
}

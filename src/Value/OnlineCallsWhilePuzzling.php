<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Whose pages show the other participants' cameras while people puzzle (docs/features/online-competitions/
 * call-while-puzzling.md):
 * - nobody: the page of before - the others are seen before the start and after the finish only (every older round)
 * - second_screen: on a device that does not film
 * - everywhere: on the filming phone too
 *
 * Whoever is shown agreed to it before the start; the two values above nobody show the same people.
 */
enum OnlineCallsWhilePuzzling: string
{
    case Nobody = 'nobody';
    case SecondScreen = 'second_screen';
    case Everywhere = 'everywhere';

    /**
     * How much it shows - a round that has started may only go down (nobody is shown more than they agreed to)
     */
    public function isMoreThan(self $other): bool
    {
        $order = [self::Nobody, self::SecondScreen, self::Everywhere];

        return array_search($this, $order, true) > array_search($other, $order, true);
    }
}

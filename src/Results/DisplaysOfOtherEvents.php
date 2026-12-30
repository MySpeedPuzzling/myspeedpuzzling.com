<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What "Use a display from another event" lists: the newest ones, the others behind "More displays".
 */
readonly final class DisplaysOfOtherEvents
{
    /**
     * @param list<DisplayOfAnotherEvent> $newest
     * @param list<DisplayOfAnotherEvent> $more
     */
    public function __construct(
        public array $newest,
        public array $more,
    ) {
    }
}

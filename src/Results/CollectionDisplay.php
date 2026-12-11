<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CollectionDisplayMode;

/**
 * What a collection page renders next to its items for the current viewer:
 * the display mode and, while it shows them, the viewer's own times keyed by
 * puzzle id.
 */
readonly final class CollectionDisplay
{
    /**
     * @param array<string, PlayerPuzzleTimes> $myTimes
     */
    public function __construct(
        public CollectionDisplayMode $mode,
        public array $myTimes = [],
    ) {
    }

    public static function off(): self
    {
        return new self(CollectionDisplayMode::Off);
    }

    /**
     * Template variables: `display_mode` always, `my_times` only while the
     * mode shows times - the item partial keys "render my times" on `my_times`
     * being defined at all, so Off must not hand it an empty map.
     *
     * @return array<string, mixed>
     */
    public function templateParameters(): array
    {
        $parameters = ['display_mode' => $this->mode];

        if ($this->mode->showsTimes()) {
            $parameters['my_times'] = $this->myTimes;
        }

        return $parameters;
    }
}

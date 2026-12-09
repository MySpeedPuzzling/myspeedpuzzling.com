<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

readonly final class RecapColourChip
{
    /**
     * A clean, clearly recognisable swatch per colour family (the `colors` analyzer's families) - a chip shows its
     * family's swatch, never the average colour of the covers (an "orange" averaged from pictures looked beige)
     */
    public const array SWATCHES = [
        'red' => '#e5484d',
        'orange' => '#f76b15',
        'yellow' => '#ffc53d',
        'green' => '#30a46c',
        'teal' => '#12a594',
        'blue' => '#3e7bf6',
        'purple' => '#8e4ec6',
        'pink' => '#e93d82',
        'brown' => '#a0643c',
    ];

    /**
     * @param string $hex the most frequent main colour of the family's covers (stored; drawn nowhere - swatch() is)
     */
    public function __construct(
        public string $family,
        public string $hex,
        public int $stripes,
    ) {
    }

    public static function isKnown(string $family): bool
    {
        return isset(self::SWATCHES[$family]);
    }

    public function swatch(): string
    {
        return self::SWATCHES[$this->family] ?? $this->hex;
    }
}

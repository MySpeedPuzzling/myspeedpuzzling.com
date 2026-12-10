<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One fact of the recap prediction card's "Why?": a big value ("36:58", "≈ 9 %"; a translation key when
 * $valueIsKey), its label (a translation key with its parameters; %date% filled from $date by the template) and an
 * optional second part after " · " (where the number came from).
 */
final readonly class RecapPredictionFact
{
    /**
     * @param array<string, int|string> $params
     * @param array<string, int|string> $subParams
     */
    public function __construct(
        public string $value,
        public string $labelKey,
        public array $params = [],
        public bool $valueIsKey = false,
        public null|DateTimeImmutable $date = null,
        public null|string $subKey = null,
        public array $subParams = [],
    ) {
    }
}

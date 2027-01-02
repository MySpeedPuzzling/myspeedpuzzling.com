<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A bag nobody added yet, as the player describes it: two answers, everything else is the whole's (AddFormBags).
 */
readonly final class NewBag
{
    /**
     * @param list<string> $eans
     */
    public function __construct(
        public string $name,
        public int $piecesCount,
        public string $manufacturerId,
        public array $eans,
        public null|string $nameLanguage,
    ) {
    }
}

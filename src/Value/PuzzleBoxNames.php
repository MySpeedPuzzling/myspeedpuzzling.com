<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\PuzzleBox;

/**
 * Everything a box is called: its main name with the language, and the other names.
 */
readonly final class PuzzleBoxNames
{
    // Null = English or not known
    public null|string $language;

    public function __construct(
        public string $name,
        null|string $language = null,
        public PuzzleNames $others = new PuzzleNames(),
    ) {
        $this->language = LanguageTag::ofMainTitle($language);
    }

    public static function of(PuzzleBox $box): self
    {
        return new self($box->name, $box->nameLanguage, $box->alternativeNames());
    }
}

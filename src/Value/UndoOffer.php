<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Undo" in a message (_toast_stream.html.twig): the form its button sends. What the fields say comes back from the page, so
 * whoever takes them checks every one.
 */
readonly final class UndoOffer
{
    /**
     * @param string $toggle which of the puzzle page's switches it turns back: 'wish' or 'collection'
     * @param array<string, string|list<string>> $fields
     */
    public function __construct(
        public string $toggle,
        public string $url,
        public array $fields,
    ) {
    }
}

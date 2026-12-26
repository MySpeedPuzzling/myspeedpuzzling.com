<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Symfony\Component\HttpFoundation\Request;

/**
 * "Undo" in a message (_toast_stream.html.twig): the form its button sends. What the fields say comes back from the page, so
 * whoever takes them checks every one - first whether it was made for the player who is signed in now (isFor()): somebody else
 * may have signed in on another tab, and would get the puzzle.
 */
readonly final class UndoOffer
{
    private const string FOR_PLAYER = 'undoFor';

    /** @var array<string, string|list<string>> */
    public array $fields;

    /**
     * @param array<string, string|list<string>> $fields
     * @param null|string $toggle which of the puzzle page's switches it turns back: 'wish' or 'collection' - null = none, a list
     */
    public function __construct(
        public string $url,
        string $playerId,
        array $fields,
        public null|string $toggle = null,
    ) {
        $this->fields = [self::FOR_PLAYER => $playerId, ...$fields];
    }

    public static function isFor(Request $request, string $playerId): bool
    {
        return $request->request->getString(self::FOR_PLAYER) === $playerId;
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\DeletedNames;

use SpeedPuzzling\Web\Value\EventResultsImport\ParsedEvent;
use SpeedPuzzling\Web\Value\EventResultsImport\ParsedEventRow;

/**
 * An organizer's results sheet still holds a name that was deleted for good (hidden-names.md "Deleting a name"): its row
 * is read as the result stored without the name - under a key nobody reads a name from - so an import updates that result
 * and never makes a second one with the name back.
 */
readonly final class DeletedNamesInResultsSheet
{
    private const string PREFIX = 'deleted:';

    public function __construct(
        private DeletedNameKey $deletedNameKey,
    ) {
    }

    public static function isDeleted(string $teamKey): bool
    {
        return str_starts_with($teamKey, self::PREFIX);
    }

    public function keyFor(string $teamKey): string
    {
        return self::isDeleted($teamKey) ? $teamKey : self::PREFIX . $this->deletedNameKey->of($teamKey);
    }

    /**
     * @param array<array-key, null|string> $storedNames team key => the name stored with it, of the event's results
     */
    public function replaced(ParsedEvent $event, array $storedNames): ParsedEvent
    {
        $deleted = array_filter($storedNames, static fn (int|string $key): bool => self::isDeleted((string) $key), ARRAY_FILTER_USE_KEY);

        if ($deleted === []) {
            return $event;
        }

        return $event->withRows(array_map(function (ParsedEventRow $row) use ($deleted): ParsedEventRow {
            $key = $this->keyFor($row->teamKey);

            return isset($deleted[$key]) ? $row->named($deleted[$key], $key) : $row;
        }, $event->rows));
    }
}

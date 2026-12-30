<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Remember my filters" on one's own results (docs/design-system/filters.md): what the browser kept of the list and hands over for
 * this visit, in the header of the page's request (Services\RequestedKeptRows) or to the component. The list checks it like a tap.
 */
final readonly class RememberedResultFilters
{
    private const int LONGEST = 4000;

    private function __construct(
        /** As the page's address says it: "brand=Ravensburger&pieces=1000" */
        public string $chosen,
        /** The private ones, so never in the address: a collection's id, the own fields as codes */
        public null|string $collection,
        /** @var array<string, string> field id => spec */
        public array $ownFields,
        /** A page loaded again: its address says all but the private ones. It shows the list as it was left, so nothing is said of it */
        public bool $again,
        private string $newest,
        private int $rows,
    ) {
    }

    public static function fromJson(string $json): null|self
    {
        return strlen($json) > self::LONGEST ? null : self::fromInput(json_decode($json, true));
    }

    public static function fromInput(mixed $entry): null|self
    {
        $seen = is_array($entry) ? $entry['seen'] ?? null : null;

        if (
            is_array($entry) === false
            || is_array($seen) === false
            || is_string($entry['chosen'] ?? null) === false
            || is_string($seen['newest'] ?? null) === false
            || is_int($seen['rows'] ?? null) === false
        ) {
            return null;
        }

        $private = is_array($entry['private'] ?? null) ? $entry['private'] : [];
        $collection = $private['collection'] ?? null;

        return new self(
            $entry['chosen'],
            is_string($collection) ? $collection : null,
            OwnFieldFilter::fromUserInput($private['own'] ?? null)->specs(),
            ($entry['again'] ?? null) === true,
            $seen['newest'],
            $seen['rows'],
        );
    }

    /**
     * A result was added since: that visit shows the whole list, so the new one is in sight. The same rule as hasMore() in
     * assets/remembered_filters.js - a removal, its Undo and an edit add nothing
     *
     * @param array{newest: string, rows: int} $now
     */
    public function isFromBefore(array $now): bool
    {
        return $now['newest'] > $this->newest || $now['rows'] > $this->rows;
    }
}

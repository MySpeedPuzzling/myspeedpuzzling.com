<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * "Remember my filters" on a list the server filters (docs/design-system/filters.md): what the browser kept of it and hands over for
 * this visit, in the header of the page's request (Services\RequestedKeptRows) or to the component. The list checks it like a tap.
 */
final readonly class RememberedFilters
{
    private const int LONGEST = 4000;

    private function __construct(
        /** As the page's address says it: "brand=Ravensburger&pieces=1000" */
        public string $chosen,
        /** The private ones, so never in the address: a collection's id, the own fields as codes */
        public null|string $collection,
        /** @var array<string, string> field id => spec */
        public array $ownFields,
        /** A page loaded again, by a reload, a pull to refresh or the apps themselves: the list as it was left, so nothing is said of it */
        public bool $again,
        private string $newest,
        private int $rows,
        /** Whose they are, where the page's address does not say it (the marketplace, the puzzle database) */
        private null|string $player,
        /** @var array<int|string, mixed> what $chosen says, by name */
        private array $said,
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
        $player = $entry['player'] ?? null;
        parse_str($entry['chosen'], $said);

        return new self(
            $entry['chosen'],
            is_string($collection) ? $collection : null,
            OwnFieldFilter::fromUserInput($private['own'] ?? null)->specs(),
            ($entry['again'] ?? null) === true,
            $seen['newest'],
            $seen['rows'],
            is_string($player) ? $player : null,
            $said,
        );
    }

    /**
     * What an address of the list says, for its next rows (Controller\Marketplace\MarketplaceOffersController)
     *
     * @param array<mixed> $query
     */
    public static function ofAddress(array $query): self
    {
        return new self(http_build_query($query), null, [], false, '', 0, null, $query);
    }

    /**
     * Another player signed in meanwhile, in another tab: the page still handed over the filters of the one before
     */
    public function isOf(string $playerId): bool
    {
        return $this->player === $playerId;
    }

    public function hasPrivate(): bool
    {
        return $this->collection !== null || $this->ownFields !== [];
    }

    /**
     * @param list<string> $names
     */
    public function names(array $names): bool
    {
        return array_intersect_key($this->said, array_flip($names)) !== [];
    }

    /**
     * An address says these filters and no others. A Live component writes the ones that are off too: "unboxed=0", "country="
     *
     * @param array<mixed> $query
     * @param list<string> $names every filter an address of the list can hold
     */
    public function isIn(array $query, array $names): bool
    {
        $isOn = static fn (mixed $value): bool => in_array($value, ['', '0', []], true) === false;
        $inAddress = array_filter(array_intersect_key($query, array_flip($names)), $isOn);
        $kept = array_filter($this->said, $isOn);
        ksort($inAddress);
        ksort($kept);

        return $inAddress === $kept;
    }

    public function text(string $name): string
    {
        return $this->textOrNull($name) ?? '';
    }

    public function textOrNull(string $name): null|string
    {
        $value = $this->said[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function number(string $name): null|float
    {
        return is_numeric($this->text($name)) ? (float) $this->text($name) : null;
    }

    public function wholeNumber(string $name): null|int
    {
        return ctype_digit($this->text($name)) ? (int) $this->text($name) : null;
    }

    public function isOn(string $name): bool
    {
        return $this->text($name) === '1';
    }

    /**
     * @return list<string>
     */
    public function texts(string $name): array
    {
        $values = $this->said[$name] ?? null;

        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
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

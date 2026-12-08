<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueGroup;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;

/**
 * The whole-list edit of a league's divisions or sides (SetLeagueDivisions, SetLeagueGroups): which existing ones stay
 * (renamed, moved), which are new and which go - names trimmed, unique per league with case ignored, within the limit.
 *
 * @template T of LeagueDivision|LeagueGroup
 */
final readonly class LeagueNamedItems
{
    /**
     * @param list<array{null|T, string}> $items in order: the existing one (null = new) and its clean name
     * @param list<T> $kept
     * @param list<T> $removed
     */
    private function __construct(
        public array $items,
        public array $kept,
        public array $removed,
    ) {
    }

    /**
     * @template I of LeagueDivision|LeagueGroup
     *
     * @param list<I> $current
     * @param list<LeagueNamedItem> $wanted
     *
     * @return self<I>
     *
     * @throws LeagueInputRefused
     */
    public static function plan(array $current, array $wanted, string $field, int $nameMaxLength, int $maxCount): self
    {
        if (count($wanted) > $maxCount) {
            throw new LeagueInputRefused($field, LeagueInputRefused::TOO_MANY);
        }

        $byId = [];

        foreach ($current as $item) {
            $byId[$item->id->toString()] = $item;
        }

        $items = [];
        $kept = [];
        $names = [];

        foreach ($wanted as $want) {
            $name = League::cleanName($want->name, $field, $nameMaxLength);
            $key = mb_strtolower($name);

            if (isset($names[$key])) {
                throw new LeagueInputRefused($field, LeagueInputRefused::DUPLICATE);
            }

            $names[$key] = true;
            $existing = null;

            if ($want->id !== null) {
                $existing = $byId[strtolower($want->id)] ?? throw new LeagueInputRefused($field, LeagueInputRefused::UNKNOWN);
                unset($byId[strtolower($want->id)]);
                $kept[] = $existing;
            }

            $items[] = [$existing, $name];
        }

        // @phpstan-ignore return.type (PHPStan 2.4.0 false positive: it widens I through null|I in $items' shape; every argument is I)
        return new self($items, $kept, array_values($byId));
    }
}

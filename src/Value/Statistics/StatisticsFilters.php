<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

use SpeedPuzzling\Web\Results\SolvedPuzzle;

/**
 * The members' filters of the statistics page (docs/features/player-statistics.md "Filters"): puzzle sizes, brands,
 * 1st tries, unboxed, at events or at home, timed or relax. They narrow the results before anything is counted, so
 * every number on the page answers the same question. Free viewers get none() - the page strips the parameters.
 */
readonly final class StatisticsFilters
{
    public const string WHERE_EVENTS = 'events';
    public const string WHERE_HOME = 'home';
    public const string TIMING_TIMED = 'timed';
    public const string TIMING_RELAX = 'relax';

    /**
     * @param list<int> $pieces
     * @param list<string> $brands
     * @param null|array<string, true> $onlyResults
     */
    public function __construct(
        public array $pieces = [],
        public array $brands = [],
        public bool $onlyFirstTries = false,
        public bool $onlyUnboxed = false,
        public null|string $where = null,
        public null|string $timing = null,
        // The owner's own fields (docs/features/own-field-filters.md F1): the ids of the results their filter keeps,
        // null = no such filter. Set by the page for the signed-in owner only, never from the URL
        public null|array $onlyResults = null,
    ) {
    }

    /**
     * @param null|array<string, true> $resultIds
     */
    public function withOnlyResults(null|array $resultIds): self
    {
        return new self($this->pieces, $this->brands, $this->onlyFirstTries, $this->onlyUnboxed, $this->where, $this->timing, $resultIds);
    }

    public static function none(): self
    {
        return new self();
    }

    /**
     * From the page's query values - anything unknown is dropped, never an error
     *
     * @param array<mixed> $pieces
     * @param array<mixed> $brands
     */
    public static function fromQuery(
        array $pieces,
        array $brands,
        null|string $firstTries,
        null|string $unboxed,
        null|string $where,
        null|string $timing,
    ): self {
        $piecesValues = [];

        foreach ($pieces as $value) {
            $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);

            if (is_int($number)) {
                $piecesValues[$number] = $number;
            }
        }

        $brandValues = [];

        foreach ($brands as $value) {
            if (is_string($value) && trim($value) !== '' && mb_strlen($value) <= 255) {
                $brandValues[$value] = $value;
            }

            if (count($brandValues) >= 50) {
                break;
            }
        }

        sort($piecesValues);
        sort($brandValues);

        return new self(
            pieces: array_slice($piecesValues, 0, 50),
            brands: $brandValues,
            onlyFirstTries: $firstTries === '1',
            onlyUnboxed: $unboxed === '1',
            where: in_array($where, [self::WHERE_EVENTS, self::WHERE_HOME], true) ? $where : null,
            timing: in_array($timing, [self::TIMING_TIMED, self::TIMING_RELAX], true) ? $timing : null,
        );
    }

    public function matches(SolvedPuzzle $result): bool
    {
        if ($this->onlyResults !== null && isset($this->onlyResults[$result->timeId]) === false) {
            return false;
        }

        if ($this->pieces !== [] && !in_array($result->piecesCount, $this->pieces, true)) {
            return false;
        }

        if ($this->brands !== [] && !in_array($result->manufacturerName, $this->brands, true)) {
            return false;
        }

        if ($this->onlyFirstTries && $result->firstAttempt === false) {
            return false;
        }

        if ($this->onlyUnboxed && $result->unboxed === false) {
            return false;
        }

        if ($this->where === self::WHERE_EVENTS && $result->competitionId === null) {
            return false;
        }

        if ($this->where === self::WHERE_HOME && $result->competitionId !== null) {
            return false;
        }

        if ($this->timing === self::TIMING_TIMED && $result->time === null) {
            return false;
        }

        if ($this->timing === self::TIMING_RELAX && $result->isRelax() === false) {
            return false;
        }

        return true;
    }

    /**
     * How many filters are on - the Filters button says it
     */
    public function activeCount(): int
    {
        return ($this->pieces !== [] ? 1 : 0)
            + ($this->brands !== [] ? 1 : 0)
            + ($this->onlyFirstTries ? 1 : 0)
            + ($this->onlyUnboxed ? 1 : 0)
            + ($this->where !== null ? 1 : 0)
            + ($this->timing !== null ? 1 : 0);
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Request;

/**
 * What a Records page shows (docs/features/leaderboards.md "Records"): the type (solo / pairs / groups) and piece count
 * - a path of their own for the preset boards (PRESETS: indexed, in the sitemap), query parameters otherwise - and the
 * filters, always query parameters: the period (presets free, a custom range for members), the country, first tries
 * only and unboxed only (members).
 *
 * The one reader of the request for the page (RecordsController) and for the rows a tap reveals (LadderRowsController):
 * a members' filter asked by anybody else is dropped here and named in $lockedAsked, so neither can be had by URL.
 */
final readonly class RecordsFilter
{
    public const array TYPES = ['solo', 'pairs', 'groups'];

    /** The boards with a path of their own - route ladder_{type}_{pieces}_pieces[_country] */
    public const array PRESETS = [
        'solo' => [500, 1000, 300, 2000],
        'pairs' => [500, 1000],
        'groups' => [500, 1000],
    ];

    /** The piece-count chips, most results first (production 2026-12: 500 ≫ 300 > 1000 > 200 …) */
    public const array PIECES_CHIPS = [500, 1000, 300, 200, 1500, 2000];

    public const int DEFAULT_PIECES = 500;

    // A custom range cannot start before the first results were logged
    private const string EARLIEST_DAY = '2000-01-01';

    /**
     * @param list<string> $lockedAsked the members' filters a non-member asked for (dropped): country, first_try, unboxed, custom
     */
    public function __construct(
        public string $type,
        public int $piecesCount,
        public RecordsPeriod $period,
        public null|DateTimeImmutable $customFrom,
        public null|DateTimeImmutable $customTo,
        public null|CountryCode $country,
        public bool $firstTryOnly,
        public bool $unboxedOnly,
        public array $lockedAsked = [],
    ) {
    }

    /**
     * The type, piece count and country come from the path on a preset board, from the query on /records
     */
    public static function fromRequest(
        Request $request,
        bool $isMember,
        null|string $pathType = null,
        null|int $pathPieces = null,
        null|CountryCode $pathCountry = null,
    ): self {
        // Every value is read leniently: a hand-edited or empty query value (the "Other" count submitted empty) is the
        // default, never a 400 (InputBag::getInt()/getString()/getBoolean() throw on what they cannot convert)
        $query = $request->query->all();
        $text = static fn (string $key): string => is_string($query[$key] ?? null) ? trim($query[$key]) : '';
        $flag = static fn (string $key): bool => filter_var($text($key), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;

        $type = $pathType ?? ($text('type') !== '' ? $text('type') : 'solo');
        $type = in_array($type, self::TYPES, true) ? $type : 'solo';

        $pieces = $pathPieces ?? filter_var($text('pieces'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100_000]]);
        $pieces = is_int($pieces) ? $pieces : self::DEFAULT_PIECES;

        $period = RecordsPeriod::tryFrom($text('period')) ?? RecordsPeriod::AllTime;
        $locked = [];

        $customFrom = null;
        $customTo = null;

        if ($period === RecordsPeriod::Custom) {
            $customFrom = self::day($text('from'));
            $customTo = self::day($text('to'));

            if ($customFrom !== null && $customTo !== null && $customTo < $customFrom) {
                [$customFrom, $customTo] = [$customTo, $customFrom];
            }

            if ($customFrom === null && $customTo === null) {
                $period = RecordsPeriod::AllTime;
            } elseif ($isMember === false) {
                $locked[] = 'custom';
                $period = RecordsPeriod::AllTime;
                $customFrom = null;
                $customTo = null;
            }
        }

        // The country of a preset board's path stays public (those pages were always open); as a filter it is the members'
        $country = $pathCountry;
        $queryCountry = $text('country');

        if ($country === null && $queryCountry !== '') {
            $country = CountryCode::fromCode(strtolower($queryCountry));

            if ($country !== null && $isMember === false) {
                $locked[] = 'country';
                $country = null;
            }
        }

        $firstTry = $flag('first_try');
        $unboxed = $flag('unboxed');

        if ($isMember === false) {
            if ($firstTry) {
                $locked[] = 'first_try';
            }

            if ($unboxed) {
                $locked[] = 'unboxed';
            }

            $firstTry = false;
            $unboxed = false;
        }

        return new self($type, $pieces, $period, $customFrom, $customTo, $country, $firstTry, $unboxed, $locked);
    }

    /**
     * The board's filter from filterParams() a page already cleared (LadderTable's prop) - read like the page reads them
     *
     * @param array<string, string> $params
     */
    public static function boardFilterOfParams(array $params, DateTimeImmutable $now): TimesBoardFilter
    {
        return self::fromRequest(new Request($params), isMember: true)->boardFilter($now);
    }

    /**
     * What the board's statement narrows by - the custom range's end day included
     */
    public function boardFilter(DateTimeImmutable $now): TimesBoardFilter
    {
        $range = $this->period->presetRange($now);

        if ($this->period === RecordsPeriod::Custom) {
            $range = [
                'from' => $this->customFrom,
                'to' => $this->customTo?->modify('+1 day'),
            ];
        }

        return new TimesBoardFilter(
            from: $range['from'] ?? null,
            to: $range['to'] ?? null,
            firstTryOnly: $this->firstTryOnly,
            unboxedOnly: $this->unboxedOnly,
        );
    }

    /**
     * The filters as query parameters (type and pieces are the path's on a preset board) - also what the board's reveal
     * forms carry to LadderRowsController
     *
     * @return array<string, string>
     */
    public function filterParams(bool $withCountry = true): array
    {
        $params = [];

        if ($this->period !== RecordsPeriod::AllTime) {
            $params['period'] = $this->period->value;
        }

        if ($this->period === RecordsPeriod::Custom) {
            if ($this->customFrom !== null) {
                $params['from'] = $this->customFrom->format('Y-m-d');
            }

            if ($this->customTo !== null) {
                $params['to'] = $this->customTo->format('Y-m-d');
            }
        }

        if ($withCountry && $this->country !== null) {
            $params['country'] = $this->country->name;
        }

        if ($this->firstTryOnly) {
            $params['first_try'] = '1';
        }

        if ($this->unboxedOnly) {
            $params['unboxed'] = '1';
        }

        return $params;
    }

    public function hasFilters(): bool
    {
        return $this->filterParams(withCountry: false) !== [];
    }

    public function presetRoute(): null|string
    {
        if (!in_array($this->piecesCount, self::PRESETS[$this->type] ?? [], true)) {
            return null;
        }

        return 'ladder_' . $this->type . '_' . $this->piecesCount . '_pieces' . ($this->country !== null ? '_country' : '');
    }

    /**
     * The page as a route and its parameters: a preset board's own path with the filters as its query, else /records
     *
     * @return array{route: string, params: array<string, string|int>}
     */
    public function link(): array
    {
        $preset = $this->presetRoute();

        if ($preset !== null) {
            return [
                'route' => $preset,
                'params' => ($this->country !== null ? ['countryCode' => $this->country->name] : []) + $this->filterParams(withCountry: false),
            ];
        }

        return [
            'route' => 'records',
            'params' => ['type' => $this->type, 'pieces' => $this->piecesCount] + $this->filterParams(),
        ];
    }

    /**
     * The canonical page: the preset board without filters where there is one, else /records with type and pieces only
     *
     * @return array{route: string, params: array<string, string|int>}
     */
    public function canonical(): array
    {
        return $this->with(period: RecordsPeriod::AllTime, firstTryOnly: false, unboxedOnly: false)->link();
    }

    /**
     * Indexed: a preset board as its own path, nothing else - every other combination is noindex, follow
     */
    public function isIndexable(): bool
    {
        return $this->presetRoute() !== null && $this->hasFilters() === false;
    }

    public function with(
        null|string $type = null,
        null|int $piecesCount = null,
        null|RecordsPeriod $period = null,
        null|bool $firstTryOnly = null,
        null|bool $unboxedOnly = null,
    ): self {
        $period ??= $this->period;

        return new self(
            type: $type ?? $this->type,
            piecesCount: $piecesCount ?? $this->piecesCount,
            period: $period,
            customFrom: $period === RecordsPeriod::Custom ? $this->customFrom : null,
            customTo: $period === RecordsPeriod::Custom ? $this->customTo : null,
            country: $this->country,
            firstTryOnly: $firstTryOnly ?? $this->firstTryOnly,
            unboxedOnly: $unboxedOnly ?? $this->unboxedOnly,
        );
    }

    // Twig cannot pass named arguments to a method - one per change
    public function withType(string $type): self
    {
        return $this->with(type: $type);
    }

    public function withPieces(int $piecesCount): self
    {
        return $this->with(piecesCount: $piecesCount);
    }

    public function withPeriod(RecordsPeriod $period): self
    {
        return $this->with(period: $period);
    }

    public function withFirstTryOnly(bool $firstTryOnly): self
    {
        return $this->with(firstTryOnly: $firstTryOnly);
    }

    public function withUnboxedOnly(bool $unboxedOnly): self
    {
        return $this->with(unboxedOnly: $unboxedOnly);
    }

    public function withoutCountry(): self
    {
        return new self($this->type, $this->piecesCount, $this->period, $this->customFrom, $this->customTo, null, $this->firstTryOnly, $this->unboxedOnly);
    }

    private static function day(string $value): null|DateTimeImmutable
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if ($day === false || $day->format('Y-m-d') !== $value || $value < self::EARLIEST_DAY) {
            return null;
        }

        return $day;
    }
}

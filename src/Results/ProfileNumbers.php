<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The numbers of a player's profile, counted from their results as the results page lists them (Query\GetProfileNumbers)
 */
readonly final class ProfileNumbers
{
    /** A size has a line from this many timed solo solves */
    public const int TIMES_FROM = 3;

    /** "Usually" needs more than ProfileCardFacts::MEDIAN_NEEDS_MORE_THAN, like the profile's link preview */
    private const int SIZES_UP_TO = 2;

    /** Whose usual time others read: the two sizes everybody compares themselves at */
    private const array USUAL_FOR_OTHERS = [500, 1000];

    /**
     * @param list<ProfileSize> $sizes every size of every kind
     * @param int $pairs with how many pairs and teams the results are
     */
    public function __construct(
        public array $sizes,
        public int $pairs = 0,
        public int $teams = 0,
    ) {
    }

    public function ofKind(string $category): int
    {
        return array_sum(array_map(
            static fn (ProfileSize $size): int => $size->category === $category ? $size->results : 0,
            $this->sizes,
        ));
    }

    /**
     * "All 168 results" = Solo + Pair + Team on the results page
     */
    public function all(): int
    {
        return array_sum(array_column($this->sizes, 'results'));
    }

    public function hasTogether(): bool
    {
        return $this->ofKind('solo') < $this->all();
    }

    /**
     * "My times": the two sizes solved alone and timed most often, the smaller one first
     *
     * @return list<ProfileSize>
     */
    public function times(): array
    {
        return self::largest(
            array_filter($this->sizes, static fn (ProfileSize $size): bool => $size->category === 'solo' && $size->timed >= self::TIMES_FROM),
            static fn (ProfileSize $size): int => $size->timed,
        );
    }

    /**
     * What somebody else reads: how long the player usually takes, never how fast they were once
     *
     * @return list<ProfileSize>
     */
    public function usualTimes(): array
    {
        $usual = array_values(array_filter(
            $this->sizes,
            static fn (ProfileSize $size): bool => $size->category === 'solo' && $size->usual !== null && in_array($size->pieces, self::USUAL_FOR_OTHERS, true),
        ));
        usort($usual, static fn (ProfileSize $a, ProfileSize $b): int => $a->pieces <=> $b->pieces);

        return $usual;
    }

    /**
     * "My puzzles", for who has no times of their own: the two sizes solved most often in the way they puzzle most
     *
     * @return list<ProfileSize>
     */
    public function puzzles(): array
    {
        $kinds = ['solo' => $this->ofKind('solo'), 'duo' => $this->ofKind('duo'), 'group' => $this->ofKind('group')];
        $most = array_search(max($kinds), $kinds, true);

        return self::largest(
            array_filter($this->sizes, static fn (ProfileSize $size): bool => $size->category === $most && $size->results >= self::TIMES_FROM),
            static fn (ProfileSize $size): int => $size->results,
        );
    }

    /**
     * @param array<ProfileSize> $sizes
     * @param callable(ProfileSize): int $count
     * @return list<ProfileSize>
     */
    private static function largest(array $sizes, callable $count): array
    {
        usort($sizes, static fn (ProfileSize $a, ProfileSize $b): int => [$count($b), $a->pieces] <=> [$count($a), $b->pieces]);
        $largest = array_slice($sizes, 0, self::SIZES_UP_TO);
        usort($largest, static fn (ProfileSize $a, ProfileSize $b): int => $a->pieces <=> $b->pieces);

        return $largest;
    }
}

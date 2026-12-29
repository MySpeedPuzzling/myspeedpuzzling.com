<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Query\GetPuzzlePictures;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\StoredPicture;

/**
 * What everybody sees on a puzzle's card (GetPuzzleCard, docs/features/puzzle-card.md) - no person in it
 */
readonly final class PuzzleCard
{
    public function __construct(
        public string $puzzleId,
        public string $name,
        /** The language of the name when it is not English */
        public null|string $nameLanguage,
        public int $piecesCount,
        public string $manufacturerName,
        /** Null while the picture is kept hidden: nothing of it is in the answer */
        public null|string $image,
        public null|float $imageRatio,
        /** A competition keeps it: only its organisers get the card, and nothing personal can be saved on it yet */
        public bool $isKeptSecret,
        /** Only the picture is: until it is shown nobody gets a prediction on the puzzle */
        public bool $isPictureSecret,
        public int $solvedTimes,
        /** The times of one person, of a pair where nobody has one alone, of a team where there is no pair either */
        public null|int $fastestSolo,
        /** Null while it only repeats the fastest one, as on the puzzle's page */
        public null|int $medianSolo,
        public null|int $fastestPair,
        public null|int $fastestTeam,
        public null|DifficultyTier $difficulty,
        /** What the marketplace shows this viewer behind the link */
        public int $offersCount,
        /** The puzzle's own one, beside the main picture - null while the puzzle or its picture is hidden, for its organisers too */
        public null|StoredPicture $boxPicture = null,
    ) {
    }

    /**
     * @param array{
     *     puzzle_id: string,
     *     puzzle_name: string,
     *     name_language: null|string,
     *     pieces_count: int,
     *     manufacturer_name: string,
     *     puzzle_image: null|string,
     *     puzzle_image_ratio: null|string,
     *     hide_until: null|string,
     *     picture_is_secret: bool,
     *     solved_times: int,
     *     fastest_time_solo: null|int,
     *     usual_time_solo: null|int,
     *     fastest_time_duo: null|int,
     *     fastest_time_team: null|int,
     *     difficulty_tier: null|int,
     *     offers_count: int,
     *     box_picture: null|string,
     * } $row
     */
    public static function fromDatabaseRow(array $row, DateTimeImmutable $now): self
    {
        return new self(
            puzzleId: $row['puzzle_id'],
            name: $row['puzzle_name'],
            nameLanguage: $row['name_language'],
            piecesCount: $row['pieces_count'],
            manufacturerName: $row['manufacturer_name'],
            image: $row['puzzle_image'],
            imageRatio: $row['puzzle_image_ratio'] !== null ? (float) $row['puzzle_image_ratio'] : null,
            isKeptSecret: $row['hide_until'] !== null && new DateTimeImmutable($row['hide_until']) > $now,
            isPictureSecret: $row['picture_is_secret'],
            solvedTimes: $row['solved_times'],
            fastestSolo: $row['fastest_time_solo'],
            medianSolo: $row['usual_time_solo'],
            fastestPair: $row['fastest_time_duo'],
            fastestTeam: $row['fastest_time_team'],
            difficulty: $row['difficulty_tier'] !== null ? DifficultyTier::tryFrom($row['difficulty_tier']) : null,
            offersCount: $row['offers_count'],
            boxPicture: GetPuzzlePictures::fromJson($row['box_picture']),
        );
    }

    /**
     * Whether the picture of a box it is sold in with others may stand beside its main one (SharedBoxPicture)
     */
    public function mayShowSharedBox(): bool
    {
        return $this->image !== null && $this->boxPicture === null && $this->isKeptSecret === false;
    }

    /**
     * Nobody has solved it, so there is not one number to show
     */
    public function hasNoNumbers(): bool
    {
        return $this->solvedTimes === 0 && ($this->fastestSolo ?? $this->fastestPair ?? $this->fastestTeam) === null;
    }
}

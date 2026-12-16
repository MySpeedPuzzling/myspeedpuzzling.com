<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

/**
 * Everything a result's story card draws (GetResultStoryFacts, docs/features/home-feed/phase-3-reactions-share.md "The
 * story share card") - computed with NO viewer: the owner's own blocks never close up positions on a card others see,
 * and the preview and the downloaded image agree. Only public names: a private pair/team member is left out.
 */
readonly final class ResultStoryFacts
{
    /**
     * @param list<string> $withNames the other registered, public members of a pair/team ("with Petr")
     */
    public function __construct(
        public string $timeId,
        public string $puzzleName,
        public string $brandName,
        public int $piecesCount,
        // null = a relax solve
        public null|int $seconds,
        public bool $firstTry,
        public bool $unboxed,
        // This attempt is the subject's best (solo: the tracker's, pair/team: the exact group's)
        public bool $personalBest,
        // The public solo leaderboard's place of this attempt - only when it is the tracker's best
        public null|int $rank,
        public null|int $total,
        public string $playerName,
        public null|string $playerAvatar,
        public array $withNames,
        public null|string $teamName,
        // The finish photo of this result (the owner shares it themself, D-q10), else the puzzle's box image
        public null|string $photoPath,
        public bool $isPhoto,
        // Their short address without its scheme (ProfileLinkUrl::drawn()) - null for a private player
        public null|string $address = null,
    ) {
    }

    /**
     * What the card shows, as a short hash - the kept file's name (CardCache); a rank that moved is a new card
     */
    public function version(string $locale, int $drawing): string
    {
        return substr(hash('xxh128', json_encode([$drawing, $locale, get_object_vars($this)], JSON_THROW_ON_ERROR)), 0, 16);
    }
}

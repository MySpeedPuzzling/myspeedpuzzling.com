<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use SpeedPuzzling\Web\Value\PuzzledTier;

/**
 * Everything a "Puzzled" share card draws (PuzzledCardRenderer), and nothing else - so its hash is the card's version
 * (PuzzledCards::versionOf()). Built from the owner's recap and profile. The name follows the OWNER's choices, never
 * who looks (a cookieless share download has no viewer): a private profile's card carries `#CODE`, like the result and
 * level share cards - unless the owner opened their public page past the private-profile warning
 * (YearRecap::$publicPageOpen: turned on AND confirmed while private, Jan 2026-12-09), where the page shows their name
 * anyway; turned off, the card is `#CODE` again. The name is in the version hash, so either switch is a new card URL
 * and the old one a 404 (PuzzledCardController rebuilds the facts on every request). No co-puzzler, event or time of
 * anybody else is on a card.
 */
readonly final class PuzzledCardFacts
{
    public const int MAX_COVERS = 9;

    /**
     * The community's card is nobody's: kept under this id (CardCache wants one), its jigsaw cut from it
     */
    public const string COMMUNITY_SUBJECT = '00000000-0000-0000-0000-000000000000';

    /**
     * @param list<null|string> $covers storage paths of the puzzles' pictures in card order; null = a puzzle without a
     *        picture to show (none, or still secret) - drawn as a colour tile
     * @param list<string> $colours `#rrggbb` of the year's colour chips, for the tiles (empty: the brand palette)
     * @param null|RecapPersonalityReason $personalityReason why the personality: the owner's own count of the habit
     *        that won (full tier only; null = no count above 0, the card says the personality's line instead)
     */
    public function __construct(
        public string $playerId,
        public int $year,
        public PuzzledTier $tier,
        public string $name,
        public string $code,
        public null|PuzzledPersonality $personality,
        public int $solves,
        public int $pieces,
        public int $seconds,
        public int $activeDays,
        public array $covers,
        public array $colours,
        public null|int $communityPuzzlers,
        public null|int $communitySolves,
        public null|int $communityPieces,
        public null|RecapPersonalityReason $personalityReason = null,
    ) {
    }

    public static function of(YearRecap $recap, PlayerProfile $owner): self
    {
        // A year without a solve has nothing of its owner to draw: the community's card, the same for everybody
        if ($recap->tier === PuzzledTier::Community) {
            return self::community($recap->year, $recap->community);
        }

        $name = $owner->isPrivateProfile && $recap->publicPageOpen === false
            ? PlayerDisplayName::code($owner->code)
            : PlayerDisplayName::of($owner->playerName, $owner->code);

        $puzzles = $recap->covers;

        return new self(
            playerId: $recap->playerId,
            year: $recap->year,
            tier: $recap->tier,
            name: $name,
            code: PlayerDisplayName::code($owner->code),
            personality: $recap->tier === PuzzledTier::Full ? $recap->personality : null,
            solves: $recap->solves,
            pieces: $recap->pieces,
            seconds: $recap->seconds,
            activeDays: $recap->activeDays,
            covers: array_slice(array_map(static fn (RecapPuzzle $puzzle): null|string => $puzzle->image, $puzzles), 0, self::MAX_COVERS),
            colours: array_map(static fn (RecapColourChip $chip): string => $chip->hex, $recap->colours->chips ?? []),
            communityPuzzlers: $recap->community?->puzzlers,
            communitySolves: $recap->community?->solves,
            communityPieces: $recap->community?->pieces,
            personalityReason: $recap->tier === PuzzledTier::Full && $recap->personality !== null ? $recap->personalityReason : null,
        );
    }

    /**
     * The community's card (Jan 2026-12-19): the snapshot's totals and its podium, no name, no code, no player - the
     * same bytes for a guest and for a player without a solve yet (PuzzledCommunityCardController). The renderer draws
     * `puzzled.card.community_head` where a player's name would stand.
     */
    public static function community(int $year, null|RecapCommunity $community): self
    {
        return new self(
            playerId: self::COMMUNITY_SUBJECT,
            year: $year,
            tier: PuzzledTier::Community,
            name: '',
            code: '',
            personality: null,
            solves: 0,
            pieces: 0,
            seconds: 0,
            activeDays: 0,
            covers: array_slice(array_map(static fn (RecapPodiumPuzzle $podium): null|string => $podium->puzzle->image, $community->podium ?? []), 0, self::MAX_COVERS),
            colours: [],
            communityPuzzlers: $community?->puzzlers,
            communitySolves: $community?->solves,
            communityPieces: $community?->pieces,
        );
    }

    public function isCommunity(): bool
    {
        return $this->playerId === self::COMMUNITY_SUBJECT;
    }

    /**
     * Whether a puzzle picture is drawn (the Story is then a JPEG: a PNG of photos is several MB)
     */
    public function hasCoverPictures(): bool
    {
        foreach ($this->covers as $cover) {
            if ($cover !== null) {
                return true;
            }
        }

        return false;
    }
}

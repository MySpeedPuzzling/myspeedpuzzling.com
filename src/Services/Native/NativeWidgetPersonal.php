<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use DateTimeInterface;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Component\PlayerHeader;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerRatingRanking;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetRecentActivity;
use SpeedPuzzling\Web\Query\GetSecretPuzzles;
use SpeedPuzzling\Web\Results\RecentActivityItem;
use SpeedPuzzling\Web\Security\NativeWidgetUser;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use SpeedPuzzling\Web\Value\LevelTable;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\Puzzler;
use Throwable;

/**
 * The payload of the apps' personal home-screen widgets (docs/features/mobile-apps/widget.md "Personal widget"):
 * the player's own month, level and MSP Rating, and the newest results of the puzzlers they follow - numbers and names,
 * never words (the app translates). Built per request for the token's player (`private, no-store`), only from queries
 * the site's own pages use, read as that player: NativeWidgetUser is an ApiUser, so the blocklist and the private
 * profile allow list are the player's own (HiddenPlayers / PrivateProfileAccess via ApiViewerRelations).
 *
 * - month: solves this month - the Statistics page's month count (months by each result's own finish date; "this month"
 *   = now in the player's time zone)
 *   (GetPlayerSolvedPuzzles::countSolvesPerMonth(): solo + pair/team, never suspicious, never unfinished);
 * - progress: only while XP is shown to the player (XpFeatureGate) and they did not opt out of it;
 * - rating: the 500-piece MSP Rating as the player's own rating card has it, never when they opted out of rankings;
 * - following: GetRecentActivity::ofPlayerFavorites() (never suspicious, blocked players left out); a private player
 *   the viewer may not see, a tracker-less import, a relay leg and a secret puzzle (PuzzleSecrecy, GetSecretPuzzles - the
 *   feed hides only its picture) are left out here rather than masked.
 *
 * - stats: the running month and year and the streak of the "My puzzling" widget, both apps (NativeWidgetStats);
 *
 * Version 1 is native contract like `community_v1.json`: fields are only added.
 */
final readonly class NativeWidgetPersonal
{
    public const int VERSION = 1;
    public const int REFRESH_AFTER_SECONDS = 1800;
    public const int FOLLOWING_LIMIT = 5;
    /** Candidates asked from the feed: a second, larger batch only when the filters left too few of the first */
    private const array FOLLOWING_CANDIDATES = [15, 60];

    public function __construct(
        private GetPlayerProfile $getPlayerProfile,
        private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        private GetPlayerRatingRanking $getPlayerRatingRanking,
        private GetRecentActivity $getRecentActivity,
        private GetSecretPuzzles $getSecretPuzzles,
        private XpFeatureGate $xpFeatureGate,
        private NativeWidgetStats $widgetStats,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(NativeWidgetUser $user): array
    {
        $profile = $this->getPlayerProfile->byUserId($user->account->getUserIdentifier());
        $playerId = $profile->playerId;
        $now = $this->clock->now();
        $thisMonth = $now->setTimezone(self::zone($profile->timezone));
        $perMonth = $this->getPlayerSolvedPuzzles->countSolvesPerMonth($playerId);

        $progress = null;

        if ($profile->experienceSystemOptedOut === false && $this->xpFeatureGate->isVisibleFor($profile)) {
            $atTop = $profile->level >= LevelTable::MAX_LEVEL;
            $progress = [
                'level' => $profile->level,
                'xp' => $profile->xpTotal,
                'xpToNextLevel' => $atTop ? null : max(0, LevelTable::xpForLevel($profile->level + 1) - $profile->xpTotal),
                'levelProgress' => round(LevelTable::progressToNext($profile->xpTotal) ?? 1.0, 3),
            ];
        }

        $rating = null;

        if ($profile->rankingOptedOut === false) {
            $own = $this->getPlayerRatingRanking->allForPlayer($playerId)[PlayerHeader::TIER_PIECES_COUNT] ?? null;

            if ($own !== null) {
                $rating = [
                    'pieces' => PlayerHeader::TIER_PIECES_COUNT,
                    'rating' => (int) round($own['elo_rating'] * 1000),
                    'rank' => $own['rank'],
                    'total' => $own['total'],
                ];
            }
        }

        return [
            'version' => self::VERSION,
            'generatedAt' => $now->format(DateTimeInterface::ATOM),
            'refreshAfterSeconds' => self::REFRESH_AFTER_SECONDS,
            'player' => [
                'name' => PlayerDisplayName::of($profile->playerName, $profile->code),
                'country' => $profile->countryCode?->name,
            ],
            'month' => [
                'month' => $thisMonth->format('Y-m'),
                'solved' => $perMonth[$thisMonth->format('Y-m')] ?? 0,
            ],
            'progress' => $progress,
            'rating' => $rating,
            'following' => $this->following($playerId),
            'stats' => $this->widgetStats->of($profile, $thisMonth, $perMonth),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function following(string $playerId): array
    {
        // The feed's LIMIT runs before the filters - its own (a private player's rows go after the LIMIT, so a full batch
        // can come back short) and the widget's (relay, import, secret puzzle). When they leave fewer than
        // FOLLOWING_LIMIT, ask once more for a larger batch: at most two feed reads, each with one secrecy lookup
        $rows = [];

        foreach (self::FOLLOWING_CANDIDATES as $candidates) {
            $rows = $this->followingRows($this->getRecentActivity->ofPlayerFavorites($candidates, $playerId));

            if (count($rows) === self::FOLLOWING_LIMIT) {
                break;
            }
        }

        return $rows;
    }

    /**
     * @param array<RecentActivityItem> $items
     * @return list<array<string, mixed>>
     */
    private function followingRows(array $items): array
    {
        $rows = [];
        // The feed names a secret puzzle (only its picture is hidden); the widget leaves it out, as Home's feed does
        $secret = $this->getSecretPuzzles->among(array_values(array_map(static fn (RecentActivityItem $item): string => $item->puzzleId, $items)));

        foreach ($items as $item) {
            $row = in_array($item->puzzleId, $secret, true) ? null : self::followingRow($item);

            if ($row !== null) {
                $rows[] = $row;
            }

            if (count($rows) === self::FOLLOWING_LIMIT) {
                break;
            }
        }

        return $rows;
    }

    /**
     * @return null|array<string, mixed>
     */
    private static function followingRow(RecentActivityItem $item): null|array
    {
        if ($item->isRelay() || $item->importedFromEvent) {
            return null;
        }

        if ($item->teamId === null && $item->players === null) {
            if ($item->isPrivate) {
                return null;
            }

            $names = [PlayerDisplayName::of($item->playerName, $item->playerCode)];
            $country = $item->playerCountry?->name;
        } else {
            // A pair or team: its members the viewer may see by name, in the result's order - a hidden or anonymous one
            // is only counted
            $public = array_values(array_filter(
                $item->players ?? [],
                static fn (Puzzler $puzzler): bool => $puzzler->isPrivate === false && $puzzler->playerId !== null && $puzzler->playerCode !== null,
            ));

            if ($public === []) {
                return null;
            }

            $names = array_map(
                static fn (Puzzler $puzzler): string => PlayerDisplayName::of($puzzler->playerName, (string) $puzzler->playerCode),
                $public,
            );
            $country = null;
        }

        return [
            'players' => $names,
            'groupSize' => $item->players === null ? 1 : count($item->players),
            'country' => $country,
            'puzzle' => $item->puzzleName,
            'brand' => $item->manufacturerName,
            'pieces' => $item->piecesCount,
            'seconds' => $item->isUnfinished() ? null : $item->time,
            'piecesPlaced' => $item->isUnfinished() ? $item->piecesPlaced : null,
            'firstTry' => $item->firstAttempt,
            'at' => $item->trackedAt->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * The player's own time zone, UTC while not known - whose "this month" the widget and its tap mean
     */
    public static function zone(null|string $timezone): DateTimeZone
    {
        if ($timezone !== null) {
            try {
                return new DateTimeZone($timezone);
            } catch (Throwable) {
                // an unknown zone: UTC below
            }
        }

        return new DateTimeZone('UTC');
    }
}

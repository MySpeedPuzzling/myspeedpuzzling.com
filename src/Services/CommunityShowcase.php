<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeInterface;
use SpeedPuzzling\Web\Query\GetCommunityPulse;
use SpeedPuzzling\Web\Query\GetShowcaseCovers;
use SpeedPuzzling\Web\Results\CommunityPulseSolve;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * What a first screen shows of the community (docs/features/mobile-apps/guest-home.md - the apps' guest Home and the
 * web homepage, docs/features/homepage.md): the drifting wall's covers and "Today in the community". One snapshot for everybody - nothing in
 * it depends on a viewer (GetCommunityPulse names public players nobody blocked, the covers name nobody).
 *
 * Its own cache pool (`community_showcase_cache`), never the home-screen widget's entry: the widget's JSON is a pinned
 * native contract (its ETag is a hash of it) and carries no covers. Plain arrays, so a deploy that changes a result
 * class never meets an old serialized object.
 */
final readonly class CommunityShowcase
{
    public const int CACHE_SECONDS = 600;
    // Rows of COVERS_PER_ROW on the wall: the apps' guest Home shows WALL_ROWS, the homepage WALL_ROWS_WEB, every cover
    // once while there are WALL_COVERS of them; fewer covers repeat, fewer than WALL_MINIMUM leave the wall out (a young
    // catalogue, dev)
    public const int WALL_COVERS = 30;
    public const int WALL_MINIMUM = 8;
    public const int WALL_ROWS = 4;
    public const int WALL_ROWS_WEB = 5;
    public const int COVERS_PER_ROW = 6;
    private const string TODAY_CACHE_KEY = 'community_showcase_today_v2';
    // v2 keeps the covers themselves (v1 kept four rows): an old v1 entry is never read, it just expires
    private const string WALL_CACHE_KEY = 'community_showcase_wall_v2';

    public function __construct(
        private GetCommunityPulse $getCommunityPulse,
        private GetShowcaseCovers $getShowcaseCovers,
        #[Autowire(service: 'community_showcase_cache')]
        private CacheInterface $cache,
    ) {
    }

    /**
     * The last 24 hours: how many puzzles were finished by how many puzzlers, and the latest solves
     *
     * @return array{solved: int, puzzlers: int, latest: list<array{puzzleId: string, puzzle: string, image: null|string, pieces: int, brand: null|string, player: string, seconds: null|int, at: string}>}
     */
    public function today(): array
    {
        /** @var array{solved: int, puzzlers: int, latest: list<array{puzzleId: string, puzzle: string, image: null|string, pieces: int, brand: null|string, player: string, seconds: null|int, at: string}>} */
        return $this->cache->get(self::TODAY_CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::CACHE_SECONDS);
            $pulse = $this->getCommunityPulse->lastDay();

            return [
                'solved' => $pulse->solved,
                'puzzlers' => $pulse->puzzlers,
                'latest' => array_map(static fn (CommunityPulseSolve $solve): array => [
                    'puzzleId' => $solve->puzzleId,
                    'puzzle' => $solve->puzzleName,
                    'image' => $solve->puzzleImage,
                    'pieces' => $solve->pieces,
                    'brand' => $solve->brandName,
                    'player' => $solve->playerName,
                    'seconds' => $solve->seconds,
                    'at' => $solve->trackedAt->format(DateTimeInterface::ATOM),
                ], $pulse->latest),
            ];
        });
    }

    /**
     * The wall: `$rows` rows of six cover paths (empty when the catalogue has too few landscape covers) - WALL_ROWS for
     * the apps' guest Home, WALL_ROWS_WEB for the homepage. Ten minutes like the rest: a cover held back or a puzzle
     * made secret leaves the wall soon. The cache keeps the covers, the rows are cut on every read.
     *
     * @return list<list<string>>
     */
    public function wall(int $rows = self::WALL_ROWS): array
    {
        /** @var list<string> $covers */
        $covers = $this->cache->get(self::WALL_CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::CACHE_SECONDS);

            return $this->getShowcaseCovers->mostSolved(self::WALL_COVERS);
        });

        return self::rows($covers, $rows);
    }

    /**
     * @param list<string> $covers
     * @return list<list<string>>
     */
    public static function rows(array $covers, int $rows = self::WALL_ROWS): array
    {
        $count = count($covers);

        if ($count < self::WALL_MINIMUM) {
            return [];
        }

        $wall = [];

        for ($row = 0; $row < $rows; $row++) {
            $tiles = [];

            for ($tile = 0; $tile < self::COVERS_PER_ROW; $tile++) {
                $tiles[] = $covers[($row * self::COVERS_PER_ROW + $tile) % $count];
            }

            $wall[] = $tiles;
        }

        return $wall;
    }
}

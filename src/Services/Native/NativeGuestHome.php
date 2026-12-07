<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use DateTimeInterface;
use SpeedPuzzling\Web\Query\GetCommunityPulse;
use SpeedPuzzling\Web\Query\GetGuestHomeShowcase;
use SpeedPuzzling\Web\Results\CommunityPulseSolve;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * What the apps' guest Home shows besides its texts (docs/features/mobile-apps/guest-home.md): the puzzle wall's covers,
 * the catalogue count and "Today in the community". Like the home-screen widget, one snapshot for everybody - the page
 * is only for guests, and nothing in it depends on a viewer (GetCommunityPulse names public players nobody blocked).
 *
 * Its own cache entries in the widget's pool, never the widget's: the widget's JSON is a pinned contract (its ETag is a
 * hash of it), and the Home needs the covers the widget does not carry. Plain arrays, so a deploy that changes a
 * result class never meets an old serialized object.
 */
final readonly class NativeGuestHome
{
    public const int COMMUNITY_CACHE_SECONDS = 600;
    // Like the community: a cover held back or a puzzle made secret leaves the wall within 10 minutes
    public const int SHOWCASE_CACHE_SECONDS = 600;
    // Like HomepageStatistics: a minute
    public const int CATALOGUE_CACHE_SECONDS = 60;
    // 4 rows of 6 on the wall; fewer covers repeat, fewer than WALL_MINIMUM leave the wall out (a young catalogue, dev)
    public const int WALL_COVERS = 24;
    public const int WALL_MINIMUM = 8;
    private const string COMMUNITY_CACHE_KEY = 'native_guest_home_community_v1';
    private const string SHOWCASE_CACHE_KEY = 'native_guest_home_wall_v1';
    private const string CATALOGUE_CACHE_KEY = 'native_guest_home_catalogue_v1';

    public function __construct(
        private GetCommunityPulse $getCommunityPulse,
        private GetGuestHomeShowcase $getGuestHomeShowcase,
        #[Autowire(service: 'native_widget_cache')]
        private CacheInterface $cache,
    ) {
    }

    /**
     * The last 24 hours: how many puzzles were finished by how many puzzlers, and the latest solves
     *
     * @return array{solved: int, puzzlers: int, latest: list<array{puzzleId: string, puzzle: string, image: null|string, pieces: int, player: string, seconds: null|int, at: string}>}
     */
    public function community(): array
    {
        /** @var array{solved: int, puzzlers: int, latest: list<array{puzzleId: string, puzzle: string, image: null|string, pieces: int, player: string, seconds: null|int, at: string}>} */
        return $this->cache->get(self::COMMUNITY_CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::COMMUNITY_CACHE_SECONDS);
            $pulse = $this->getCommunityPulse->lastDay();

            return [
                'solved' => $pulse->solved,
                'puzzlers' => $pulse->puzzlers,
                'latest' => array_map(static fn (CommunityPulseSolve $solve): array => [
                    'puzzleId' => $solve->puzzleId,
                    'puzzle' => $solve->puzzleName,
                    'image' => $solve->puzzleImage,
                    'pieces' => $solve->pieces,
                    'player' => $solve->playerName,
                    'seconds' => $solve->seconds,
                    'at' => $solve->trackedAt->format(DateTimeInterface::ATOM),
                ], $pulse->latest),
            ];
        });
    }

    /**
     * The wall: four rows of six cover paths (empty when the catalogue has too few landscape covers)
     *
     * @return list<list<string>>
     */
    public function wall(): array
    {
        /** @var list<list<string>> */
        return $this->cache->get(self::SHOWCASE_CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::SHOWCASE_CACHE_SECONDS);

            return self::rows($this->getGuestHomeShowcase->wallCovers(self::WALL_COVERS));
        });
    }

    /**
     * How many puzzles the catalogue holds (the numbers pill)
     */
    public function cataloguePuzzles(): int
    {
        /** @var int */
        return $this->cache->get(self::CATALOGUE_CACHE_KEY, function (ItemInterface $item): int {
            $item->expiresAfter(self::CATALOGUE_CACHE_SECONDS);

            return $this->getGuestHomeShowcase->cataloguePuzzles();
        });
    }

    /**
     * @param list<string> $covers
     * @return list<list<string>>
     */
    public static function rows(array $covers): array
    {
        $count = count($covers);

        if ($count < self::WALL_MINIMUM) {
            return [];
        }

        $perRow = intdiv(self::WALL_COVERS, 4);
        $rows = [];

        for ($row = 0; $row < 4; $row++) {
            $tiles = [];

            for ($tile = 0; $tile < $perRow; $tile++) {
                $tiles[] = $covers[($row * $perRow + $tile) % $count];
            }

            $rows[] = $tiles;
        }

        return $rows;
    }
}

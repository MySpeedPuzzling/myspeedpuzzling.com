<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Native;

use DateTimeInterface;
use SpeedPuzzling\Web\Query\GetCommunityPulse;
use SpeedPuzzling\Web\Results\CommunityPulseSolve;
use SpeedPuzzling\Web\Services\HomepageStatistics;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The payload of the apps' home-screen widget (docs/features/mobile-apps/widget.md): numbers and names, never words -
 * the apps translate. One snapshot for everybody, built every CACHE_SECONDS at most, whoever asks: nothing in it
 * depends on a viewer (GetCommunityPulse), so a signed-in request cannot leave its own view behind for others.
 *
 * Version 1 is part of the native contract (V1-PLAN.md §5.3): fields are only ever added, never renamed, retyped or
 * given a new meaning - a breaking change is a new `community_v2.json`.
 */
final readonly class NativeWidgetCommunity
{
    public const int VERSION = 1;
    public const int CACHE_SECONDS = 600;
    // How long the apps wait before asking again - the server's lever to slow every installed widget down without a
    // release (the apps keep it between 15 minutes and 6 hours)
    public const int REFRESH_AFTER_SECONDS = 1800;
    private const string CACHE_KEY = 'native_widget_community_v1';

    public function __construct(
        private GetCommunityPulse $getCommunityPulse,
        private HomepageStatistics $homepageStatistics,
        #[Autowire(service: 'native_widget_cache')]
        private CacheInterface $cache,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        /** @var array<string, mixed> */
        return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::CACHE_SECONDS);

            return $this->build();
        });
    }

    /**
     * The payload's ETag: a hash of everything but `generatedAt`, so a widget asking again after the next snapshot gets
     * 304 as long as the numbers and names are the same
     *
     * @param array<string, mixed> $payload
     */
    public static function etag(array $payload): string
    {
        unset($payload['generatedAt']);

        return hash('xxh128', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function build(): array
    {
        $pulse = $this->getCommunityPulse->lastDay();
        $allTime = $this->homepageStatistics->all();

        return [
            'version' => self::VERSION,
            'generatedAt' => $pulse->computedAt->format(DateTimeInterface::ATOM),
            'refreshAfterSeconds' => self::REFRESH_AFTER_SECONDS,
            'last24h' => [
                'solved' => $pulse->solved,
                'puzzlers' => $pulse->puzzlers,
                'pieces' => $pulse->pieces,
            ],
            'fastest' => $pulse->fastest === null ? null : self::solve($pulse->fastest),
            'latest' => array_map(self::solve(...), $pulse->latest),
            // Since 2026-12-02 (still version 1 - added, nothing changed): the highlight when `fastest` is null
            'mostSolved' => $pulse->mostSolved === null ? null : [
                'puzzle' => $pulse->mostSolved->puzzleName,
                'brand' => $pulse->mostSolved->brandName,
                'pieces' => $pulse->mostSolved->pieces,
                'solves' => $pulse->mostSolved->solves,
            ],
            'allTime' => [
                'solved' => $allTime['puzzles'],
                'puzzlers' => $allTime['players'],
                'pieces' => $allTime['pieces'],
                'hours' => $allTime['hours'],
            ],
        ];
    }

    /**
     * @return array{seconds: null|int, pieces: int, puzzle: string, brand: null|string, player: string, country: null|string, at: string}
     */
    private static function solve(CommunityPulseSolve $solve): array
    {
        return [
            'seconds' => $solve->seconds,
            'pieces' => $solve->pieces,
            'puzzle' => $solve->puzzleName,
            'brand' => $solve->brandName,
            'player' => $solve->playerName,
            'country' => $solve->playerCountry,
            'at' => $solve->trackedAt->format(DateTimeInterface::ATOM),
        ];
    }
}

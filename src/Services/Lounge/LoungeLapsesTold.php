<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Which lapses of a lounge's cameras its pages were already told of (LoungeLapses) - one entry of the shared cache per
 * lounge. Lost, or written by two at once: one signal more, never one less.
 */
final readonly class LoungeLapsesTold
{
    public const string KEY_PREFIX = 'online_lounge_lapses.';
    // Longer than a lounge is open
    public const int REMEMBERED_SECONDS = 2 * 86_400;

    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    /**
     * @param list<string> $lapses
     * @return list<string> those nobody was told of
     */
    public function untold(string $scope, array $lapses): array
    {
        return $lapses === [] ? [] : array_values(array_diff($lapses, $this->told($scope)));
    }

    /**
     * @param list<string> $lapses
     */
    public function remember(string $scope, array $lapses): void
    {
        $told = array_values(array_unique([...$this->told($scope), ...$lapses]));
        $this->cache->delete(self::key($scope));
        $this->cache->get(self::key($scope), static function (ItemInterface $item) use ($told): array {
            $item->expiresAfter(self::REMEMBERED_SECONDS);

            return $told;
        });
    }

    /**
     * Not told after all (what was remembered before the work that failed): the next read tries again
     *
     * @param list<string> $lapses
     */
    public function forget(string $scope, array $lapses): void
    {
        $told = array_values(array_diff($this->told($scope), $lapses));
        $this->cache->delete(self::key($scope));

        if ($told !== []) {
            $this->cache->get(self::key($scope), static function (ItemInterface $item) use ($told): array {
                $item->expiresAfter(self::REMEMBERED_SECONDS);

                return $told;
            });
        }
    }

    /**
     * @return list<string>
     */
    private function told(string $scope): array
    {
        /** @var list<string> $told */
        $told = $this->cache->get(self::key($scope), static function (ItemInterface $item, bool &$save): array {
            $save = false;

            return [];
        });

        return $told;
    }

    // A cache key may not hold `:`
    private static function key(string $scope): string
    {
        return self::KEY_PREFIX . str_replace(':', '.', strtolower($scope));
    }
}

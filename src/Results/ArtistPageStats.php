<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * An artist's public page (docs/features/artists/README.md "P4"): the header and the counts of the puzzles it lists.
 * A puzzle kept secret (PuzzleArtists::sqlHidden()) is never listed nor counted. Names are public at once, so a thin
 * page stays out of search engines and the sitemap until MIN_INDEXABLE_PUZZLES puzzles carry the name.
 */
readonly final class ArtistPageStats
{
    /**
     * Thin-page guardrail, like BrandHubStats::MIN_INDEXABLE_PUZZLES: below it the page is noindex, follow and not in
     * the artists sitemap - a misspelled name nobody has merged yet, an artist added a minute ago.
     */
    public const int MIN_INDEXABLE_PUZZLES = 3;

    /**
     * @param list<array{url: string, label: string}> $links Only http(s) addresses, at most Artist::MAX_LINKS
     */
    public function __construct(
        public string $artistId,
        public string $name,
        public string $slug,
        public null|string $photo,
        public null|string $bio,
        public null|CountryCode $country,
        public array $links,
        public int $puzzlesCount,
        public int $solvesCount,
        public int $brandsCount,
        public DateTimeImmutable $updatedAt,
        /** @var list<string> "Also known as" (docs/features/artists/other-names.md) */
        public array $otherNames = [],
    ) {
    }

    public function isIndexable(): bool
    {
        return self::isIndexableArtist($this->puzzlesCount);
    }

    /**
     * The one rule for artist pages - the sitemap applies it too.
     */
    public static function isIndexableArtist(int $puzzlesCount): bool
    {
        return $puzzlesCount >= self::MIN_INDEXABLE_PUZZLES;
    }

    /**
     * The links a page may show: absolute http(s) addresses with a host, nothing else (a `javascript:` or `data:`
     * value never becomes a link), each once, at most Artist::MAX_LINKS - the label is the host without "www.".
     *
     * @return list<array{url: string, label: string}>
     */
    public static function safeLinks(mixed $links): array
    {
        $decoded = is_string($links) ? json_decode($links, true) : $links;

        if (is_array($decoded) === false) {
            return [];
        }

        $safe = [];

        foreach ($decoded as $link) {
            if (is_string($link) === false) {
                continue;
            }

            $link = trim($link);

            if (preg_match('~^https?://~i', $link) !== 1 || preg_match('~[\s<>"\'`\\\\]~', $link) === 1) {
                continue;
            }

            $host = parse_url($link, PHP_URL_HOST);

            if (is_string($host) === false || $host === '' || isset($safe[$link])) {
                continue;
            }

            $safe[$link] = ['url' => $link, 'label' => (string) preg_replace('/^www\./', '', strtolower($host))];

            if (count($safe) >= Artist::MAX_LINKS) {
                break;
            }
        }

        return array_values($safe);
    }
}

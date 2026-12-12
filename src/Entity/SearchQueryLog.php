<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\Platform;
use SpeedPuzzling\Web\Value\SearchSurface;

/**
 * One text typed into the site search or the puzzle search (docs/features/search-query-log.md) - so a later "search by
 * meaning" can learn what people look for and do not find. Deliberately anonymous: never a player, session, IP or user
 * agent - only whether somebody was signed in. Kept 90 days (myspeedpuzzling:prune-search-query-log).
 */
#[Entity]
#[Index(columns: ['searched_at'])]
class SearchQueryLog
{
    public const int MAX_QUERY_LENGTH = 200;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $searchedAt,
        /** As the search normalised it, trimmed, at most MAX_QUERY_LENGTH characters */
        #[Immutable]
        #[Column(type: Types::TEXT)]
        public string $query,
        #[Immutable]
        #[Column(type: Types::STRING, length: 8)]
        public string $locale,
        #[Immutable]
        #[Column(type: Types::STRING, length: 32, enumType: SearchSurface::class)]
        public SearchSurface $surface,
        /** How many results the answer reported (site search: every group's total; puzzle search: matching puzzles) */
        #[Immutable]
        #[Column(type: Types::INTEGER, nullable: true)]
        public null|int $resultCount,
        #[Immutable]
        #[Column(type: Types::BOOLEAN)]
        public bool $signedIn,
        #[Immutable]
        #[Column(type: Types::STRING, length: 16, enumType: Platform::class)]
        public Platform $platform,
    ) {
    }
}

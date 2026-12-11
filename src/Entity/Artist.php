<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * The artist or designer of a puzzle's picture (docs/features/artists/README.md) - a catalogue entity like a brand.
 * A puzzle has 0..5 of them in order (PuzzleArtist, changed only through Puzzle::changeArtists()). A typed name
 * becomes an artist only through ArtistResolver: `nameKey` is the folded name (SearchText::fold()) and unique, so
 * "Jan van Haasteren" and "jan  van haasteren" are one artist. Public as soon as it exists (Jan, 2026-12-01).
 *
 * The profile columns (photo, bio, country, links) are edited by the page's maintainers (ArtistMaintainer, approved
 * claims - P6), admins and moderators through editProfile().
 */
#[Entity]
class Artist
{
    public const int MAX_NAME_LENGTH = 120;
    public const int MAX_BIO_LENGTH = 2000;
    public const int MAX_LINKS = 5;
    public const int MAX_OTHER_NAMES = 20;

    /**
     * Other names of the same person - aliases, pen names, other spellings ("Tom Shifter Wood" of Tom Wood,
     * docs/features/artists/other-names.md). Cleaned (ArtistName::clean()), none folding equal to the main name or to
     * each other - change them with changeOtherNames()
     *
     * @var list<string>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, options: ['default' => '[]'])]
    public array $otherNames = [];

    // The other names' folded keys, one per line wrapped in "\n" ("\nkey\nkey2\n", '' for none) - "contains" and
    // "is exactly" in SQL (ArtistNames::sqlMatches(), ArtistRepository::findByAnyNameKey()), like puzzle.search_names
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT, options: ['default' => ''])]
    public string $otherNameKeys = '';

    /**
     * Up to MAX_LINKS web addresses (website, Instagram, shop…) - filled from P6 on
     *
     * @var list<string>
     */
    #[Column(type: Types::JSONB, options: ['default' => '[]'])]
    public array $links = [];

    #[Column(nullable: true)]
    public null|string $photo = null;

    #[Column(type: Types::TEXT, nullable: true)]
    public null|string $bio = null;

    // A CountryCode case name (lower-case ISO 3166-1 alpha-2), like Organization::$countryCode
    #[Column(length: 2, nullable: true)]
    public null|string $countryCode = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        // Cleaned (ArtistResolver::cleanName()) - change it with rename()
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::MAX_NAME_LENGTH)]
        public string $name,
        // SearchText::fold() of the name - one artist per key
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(unique: true)]
        public string $nameKey,
        // Never re-used: a renamed or merged artist's old slug stays taken as an ArtistSlugRedirect
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(unique: true)]
        public string $slug,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $updatedAt,
        // Who typed the name first - null when added by the application, or once that player is gone
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(onDelete: 'SET NULL')]
        public null|Player $addedByPlayer = null,
    ) {
    }

    /**
     * A moderator corrects the name (RenameArtistHandler) - the key and the slug follow, the old slug redirects.
     */
    public function rename(string $name, string $nameKey, string $slug, DateTimeImmutable $now): void
    {
        $this->name = $name;
        $this->nameKey = $nameKey;
        $this->slug = $slug;
        $this->updatedAt = $now;
    }

    /**
     * A moderator sets the other names (ChangeArtistOtherNamesHandler, a merge, a rename to one of them) - cleaned and
     * deduplicated here, none another artist has (checked by the caller under ArtistName::LOCK_KEY).
     *
     * @param list<string> $otherNames
     */
    public function changeOtherNames(array $otherNames, DateTimeImmutable $now): void
    {
        $this->otherNames = ArtistName::cleanOthers($otherNames, $this->name);
        $this->otherNameKeys = ArtistName::keysLine($this->otherNames);
        $this->updatedAt = $now;
    }

    /**
     * Every folded key of the artist - the main name first.
     *
     * @return list<string>
     */
    public function allNameKeys(): array
    {
        return array_values(array_unique([$this->nameKey, ...array_map(ArtistName::key(...), $this->otherNames)]));
    }

    /**
     * The page's own details, edited by its maintainers, admins and moderators (EditArtistProfileHandler, P6) - the
     * values come checked: the bio trimmed and ≤ MAX_BIO_LENGTH, the links safe ones only (ArtistPageStats::safeLinks()).
     * `updatedAt` moves - it is the page's lastmod in the sitemap.
     *
     * @param list<string> $links
     */
    public function editProfile(null|string $photo, null|string $bio, null|string $countryCode, array $links, DateTimeImmutable $now): void
    {
        $this->photo = $photo;
        $this->bio = $bio;
        $this->countryCode = $countryCode;
        $this->links = $links;
        $this->updatedAt = $now;
    }
}

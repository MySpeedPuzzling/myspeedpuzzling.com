<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\OneToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * An organisation's online venue (docs/features/online-competitions/venue.md §3): one lasting, short address
 * `/play/{slug}` and a passcode its organisers see and change. Who knows the passcode checks in to the organisation's
 * online event of the moment (CheckInToVenue) and gets their own personal link. Nothing exists - and nothing is shown
 * anywhere - until an organiser sets it up (SetUpOnlineVenue); it starts closed.
 *
 * - `slug`: 3-20 characters, lower-case letters, digits and single dashes (cleanSlug()); unique across venues.
 * - `passcode`: compared without case and spaces (passcodeMatches()) - typed from a puzzle box or a slide. A change
 *   works at once: the old one opens nothing from the next request on.
 * - `isOpen`: closed, a right passcode opens nothing either - and the page says the same as for a wrong one.
 *
 * Changed only through changeSlug(), changePasscode(), open() and close().
 */
#[Entity]
class OnlineVenue
{
    public const int SLUG_MIN_LENGTH = 3;
    public const int SLUG_MAX_LENGTH = 20;
    public const int PASSCODE_MIN_LENGTH = 4;
    public const int PASSCODE_MAX_LENGTH = 40;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $isOpen = false;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[OneToOne]
        #[JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
        public Organization $organization,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::SLUG_MAX_LENGTH, unique: true)]
        public string $slug,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::PASSCODE_MAX_LENGTH)]
        public string $passcode,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $passcodeChangedAt,
    ) {
    }

    public function changeSlug(string $slug): void
    {
        $this->slug = $slug;
    }

    public function changePasscode(string $passcode, DateTimeImmutable $at): void
    {
        if ($passcode !== $this->passcode) {
            $this->passcode = $passcode;
            $this->passcodeChangedAt = $at;
        }
    }

    public function open(): void
    {
        $this->isOpen = true;
    }

    public function close(): void
    {
        $this->isOpen = false;
    }

    /**
     * The typed passcode opens the venue's door: the same letters, whatever their case and spaces - compared in
     * constant time. Whether the venue is open is the caller's other half of the same answer.
     */
    public function passcodeMatches(null|string $typed): bool
    {
        $typed = self::normalizePasscode($typed ?? '');

        return $typed !== '' && hash_equals(self::normalizePasscode($this->passcode), $typed);
    }

    public static function normalizePasscode(string $passcode): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', $passcode));
    }

    /**
     * A passcode as organisers may save it: trimmed, inner spaces kept, PASSCODE_MIN_LENGTH-PASSCODE_MAX_LENGTH
     * characters without its spaces - null when it cannot be one
     */
    public static function cleanPasscode(string $passcode): null|string
    {
        $passcode = trim((string) preg_replace('/\s+/u', ' ', $passcode));
        $length = mb_strlen(self::normalizePasscode($passcode));

        if ($length < self::PASSCODE_MIN_LENGTH || mb_strlen($passcode) > self::PASSCODE_MAX_LENGTH) {
            return null;
        }

        return $passcode;
    }

    /**
     * An address from a label ("Riverbend Jigsaw Association" → "riverbend-jigsaw"): lower-case ASCII letters and
     * digits, single dashes between words, at most SLUG_MAX_LENGTH characters - whole words only -, no dash at either end - null when fewer
     * than SLUG_MIN_LENGTH characters stay
     */
    public static function cleanSlug(string $label): null|string
    {
        $ascii = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $label);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', is_string($ascii) ? $ascii : mb_strtolower($label)), '-');
        $slug = self::shortenSlug($slug, self::SLUG_MAX_LENGTH);

        return strlen($slug) < self::SLUG_MIN_LENGTH ? null : $slug;
    }

    /**
     * At most $length characters, cut at the end of a word - inside one only when the first word alone is too long
     */
    public static function shortenSlug(string $slug, int $length): string
    {
        if (strlen($slug) <= $length) {
            return $slug;
        }

        $cut = strrpos(substr($slug, 0, $length + 1), '-');

        return rtrim(substr($slug, 0, $cut !== false && $cut >= self::SLUG_MIN_LENGTH ? $cut : $length), '-');
    }

    /**
     * Exactly the shape cleanSlug() makes - what an address typed by an organiser must already be
     */
    public static function isValidSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9](?:[a-z0-9]|-(?=[a-z0-9])){' . (self::SLUG_MIN_LENGTH - 1) . ',' . (self::SLUG_MAX_LENGTH - 1) . '}$/D', $slug) === 1;
    }
}

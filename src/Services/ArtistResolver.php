<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * The one place a typed artist name becomes an artist (docs/features/artists/README.md): the artist whose folded name
 * (ArtistName::key(), `artist.name_key`, unique) is the same, else a new artist with a fresh slug - public at once.
 * An id is that artist. Every write path that takes artists goes through here: PuzzleRecordUpdater (moderator edit,
 * approval queue), AddApprovedPuzzleHandler (internal API), later the change proposals and the add form.
 *
 * Two steps, so a refused save creates nothing: assertResolvable() checks without changing anything, resolve() then
 * finds or creates. A typed other name of an artist ("Tom Shifter Wood") is that artist (findByAnyNameKey()). A whole list is resolved in one call - two names folding the same, or two new artists of the same
 * slug, are known to each other before the flush (the database does not see either yet).
 *
 * Not race-safe across requests: two players typing the same new name in the same second - the unique key refuses
 * the second flush.
 */
readonly final class ArtistResolver
{
    public function __construct(
        private ArtistRepository $artistRepository,
        private GenerateArtistSlug $generateArtistSlug,
    ) {
    }

    /**
     * @throws InvalidPuzzleValues Too many artists, a name too long, an id of no artist
     */
    public function assertResolvable(ArtistChoices $choices): void
    {
        if ($choices->count() > Puzzle::MAX_ARTISTS) {
            throw new InvalidPuzzleValues(sprintf('A puzzle can have at most %d artists.', Puzzle::MAX_ARTISTS));
        }

        foreach ($choices->choices as $choice) {
            if ($choice->artistId !== null) {
                try {
                    $this->artistRepository->get($choice->artistId);
                } catch (ArtistNotFound) {
                    throw new InvalidPuzzleValues('One of the artists no longer exists - it may have been merged. Pick it again.');
                }

                continue;
            }

            if (mb_strlen((string) $choice->name) > Artist::MAX_NAME_LENGTH) {
                throw new InvalidPuzzleValues(sprintf('An artist\'s name can be at most %d characters long.', Artist::MAX_NAME_LENGTH));
            }
        }
    }

    /**
     * The artists, in order, each once - new ones created (persisted, not flushed). Call assertResolvable() first.
     *
     * @return list<Artist>
     *
     * @throws InvalidPuzzleValues
     */
    public function resolve(ArtistChoices $choices, null|Player $addedBy, DateTimeImmutable $now): array
    {
        $this->assertResolvable($choices);

        $artists = [];
        /** @var array<string, Artist> $createdByKey */
        $createdByKey = [];
        $createdSlugs = [];

        foreach ($choices->choices as $choice) {
            if ($choice->artistId !== null) {
                $artist = $this->artistRepository->get($choice->artistId);
            } else {
                $name = (string) $choice->name;
                $key = ArtistName::key($name);
                $artist = $createdByKey[$key] ?? $this->artistRepository->findByAnyNameKey($key);

                if ($artist === null) {
                    $artist = new Artist(
                        id: Uuid::uuid7(),
                        name: $name,
                        nameKey: $key,
                        slug: $this->generateArtistSlug->fromName($name, $createdSlugs),
                        createdAt: $now,
                        updatedAt: $now,
                        addedByPlayer: $addedBy,
                    );
                    $this->artistRepository->save($artist);
                    $createdByKey[$key] = $artist;
                    $createdSlugs[] = $artist->slug;
                }
            }

            $artists[strtolower($artist->id->toString())] = $artist;
        }

        return array_values($artists);
    }

    /**
     * The artist a typed name means, if there is one - nothing is created.
     */
    public function findExisting(string $name): null|Artist
    {
        $key = ArtistName::key($name);

        return $key !== '' ? $this->artistRepository->findByAnyNameKey($key) : null;
    }
}

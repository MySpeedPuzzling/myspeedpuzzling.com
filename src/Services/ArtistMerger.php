<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistSlugRedirect;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\ArtistSlugRedirectRepository;

/**
 * Folds a duplicate artist into another one - the one place that does it (docs/features/artists/README.md, like
 * ManufacturerMerger for brands). Every puzzle of the duplicate gets the survivor in the duplicate's place, through
 * Puzzle::changeArtists() - a puzzle that has both keeps the survivor where it was. The duplicate's slug (and every
 * slug that redirected to it) redirects to the survivor, what only the duplicate's profile knew is kept, and the
 * duplicate is deleted. A puzzle is the only thing that references an artist so far - a new reference (the change
 * proposals' artist ids, the claims) must be moved here too. Callers validate first: this only applies.
 */
readonly final class ArtistMerger
{
    public function __construct(
        private ArtistRepository $artistRepository,
        private ArtistSlugRedirectRepository $artistSlugRedirectRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{movedPuzzles: int, redirectedSlugs: list<string>}
     */
    public function merge(Artist $duplicate, Artist $into): array
    {
        if ($duplicate->id->equals($into->id)) {
            throw new \LogicException('An artist cannot be merged into itself.');
        }

        $puzzles = $this->artistRepository->puzzlesOf($duplicate);

        foreach ($puzzles as $puzzle) {
            $puzzle->changeArtists(self::replaced($puzzle, $duplicate, $into));
        }

        $into->photo ??= $duplicate->photo;
        $into->bio ??= $duplicate->bio;
        $into->countryCode ??= $duplicate->countryCode;

        if ($into->links === []) {
            $into->links = $duplicate->links;
        }

        $redirectedSlugs = [];

        foreach ($this->artistSlugRedirectRepository->findByArtist($duplicate) as $redirect) {
            $redirect->artistMergedInto($into);
            $redirectedSlugs[] = $redirect->slug;
        }

        $this->artistSlugRedirectRepository->save(new ArtistSlugRedirect($duplicate->slug, $into, $this->clock->now()));
        $redirectedSlugs[] = $duplicate->slug;

        $this->artistRepository->delete($duplicate);

        return [
            'movedPuzzles' => count($puzzles),
            'redirectedSlugs' => $redirectedSlugs,
        ];
    }

    /**
     * The puzzle's artists with the survivor in the duplicate's place - once, where it came first.
     *
     * @return list<Artist>
     */
    private static function replaced(Puzzle $puzzle, Artist $duplicate, Artist $into): array
    {
        $artists = [];

        foreach ($puzzle->artists() as $artist) {
            $artist = $artist->id->equals($duplicate->id) ? $into : $artist;
            $artists[strtolower($artist->id->toString())] ??= $artist;
        }

        return array_values($artists);
    }
}

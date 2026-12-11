<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistSlugRedirect;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\ArtistSlugRedirectRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;

/**
 * Folds a duplicate artist into another one - the one place that does it (docs/features/artists/README.md, like
 * ManufacturerMerger for brands). Every puzzle of the duplicate gets the survivor in the duplicate's place, through
 * Puzzle::changeArtists() - a puzzle that has both keeps the survivor where it was. The duplicate's slug (and every
 * slug that redirected to it) redirects to the survivor, what only the duplicate's profile knew is kept, its names
 * become the survivor's other names (unless the moderator says it was a typo), and the duplicate is deleted. The change proposals naming it (proposed, or as the puzzle had it when filed) name the survivor
 * instead, and the duplicate's page maintainers and claims move to the survivor (ArtistPageTeamMerger). A new reference
 * to an artist must be moved here too. Callers validate first: this only applies.
 */
readonly final class ArtistMerger
{
    public function __construct(
        private ArtistRepository $artistRepository,
        private ArtistSlugRedirectRepository $artistSlugRedirectRepository,
        private PuzzleChangeRequestRepository $puzzleChangeRequestRepository,
        private OutdatedPuzzleRequests $outdatedPuzzleRequests,
        private ClockInterface $clock,
        private ArtistPageTeamMerger $artistPageTeamMerger,
    ) {
    }

    /**
     * @return array{movedPuzzles: int, movedProposals: int, redirectedSlugs: list<string>}
     */
    public function merge(Artist $duplicate, Artist $into, bool $keepNames = true): array
    {
        if ($duplicate->id->equals($into->id)) {
            throw new \LogicException('An artist cannot be merged into itself.');
        }

        $puzzles = $this->artistRepository->puzzlesOf($duplicate);

        foreach ($puzzles as $puzzle) {
            $puzzle->changeArtists(self::replaced($puzzle, $duplicate, $into));
        }

        // The change proposals naming it propose the survivor now - in the proposal and in the puzzle as filed alike
        $proposals = $this->puzzleChangeRequestRepository->findNamingArtist($duplicate);

        foreach ($proposals as $proposal) {
            $proposal->artistMergedInto($duplicate->id->toString(), $into);
        }

        // A pending proposal may ask for nothing more now: a puzzle that got the survivor, a proposal of the duplicate
        // on a puzzle that has the survivor already
        $touchedPuzzles = [];

        foreach ([...$puzzles, ...array_map(static fn (PuzzleChangeRequest $proposal): Puzzle => $proposal->puzzle, $proposals)] as $puzzle) {
            $touchedPuzzles[$puzzle->id->toString()] = $puzzle;
        }

        foreach ($touchedPuzzles as $puzzle) {
            $this->outdatedPuzzleRequests->afterRecordChange($puzzle);
        }

        $into->photo ??= $duplicate->photo;
        $into->bio ??= $duplicate->bio;
        $into->countryCode ??= $duplicate->countryCode;

        if ($into->links === []) {
            $into->links = $duplicate->links;
        }

        // The duplicate's names stay findable as the survivor's other names ("Tom Shifter Wood" merged into Tom Wood -
        // docs/features/artists/other-names.md); its own first, the survivor's cap keeps the first ones
        if ($keepNames) {
            $into->changeOtherNames([...$into->otherNames, $duplicate->name, ...$duplicate->otherNames], $this->clock->now());
        }

        // The page's maintainers and claims (P6) - before the duplicate's rows cascade away with it
        $this->artistPageTeamMerger->merge($duplicate, $into);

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
            'movedProposals' => count($proposals),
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

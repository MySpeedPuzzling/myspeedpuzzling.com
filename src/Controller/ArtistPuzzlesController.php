<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetArtistMaintainers;
use SpeedPuzzling\Web\Query\GetArtistPages;
use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Query\GetPuzzleDifficulty;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetTags;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CataloguePagination;
use SpeedPuzzling\Web\Value\PiecesRange;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An artist's public page (docs/features/artists/README.md "P4"): the header (photo, name, country, bio, links) and
 * every puzzle of the artist across numbered pages like a brand page (page 1 at the artist's URL, pages 2+ at a
 * /page/{n} segment - CataloguePagination), filtered by the piece-count chips (`?pieces=` = a key of
 * PiecesRange::PRESETS; a filtered view is noindex). Secret puzzles are never listed nor counted (GetArtistPages).
 * An old slug (rename, merge) answers 301 - ArtistSlugRedirectSubscriber. P6: the maintainers the viewer may see
 * ("On MySpeedPuzzling: …"), "This is me" (a guest gets the sign-in link) and "Edit page" (ArtistEditVoter's rule).
 */
final class ArtistPuzzlesController extends AbstractController
{
    public function __construct(
        readonly private GetArtistPages $getArtistPages,
        readonly private GetTags $getTags,
        readonly private GetSellSwapListItems $getSellSwapListItems,
        readonly private GetPuzzleDifficulty $getPuzzleDifficulty,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetPlayerBestSoloTimes $getPlayerBestSoloTimes,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetArtistMaintainers $getArtistMaintainers,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/autor/{slug}',
            'en' => '/en/puzzle/artist/{slug}',
            'es' => '/es/puzzles/artista/{slug}',
            'ja' => '/ja/パズル/アーティスト/{slug}',
            'fr' => '/fr/puzzle/artiste/{slug}',
            'de' => '/de/puzzle/kuenstler/{slug}',
        ],
        name: 'artist_detail',
        requirements: ['slug' => '[a-z0-9\-]+'],
        // Must win over puzzle_detail's catch-all {puzzleId} segment.
        priority: 10,
    )]
    #[Route(
        path: [
            'cs' => '/puzzle/autor/{slug}/strana/{page}',
            'en' => '/en/puzzle/artist/{slug}/page/{page}',
            'es' => '/es/puzzles/artista/{slug}/pagina/{page}',
            'ja' => '/ja/パズル/アーティスト/{slug}/ページ/{page}',
            'fr' => '/fr/puzzle/artiste/{slug}/page/{page}',
            'de' => '/de/puzzle/kuenstler/{slug}/seite/{page}',
        ],
        name: 'artist_detail_page',
        requirements: ['slug' => '[a-z0-9\-]+', 'page' => '[1-9]\d{0,4}'],
        priority: 10,
    )]
    public function __invoke(Request $request, string $slug, int $page = 1): Response
    {
        if ($page === 1 && $request->attributes->get('_route') === 'artist_detail_page') {
            $url = $this->generateUrl('artist_detail', [
                'slug' => $slug,
                '_locale' => $request->getLocale(),
            ]);
            $queryString = $request->getQueryString();

            return $this->redirect($queryString !== null ? $url . '?' . $queryString : $url, Response::HTTP_MOVED_PERMANENTLY);
        }

        // Unknown slug: ArtistNotFound (404) - an old one is redirected by ArtistSlugRedirectSubscriber
        $artist = $this->getArtistPages->bySlug($slug);

        $piecesCounts = $artist->puzzlesCount > 0 ? $this->getArtistPages->piecesCounts($artist->artistId) : [];
        $activePieces = $request->query->getString('pieces');
        $pieces = PiecesRange::any();
        $chips = [];

        foreach (PiecesRange::presets() as $index => $preset) {
            $key = (string) array_keys(PiecesRange::PRESETS)[$index];

            if ($key === $activePieces) {
                $pieces = $preset;
            }

            if (($piecesCounts[$key] ?? 0) > 0 || $key === $activePieces) {
                $chips[] = [
                    'key' => $key,
                    'label' => $preset->label(),
                    'count' => $piecesCounts[$key] ?? 0,
                ];
            }
        }

        // Only a chip's key filters - anything else is the whole list
        if ($pieces->isUnbounded()) {
            $activePieces = null;
        }

        $pagination = new CataloguePagination(
            page: $page,
            totalItems: $activePieces === null ? $artist->puzzlesCount : $this->getArtistPages->countPuzzles($artist->artistId, $pieces),
        );

        if ($pagination->exists() === false) {
            throw $this->createNotFoundException();
        }

        $puzzles = $artist->puzzlesCount === 0 ? [] : $this->getArtistPages->puzzles(
            artistId: $artist->artistId,
            pieces: $pieces,
            offset: $pagination->offset(),
            limit: $pagination->perPage,
        );

        $puzzleIds = array_map(
            static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId,
            $puzzles,
        );

        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        // P6: "This is me" / "Edit page" - the viewer's own relation to the page, one statement for a signed-in player
        $viewerState = $loggedPlayer !== null ? $this->getArtistMaintainers->viewerState($artist->artistId, $loggedPlayer->playerId) : null;

        return $this->render('artist/detail.html.twig', [
            'artist' => $artist,
            // A filtered view repeats the artist's own page - only the whole list is for search engines
            'indexable' => $artist->isIndexable() && $activePieces === null,
            'pagination' => $pagination,
            'puzzles' => $puzzles,
            'pieces_chips' => $chips,
            'active_pieces' => $activePieces,
            'brands' => $artist->puzzlesCount > 0 ? $this->getArtistPages->brands($artist->artistId) : [],
            'tags' => $this->getTags->allGroupedPerPuzzle($puzzleIds),
            'offer_counts' => $this->getSellSwapListItems->countByPuzzleIds($puzzleIds),
            'difficulty_data' => $this->getPuzzleDifficulty->forPuzzleList($puzzleIds),
            'puzzle_statuses' => $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer?->playerId),
            // The viewer's best time on the listed puzzles - not a rank on every puzzle they ever solved
            'my_times' => $loggedPlayer !== null ? $this->getPlayerBestSoloTimes->forPuzzles($loggedPlayer->playerId, $puzzleIds) : [],
            // "On MySpeedPuzzling: …" - the maintainers whose profile the viewer may see (PrivateProfileAccess, HiddenPlayers)
            'maintainers' => $this->getArtistMaintainers->onPage($artist->artistId),
            'viewer_is_maintainer' => $viewerState['maintainer'] ?? false,
            'viewer_claim_pending' => $viewerState['pendingClaim'] ?? false,
            'viewer_can_edit' => $loggedPlayer !== null && ($loggedPlayer->isAdmin || $loggedPlayer->isModerator || ($viewerState['maintainer'] ?? false)),
        ]);
    }
}

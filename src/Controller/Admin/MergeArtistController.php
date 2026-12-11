<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Exceptions\InvalidArtistChange;
use SpeedPuzzling\Web\Message\MergeArtists;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Merge into…" on the moderators' artist page (ArtistMerger) - the artist is gone afterwards, so the answer is the
 * artist it was merged into.
 */
final class MergeArtistController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly GetArtists $getArtists,
    ) {
    }

    #[Route(path: '/admin/artists/{artistId}/merge', name: 'admin_artist_merge', methods: ['POST'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $artistId): Response
    {
        if ($this->isCsrfTokenValid('artist-' . $artistId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        // The picker posts a list (one artist at most here)
        $picked = $request->request->all('into');
        $intoArtistId = is_string($picked[0] ?? null) ? $picked[0] : '';

        try {
            $this->messageBus->dispatch(new MergeArtists(
                $artistId,
                $intoArtistId,
                $player->playerId,
                puzzleIds: $this->getArtists->puzzleIdsOf($artistId),
                keepNames: $request->request->getBoolean('keepNames'),
            ));
            $this->addFlash('success', 'Merged - its puzzles have the other artist now, and its old address redirects there.');

            return $this->redirectToRoute('admin_artist_detail', ['artistId' => $intoArtistId], Response::HTTP_SEE_OTHER);
        } catch (InvalidArtistChange $exception) {
            // An HTTP exception comes out of the bus as it is (UnwrapHttpExceptionMiddleware)
            $this->addFlash('warning', $exception->getMessage());
        }

        return $this->redirectToRoute('admin_artist_detail', ['artistId' => $artistId], Response::HTTP_SEE_OTHER);
    }
}

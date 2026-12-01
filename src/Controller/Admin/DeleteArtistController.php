<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Exceptions\InvalidArtistChange;
use SpeedPuzzling\Web\Message\DeleteArtist;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Delete" on the moderators' artist page - only an artist no puzzle has (DeleteArtistHandler).
 */
final class DeleteArtistController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(path: '/admin/artists/{artistId}/delete', name: 'admin_artist_delete', methods: ['POST'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $artistId): Response
    {
        if ($this->isCsrfTokenValid('artist-' . $artistId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        try {
            $this->messageBus->dispatch(new DeleteArtist($artistId, $player->playerId));
            $this->addFlash('success', 'Deleted.');

            return $this->redirectToRoute('admin_artists', [], Response::HTTP_SEE_OTHER);
        } catch (InvalidArtistChange $exception) {
            // An HTTP exception comes out of the bus as it is (UnwrapHttpExceptionMiddleware)
            $this->addFlash('warning', $exception->getMessage());
        }

        return $this->redirectToRoute('admin_artist_detail', ['artistId' => $artistId], Response::HTTP_SEE_OTHER);
    }
}

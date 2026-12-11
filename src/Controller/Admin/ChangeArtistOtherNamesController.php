<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Exceptions\InvalidArtistChange;
use SpeedPuzzling\Web\Message\ChangeArtistOtherNames;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Other names" on the moderators' artist page (docs/features/artists/other-names.md) - the whole list at once.
 */
final class ChangeArtistOtherNamesController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(path: '/admin/artists/{artistId}/other-names', name: 'admin_artist_other_names', methods: ['POST'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request, string $artistId): Response
    {
        if ($this->isCsrfTokenValid('artist-' . $artistId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $names = array_values(array_filter($request->request->all('otherNames'), is_string(...)));

        try {
            $this->messageBus->dispatch(new ChangeArtistOtherNames($artistId, $names, $player->playerId));
            $this->addFlash('success', 'Other names saved - searches find the artist by each of them.');
        } catch (InvalidArtistChange $exception) {
            // An HTTP exception comes out of the bus as it is (UnwrapHttpExceptionMiddleware)
            $this->addFlash('warning', $exception->getMessage());
        }

        return $this->redirectToRoute('admin_artist_detail', ['artistId' => $artistId], Response::HTTP_SEE_OTHER);
    }
}

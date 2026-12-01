<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Message\RemoveArtistMaintainer;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Remove" next to a maintainer on `/admin/artist-claims` (docs/features/artists/README.md "P6") - admins only.
 */
final class RemoveArtistMaintainerController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(path: '/admin/artist-claims/maintainers/{artistId}/{playerId}/remove', name: 'admin_artist_maintainer_remove', methods: ['POST'])]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request, string $artistId, string $playerId): Response
    {
        if ($this->isCsrfTokenValid('artist-maintainer-' . $artistId . '-' . $playerId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $admin = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        $this->messageBus->dispatch(new RemoveArtistMaintainer($artistId, $playerId, $admin->playerId));
        $this->addFlash('success', 'Removed - the player no longer looks after that artist page.');

        return $this->redirectToRoute('admin_artist_claims', status: Response::HTTP_SEE_OTHER);
    }
}

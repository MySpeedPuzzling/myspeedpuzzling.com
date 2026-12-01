<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Exceptions\ArtistClaimRefused;
use SpeedPuzzling\Web\Message\ApproveArtistClaim;
use SpeedPuzzling\Web\Message\RejectArtistClaim;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Approve or reject a claim / a request of an artist page on `/admin/artist-claims` (docs/features/artists/README.md
 * "P6") - admins only, CSRF per claim, the handlers decide only a pending claim and e-mail the player.
 */
final class DecideArtistClaimController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/admin/artist-claims/{claimId}/{decision}',
        name: 'admin_artist_claim_decide',
        requirements: ['decision' => 'approve|reject'],
        methods: ['POST'],
    )]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request, string $claimId, string $decision): Response
    {
        if ($this->isCsrfTokenValid('artist-claim-' . $claimId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $admin = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $note = $request->request->getString('note');

        try {
            $this->messageBus->dispatch($decision === 'approve'
                ? new ApproveArtistClaim($claimId, $admin->playerId, $note)
                : new RejectArtistClaim($claimId, $admin->playerId, $note));

            $this->addFlash('success', $decision === 'approve'
                ? 'Approved - the player looks after the page now and got an e-mail.'
                : 'Rejected - the player got an e-mail.');
        } catch (ArtistClaimRefused $refused) {
            // An HTTP exception comes out of the bus as it is (UnwrapHttpExceptionMiddleware)
            $this->addFlash('warning', $this->translator->trans($refused->reason, locale: 'en'));
        }

        return $this->redirectToRoute('admin_artist_claims', status: Response::HTTP_SEE_OTHER);
    }
}

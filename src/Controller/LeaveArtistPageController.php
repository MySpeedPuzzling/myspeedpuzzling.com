<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\RemoveArtistMaintainer;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Leave this page" on an artist page's edit page (docs/features/artists/README.md "P6") - a maintainer stops looking
 * after it; only their own row (RemoveArtistMaintainerHandler), with a CSRF token.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeaveArtistPageController extends AbstractController
{
    public function __construct(
        readonly private ArtistRepository $artistRepository,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/upravit-stranku-umelce/{artistId}/opustit',
            'en' => '/en/edit-artist-page/{artistId}/leave',
            'es' => '/es/editar-pagina-artista/{artistId}/salir',
            'ja' => '/ja/アーティストページ編集/{artistId}/離れる',
            'fr' => '/fr/modifier-page-artiste/{artistId}/quitter',
            'de' => '/de/kuenstlerseite-bearbeiten/{artistId}/verlassen',
        ],
        name: 'artist_page_leave',
        requirements: ['artistId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $artistId): Response
    {
        if ($this->isCsrfTokenValid('artist-page-leave-' . $artistId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $artist = $this->artistRepository->get($artistId);

        $this->messageBus->dispatch(new RemoveArtistMaintainer(
            artistId: $artistId,
            playerId: $player->playerId,
            removedByPlayerId: $player->playerId,
        ));

        $this->addFlash('success', $this->translator->trans('artists.edit.flash.left', ['%name%' => $artist->name]));

        return $this->redirectToRoute('artist_detail', ['slug' => $artist->slug], Response::HTTP_SEE_OTHER);
    }
}

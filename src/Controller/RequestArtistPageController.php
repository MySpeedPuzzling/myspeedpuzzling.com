<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\ArtistClaimRefused;
use SpeedPuzzling\Web\FormData\ArtistClaimFormData;
use SpeedPuzzling\Web\FormType\ArtistClaimFormType;
use SpeedPuzzling\Web\Message\RequestArtistPage;
use SpeedPuzzling\Web\Services\ArtistClaimFormErrors;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Request your artist page" from For artists (docs/features/artists/README.md "P6"): a page for an artist no puzzle
 * names yet - the name, who the player is and a link that shows it. Nothing is created until an admin approves it
 * (then an artist of the same name by then is that artist). A guest is sent to sign in and back here. Full page:
 * success redirects to For artists (the request is listed there), a refused submit answers 422.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class RequestArtistPageController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pro-umelce/zadost-o-stranku',
            'en' => '/en/for-artists/request-a-page',
            'es' => '/es/para-artistas/solicitar-pagina',
            'ja' => '/ja/アーティスト向け/ページ申請',
            'fr' => '/fr/pour-artistes/demander-une-page',
            'de' => '/de/fuer-kuenstler/seite-anfragen',
        ],
        name: 'artist_page_request',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        $form = $this->createForm(ArtistClaimFormType::class, new ArtistClaimFormData(), [
            'request' => true,
            'action' => $this->generateUrl('artist_page_request'),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            try {
                $this->messageBus->dispatch(new RequestArtistPage(
                    claimId: $data->claimId,
                    playerId: $player->playerId,
                    proposedName: (string) $data->name,
                    note: (string) $data->note,
                    proofUrl: $data->proofUrl,
                ));

                $this->addFlash('success', $this->translator->trans('artists.request.flash.sent'));

                return $this->redirect($this->generateUrl('for_artists') . '#your-page');
            } catch (ArtistClaimRefused $refused) {
                ArtistClaimFormErrors::add($form, $refused, $this->translator);
            }
        }

        return $this->render('artist/request.html.twig', [
            'form' => $form,
        ]);
    }
}

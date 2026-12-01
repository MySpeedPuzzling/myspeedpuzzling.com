<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\ArtistClaimRefused;
use SpeedPuzzling\Web\FormData\ArtistClaimFormData;
use SpeedPuzzling\Web\FormType\ArtistClaimFormType;
use SpeedPuzzling\Web\Message\ClaimArtist;
use SpeedPuzzling\Web\Query\GetArtistMaintainers;
use SpeedPuzzling\Web\Query\GetArtistPages;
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
 * "This is me" on an artist page (docs/features/artists/README.md "P6"): who the player is and a link that shows it,
 * for an admin to decide. A guest is sent to sign in and back here. A maintainer of the page, or a player already
 * waiting on it, is sent back to the page with a word. Full page: success redirects, a refused submit answers 422.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ClaimArtistController extends AbstractController
{
    public function __construct(
        readonly private GetArtistPages $getArtistPages,
        readonly private GetArtistMaintainers $getArtistMaintainers,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/autor/{slug}/to-jsem-ja',
            'en' => '/en/puzzle/artist/{slug}/this-is-me',
            'es' => '/es/puzzles/artista/{slug}/soy-yo',
            'ja' => '/ja/パズル/アーティスト/{slug}/本人申請',
            'fr' => '/fr/puzzle/artiste/{slug}/c-est-moi',
            'de' => '/de/puzzle/kuenstler/{slug}/das-bin-ich',
        ],
        name: 'artist_claim',
        requirements: ['slug' => '[a-z0-9\-]+'],
        methods: ['GET', 'POST'],
        // Must win over puzzle_detail's catch-all, like the artist pages
        priority: 10,
    )]
    public function __invoke(Request $request, string $slug): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        // Unknown slug, or an artist only secret puzzles have: 404 - the same as its page
        $artist = $this->getArtistPages->bySlug($slug);
        $state = $this->getArtistMaintainers->viewerState($artist->artistId, $player->playerId);

        if ($state['maintainer'] || $state['pendingClaim']) {
            $this->addFlash('info', $this->translator->trans($state['maintainer'] ? 'artists.claim.refused.already_maintainer' : 'artists.claim.refused.already_pending'));

            return $this->redirectToRoute('artist_detail', ['slug' => $artist->slug]);
        }

        $form = $this->createForm(ArtistClaimFormType::class, new ArtistClaimFormData(), [
            'action' => $this->generateUrl('artist_claim', ['slug' => $artist->slug]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            try {
                $this->messageBus->dispatch(new ClaimArtist(
                    claimId: $data->claimId,
                    playerId: $player->playerId,
                    artistId: $artist->artistId,
                    note: (string) $data->note,
                    proofUrl: $data->proofUrl,
                ));

                $this->addFlash('success', $this->translator->trans('artists.claim.flash.sent'));

                return $this->redirectToRoute('artist_detail', ['slug' => $artist->slug]);
            } catch (ArtistClaimRefused $refused) {
                ArtistClaimFormErrors::add($form, $refused, $this->translator);
            }
        }

        return $this->render('artist/claim.html.twig', [
            'form' => $form,
            'artist' => $artist,
        ]);
    }
}

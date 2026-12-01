<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Exceptions\InvalidArtistProfile;
use SpeedPuzzling\Web\FormData\ArtistProfileFormData;
use SpeedPuzzling\Web\FormType\ArtistProfileFormType;
use SpeedPuzzling\Web\Message\EditArtistProfile;
use SpeedPuzzling\Web\Query\GetArtistMaintainers;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Security\ArtistEditVoter;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Edit page" of an artist (docs/features/artists/README.md "P6"): photo, short bio, country, up to five links - its
 * maintainers, admins and moderators (ArtistEditVoter). The name stays the moderators' (rename in /admin/artists).
 * A chosen photo survives a refused submit (FormPhotoStash). A maintainer can leave the page here. Full page: success
 * redirects to the artist's page, a refused submit answers 422.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EditArtistPageController extends AbstractController
{
    public function __construct(
        readonly private ArtistRepository $artistRepository,
        readonly private GetArtistMaintainers $getArtistMaintainers,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private FormPhotoStash $formPhotoStash,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/upravit-stranku-umelce/{artistId}',
            'en' => '/en/edit-artist-page/{artistId}',
            'es' => '/es/editar-pagina-artista/{artistId}',
            'ja' => '/ja/アーティストページ編集/{artistId}',
            'fr' => '/fr/modifier-page-artiste/{artistId}',
            'de' => '/de/kuenstlerseite-bearbeiten/{artistId}',
        ],
        name: 'edit_artist_page',
        requirements: ['artistId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $artistId): Response
    {
        $this->denyAccessUnlessGranted(ArtistEditVoter::ARTIST_EDIT, $artistId);
        $artist = $this->artistRepository->get($artistId);

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();

        $form = $this->createForm(ArtistProfileFormType::class, ArtistProfileFormData::fromArtist($artist), [
            'action' => $this->generateUrl('edit_artist_page', ['artistId' => $artistId]),
        ]);

        $restoredPhotos = $this->formPhotoStash->restore($request, $form, $player->playerId);
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            try {
                $this->messageBus->dispatch(new EditArtistProfile(
                    artistId: $artistId,
                    editorPlayerId: $player->playerId,
                    bio: $data->bio,
                    countryCode: $data->countryCode,
                    links: $data->links,
                    photo: $data->photo,
                    removePhoto: $data->removePhoto,
                ));

                $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
                $this->addFlash('success', $this->translator->trans('artists.edit.flash.saved'));

                return $this->redirectToRoute('artist_detail', ['slug' => $artist->slug]);
            } catch (InvalidArtistProfile $exception) {
                $form->addError(new FormError($this->translator->trans($exception->reason, ['%limit%' => Artist::MAX_LINKS])));
            }
        }

        return $this->render('artist/edit.html.twig', [
            'form' => $form,
            'artist' => $artist,
            'kept_photos' => $this->formPhotoStash->keep($form, $restoredPhotos, $player->playerId),
            'viewer_is_maintainer' => $this->getArtistMaintainers->isMaintainer($artistId, $player->playerId),
        ]);
    }
}

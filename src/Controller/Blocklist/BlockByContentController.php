<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Blocklist;

use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Query\GetEventPhotos;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosFeature;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\Gallery\GalleryReportProof;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Block this player" from what they shared (docs/features/galleries.md §4.3 "Block from content", App Store 1.2): the
 * menu of a gallery POSTs its id (and the proof its page rendered - never the token); the server finds the owner and
 * blocks them (BlockUser, the profile's block) without naming them - a private owner or a masked uploader has no
 * profile to block from. Only from something the player may see: the gallery's report rule (GalleryAccess::mayReport()),
 * else the 404 an unknown id gets - a bare uuid never puts its owner's name on the blocklist page. Afterwards the
 * gallery is a 404 for the blocker, so the answer goes home, never back to a token page.
 *
 * `event_photo` (E3): a Community photo of an event - its uploader, who may be credited "A puzzler" (masked) - by the
 * report's rule (GetEventPhotos::seenBy(): seen on the event's Photos page, not their own); an Official photo has nobody
 * to block (not found). Back to the page it came from (`return`, checked), else the event - the photo is gone for the
 * blocker there.
 */
final class BlockByContentController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'block_by_content';

    public function __construct(
        readonly private GalleriesFeature $galleriesFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetGallery $getGallery,
        readonly private GalleryReportProof $galleryReportProof,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private EventPhotosFeature $eventPhotosFeature,
        readonly private GetEventPhotos $getEventPhotos,
    ) {
    }

    #[Route(
        path: '/{_locale}/block/{type}/{subjectId}',
        name: 'block_by_content',
        requirements: [
            '_locale' => 'en|cs|es|ja|fr|de',
            'type' => 'gallery|event_photo',
            'subjectId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}',
        ],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $type, string $subjectId): Response
    {
        $enabled = $type === 'event_photo' ? $this->eventPhotosFeature->isEnabled() : $this->galleriesFeature->isEnabled();

        if ($enabled === false) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw new AccessDeniedHttpException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            throw $this->createAccessDeniedException();
        }

        if ($type === 'event_photo') {
            return $this->blockUploader($request, $subjectId, $player->playerId);
        }

        $gallery = $this->getGallery->byIdFor($subjectId, $player->playerId);
        $proof = $request->request->getString('proof');
        $proofValid = $gallery !== null && $proof !== '' && $this->galleryReportProof->isValid($proof, $gallery->galleryId, $gallery->shareToken);

        if ($gallery === null || GalleryAccess::mayReport($gallery, $proofValid) === false) {
            throw $this->createNotFoundException();
        }

        $this->messageBus->dispatch(new BlockUser(
            blockerId: $player->playerId,
            blockedId: $gallery->ownerId,
        ));

        $this->addFlash('success', $this->translator->trans('blocklist.blocked'));

        return $this->redirectToRoute('homepage', status: Response::HTTP_SEE_OTHER);
    }

    private function blockUploader(Request $request, string $photoId, string $playerId): Response
    {
        $photo = $this->getEventPhotos->seenBy($photoId, $playerId);

        if ($photo === null || $photo->uploaderId === null) {
            throw $this->createNotFoundException();
        }

        $this->messageBus->dispatch(new BlockUser(
            blockerId: $playerId,
            blockedId: $photo->uploaderId,
        ));

        $this->addFlash('success', $this->translator->trans('blocklist.blocked'));
        $return = ReturnUrl::tryFrom($request->request->getString('return'));

        return $this->redirect(
            $return !== null ? (string) $return : $this->generateUrl('event_photos_by_id', ['competitionId' => $photo->competitionId]),
            Response::HTTP_SEE_OTHER,
        );
    }
}

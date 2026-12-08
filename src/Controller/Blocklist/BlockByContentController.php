<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Blocklist;

use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Query\GetGallery;
use SpeedPuzzling\Web\Services\Gallery\GalleriesFeature;
use SpeedPuzzling\Web\Services\Gallery\GalleryAccess;
use SpeedPuzzling\Web\Services\Gallery\GalleryReportProof;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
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
 * gallery is a 404 for the blocker, so the answer goes home, never back to a token page. E3 adds `event_photo`.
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
    ) {
    }

    #[Route(
        path: '/{_locale}/block/{type}/{subjectId}',
        name: 'block_by_content',
        requirements: [
            '_locale' => 'en|cs|es|ja|fr|de',
            'type' => 'gallery',
            'subjectId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}',
        ],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $subjectId): Response
    {
        if ($this->galleriesFeature->isEnabled() === false) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw new AccessDeniedHttpException();
        }

        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            throw $this->createAccessDeniedException();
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
}

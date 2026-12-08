<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Message\HideGalleryByModerators;
use SpeedPuzzling\Web\Message\ShowGalleryAgainByModerators;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Hide gallery" / "Show again" on a reported gallery in the moderation dashboard (docs/features/galleries.md §4.3, §7):
 * `hide=1` hides it (HideGalleryByModerators), `hide=0` shows it again. The report stays pending - the admin marks it
 * resolved as for any other report (the AdminRemoveResultPhotoController precedent).
 */
final class AdminHideGalleryController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'admin_hide_gallery';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/admin/moderation/gallery/{galleryId}/hide',
        name: 'admin_hide_gallery',
        requirements: [
            'galleryId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}',
        ],
        methods: ['POST'],
    )]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request, string $galleryId): Response
    {
        $admin = $this->retrieveLoggedUserProfile->getProfile();

        if ($admin === null) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $reason = trim($request->request->getString('reason'));
        $reason = $reason !== '' ? $reason : null;

        if ($request->request->getBoolean('hide', true)) {
            $this->messageBus->dispatch(new HideGalleryByModerators($galleryId, $admin->playerId, $reason));
            $this->addFlash('success', 'Gallery hidden. Only its owner sees it now.');
        } else {
            $this->messageBus->dispatch(new ShowGalleryAgainByModerators($galleryId, $admin->playerId, $reason));
            $this->addFlash('success', 'Gallery shown again.');
        }

        return $this->redirectToRoute('admin_moderation_dashboard', [
            'tab' => $request->request->getString('tab', 'pending'),
            '_fragment' => 'content-reports',
        ]);
    }
}

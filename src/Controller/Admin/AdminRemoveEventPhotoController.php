<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Message\RemoveEventPhotoByModerators;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Remove photo" on a reported event photo in the moderation dashboard (docs/features/galleries.md §4.2, §7):
 * RemoveEventPhotoByModerators - the row and the stored object go (copies in the caches expire on their own, Q 8). The
 * report stays pending - the admin marks it resolved as for any other report (the AdminRemoveResultPhotoController
 * precedent).
 */
final class AdminRemoveEventPhotoController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'admin_remove_event_photo';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/admin/moderation/event-photo/{photoId}/remove',
        name: 'admin_remove_event_photo',
        requirements: ['photoId' => Requirement::UID_RFC4122],
        methods: ['POST'],
    )]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request, string $photoId): Response
    {
        $admin = $this->retrieveLoggedUserProfile->getProfile();

        if ($admin === null) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $reason = trim($request->request->getString('reason'));

        $this->messageBus->dispatch(new RemoveEventPhotoByModerators($photoId, $admin->playerId, $reason !== '' ? $reason : null));
        $this->addFlash('success', 'Photo removed from the event and deleted.');

        return $this->redirectToRoute('admin_moderation_dashboard', [
            'tab' => $request->request->getString('tab', 'pending'),
            '_fragment' => 'content-reports',
        ]);
    }
}

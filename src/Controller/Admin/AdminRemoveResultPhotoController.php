<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Message\RemoveResultPhoto;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Remove photo" on a reported result in the moderation dashboard (docs/features/result-photos.md §5): the photo goes
 * off the result and out of storage. The report stays pending - the admin marks it resolved as for any other report.
 */
final class AdminRemoveResultPhotoController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'admin_remove_result_photo';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/admin/moderation/result/{timeId}/remove-photo',
        name: 'admin_remove_result_photo',
        requirements: [
            'timeId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}',
        ],
        methods: ['POST'],
    )]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request, string $timeId): Response
    {
        $admin = $this->retrieveLoggedUserProfile->getProfile();

        if ($admin === null) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $path = $request->request->getString('path');
        $reason = trim($request->request->getString('reason'));

        if ($path !== '') {
            $this->messageBus->dispatch(new RemoveResultPhoto(
                solvingTimeId: $timeId,
                path: $path,
                adminId: $admin->playerId,
                reason: $reason !== '' ? $reason : null,
            ));

            $this->addFlash('success', 'Photo removed from the result.');
        }

        return $this->redirectToRoute('admin_moderation_dashboard', [
            'tab' => $request->request->getString('tab', 'pending'),
            '_fragment' => 'content-reports',
        ]);
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Message\ResolveContentReport;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReportStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Resolved / dismissed for a "Report" on a profile, result or listing (docs/features/content-reports.md) - the action
 * itself (remove the listing, warn, mute, ban from the marketplace) is one of the moderation tools of the player
 */
final class ResolveContentReportController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'resolve_content_report';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/admin/moderation/content-report/{reportId}/resolve',
        name: 'admin_resolve_content_report',
        methods: ['POST'],
    )]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request, string $reportId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $status = ReportStatus::tryFrom($request->request->getString('status')) ?? ReportStatus::Resolved;
        $adminNote = trim($request->request->getString('admin_note'));

        $this->messageBus->dispatch(new ResolveContentReport(
            reportId: $reportId,
            adminId: $player->playerId,
            status: $status === ReportStatus::Pending ? ReportStatus::Resolved : $status,
            adminNote: $adminNote !== '' ? $adminNote : null,
        ));

        $this->addFlash('success', 'Report marked as ' . $status->value . '.');

        return $this->redirectToRoute('admin_moderation_dashboard', ['tab' => $request->request->getString('tab', 'pending')]);
    }
}

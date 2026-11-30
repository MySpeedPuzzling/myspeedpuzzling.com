<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\Escalations;

use SpeedPuzzling\Web\Exceptions\ModerationItemNotEscalatable;
use SpeedPuzzling\Web\Message\ReturnEscalationToModerators;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Back to moderators" (docs/features/moderation-escalation.md): an admin hands an item a moderator was not sure about
 * back to the queue, with a note the moderators read on it. Admins only.
 */
final class ReturnEscalationToModeratorsController extends AbstractController
{
    public const int NOTE_MAX_LENGTH = 1000;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/admin/escalations/{escalationId}/return',
        name: 'admin_escalation_return',
        requirements: ['escalationId' => '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}'],
        methods: ['POST'],
    )]
    #[IsGranted(AdminAccessVoter::ADMIN_ACCESS)]
    public function __invoke(Request $request, string $escalationId): Response
    {
        if ($this->isCsrfTokenValid('escalation-return-' . strtolower($escalationId), $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $admin = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $returnUrl = ReturnUrl::tryFrom($request->request->getString('return'));
        $back = $returnUrl !== null ? (string) $returnUrl : $this->generateUrl('admin_escalations');
        $note = trim($request->request->getString('note'));

        if ($note === '' || mb_strlen($note) > self::NOTE_MAX_LENGTH) {
            $this->addFlash('danger', sprintf('Write the moderators a note (at most %d characters) - how should they decide it?', self::NOTE_MAX_LENGTH));

            return $this->redirect($back, Response::HTTP_SEE_OTHER);
        }

        try {
            $this->messageBus->dispatch(new ReturnEscalationToModerators(
                escalationId: $escalationId,
                adminId: $admin->playerId,
                note: $note,
            ));
        } catch (ModerationItemNotEscalatable $exception) {
            $this->addFlash('warning', $exception->getMessage());

            return $this->redirect($back, Response::HTTP_SEE_OTHER);
        }

        $this->addFlash('success', 'Handed back to the moderators with your note.');

        return $this->redirect($back, Response::HTTP_SEE_OTHER);
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\Escalations;

use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Passed to the team" (docs/features/moderation-escalation.md): what the moderators were not sure about - waiting
 * for an admin, and what came of the rest (the decision and its note, or the admin's note when handed back). Admins
 * decide from here, moderators learn from it. English only, like the review pages.
 */
final class EscalationsController extends AbstractController
{
    public function __construct(
        private readonly GetModerationEscalations $getModerationEscalations,
    ) {
    }

    #[Route(path: '/admin/escalations', name: 'admin_escalations', methods: ['GET'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request): Response
    {
        $tab = $request->query->getString('tab') === 'answered' ? 'answered' : 'waiting';

        return $this->render('admin/escalations.html.twig', [
            'tab' => $tab,
            'items' => $tab === 'answered' ? $this->getModerationEscalations->answered() : $this->getModerationEscalations->waitingForTeam(),
            'waiting_count' => $this->getModerationEscalations->countWaitingForTeam(),
        ]);
    }
}

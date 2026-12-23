<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\ModerationBrandFilter;
use SpeedPuzzling\Web\Value\WithTheTeamLast;
use SpeedPuzzling\Web\Query\GetProposerTrackRecords;
use SpeedPuzzling\Web\Query\GetPuzzleApprovals;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class PuzzleApprovalsController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleApprovals $getPuzzleApprovals,
        private readonly GetProposerTrackRecords $getProposerTrackRecords,
        private readonly GetModerationEscalations $getModerationEscalations,
        private readonly GetModerationPresence $getModerationPresence,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/admin/puzzle-approvals',
        name: 'admin_puzzle_approvals',
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request): Response
    {
        $filter = ModerationBrandFilter::fromRequest($request);
        $pendingCount = $this->getPuzzleApprovals->countPending($filter);
        $pages = max(1, (int) ceil($pendingCount / GetPuzzleApprovals::PAGE_SIZE));
        // A page past the end (typed, or the queue got shorter) shows the last one
        $page = min($pages, max(1, $request->query->getInt('page', 1)));
        $pending = $this->getPuzzleApprovals->pending($page, $filter);
        // Passed to the team ("Not sure") stay listed, marked, at the end of the page (docs/features/moderation-escalation.md)
        $escalations = $this->getModerationEscalations->latestFor(EscalationSubject::PuzzleApproval, array_map(static fn ($puzzle): string => $puzzle->puzzleId, $pending));
        $pending = WithTheTeamLast::sort($pending, $escalations, static fn ($puzzle): string => $puzzle->puzzleId);
        // Who has which one open right now (docs/features/moderation-presence.md)
        $presence = $this->getModerationPresence->othersOnEach(
            EscalationSubject::PuzzleApproval,
            array_map(static fn ($puzzle): string => $puzzle->puzzleId, $pending),
            ($this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException())->playerId,
        );

        return $this->render('admin/puzzle_approvals.html.twig', [
            'page' => $page,
            'pages' => $pages,
            'filter' => $filter,
            'brands' => $this->getPuzzleApprovals->brands($filter),
            'pending_count' => $pendingCount,
            'pending' => $pending,
            'escalations' => $escalations,
            'presence' => $presence,
            // Karma (docs/features/karma.md): one statement for the whole page
            'track_records' => $this->getProposerTrackRecords->forPlayers(array_map(static fn ($puzzle): null|string => $puzzle->addedById, $pending)),
        ]);
    }
}

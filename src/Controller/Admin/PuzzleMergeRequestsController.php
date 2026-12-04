<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Query\GetProposerTrackRecords;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\WithTheTeamLast;
use SpeedPuzzling\Web\Query\GetPuzzleMergeRequests;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class PuzzleMergeRequestsController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleMergeRequests $getPuzzleMergeRequests,
        private readonly GetProposerTrackRecords $getProposerTrackRecords,
        private readonly GetModerationEscalations $getModerationEscalations,
        private readonly GetModerationPresence $getModerationPresence,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/admin/puzzle-merge-requests',
        name: 'admin_puzzle_merge_requests',
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(
        #[CurrentUser] UserInterface $user,
        Request $request,
    ): Response {
        $tab = $request->query->getString('tab', 'pending');

        $requests = match ($tab) {
            'approved' => $this->getPuzzleMergeRequests->allApproved(),
            'rejected' => $this->getPuzzleMergeRequests->allRejected(),
            'outdated' => $this->getPuzzleMergeRequests->allOutdated(),
            default => $this->getPuzzleMergeRequests->allPending(),
        };

        // Pending ones passed to the team ("Not sure") stay listed, marked, at the end (docs/features/moderation-escalation.md)
        $escalations = [];
        $presence = [];

        if ($tab === 'pending') {
            $requests = array_values($requests);
            $escalations = $this->getModerationEscalations->latestFor(EscalationSubject::MergeRequest, array_map(static fn ($request): string => $request->id, $requests));
            $requests = WithTheTeamLast::sort($requests, $escalations, static fn ($request): string => $request->id);
            // Who has which one open right now (docs/features/moderation-presence.md)
            $presence = $this->getModerationPresence->othersOnEach(
                EscalationSubject::MergeRequest,
                array_map(static fn ($request): string => $request->id, $requests),
                ($this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException())->playerId,
            );
        }

        return $this->render('admin/puzzle_merge_requests.html.twig', [
            'requests' => $requests,
            // Karma (docs/features/karma.md): one statement for the whole page
            'track_records' => $this->getProposerTrackRecords->forPlayers(array_map(static fn ($request): null|string => $request->reporterId, $requests)),
            'active_tab' => $tab,
            'escalations' => $escalations,
            'presence' => $presence,
            'counts' => $this->getPuzzleMergeRequests->countByStatus(),
        ]);
    }
}

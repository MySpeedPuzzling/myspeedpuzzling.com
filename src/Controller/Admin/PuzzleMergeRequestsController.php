<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Query\GetProposerTrackRecords;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\ModerationBrandFilter;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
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

        if (!in_array($tab, ['pending', 'approved', 'rejected', 'outdated'], true)) {
            $tab = 'pending';
        }

        // The brand of any of its puzzles - kept across the tabs
        $filter = ModerationBrandFilter::fromRequest($request);

        // One page of the tab at a time; a page past the end shows the last one
        $counts = $this->getPuzzleMergeRequests->countByStatus($filter);
        $pages = max(1, (int) ceil($counts[$tab] / GetPuzzleMergeRequests::PAGE_SIZE));
        $page = min($pages, max(1, $request->query->getInt('page', 1)));

        $requests = match ($tab) {
            'approved' => $this->getPuzzleMergeRequests->allApproved($page, $filter),
            'rejected' => $this->getPuzzleMergeRequests->allRejected($page, $filter),
            'outdated' => $this->getPuzzleMergeRequests->allOutdated($page, $filter),
            default => $this->getPuzzleMergeRequests->allPending($page, $filter),
        };

        // Pending ones passed to the team ("Not sure") stay listed, marked, at the end of the page (docs/features/moderation-escalation.md)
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
            'counts' => $counts,
            'page' => $page,
            'pages' => $pages,
            'filter' => $filter,
            'brands' => $this->getPuzzleMergeRequests->brands(
                // The approved tab lists the reverted merges too
                $tab === 'approved' ? [PuzzleReportStatus::Approved, PuzzleReportStatus::Reverted] : [PuzzleReportStatus::from($tab)],
                $filter,
            ),
        ]);
    }
}

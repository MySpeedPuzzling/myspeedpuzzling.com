<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin;

use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Query\GetProposerTrackRecords;
use SpeedPuzzling\Web\Query\GetPuzzleChangeRequests;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestFilter;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\WithTheTeamLast;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class PuzzleChangeRequestsController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleChangeRequests $getPuzzleChangeRequests,
        private readonly GetProposerTrackRecords $getProposerTrackRecords,
        private readonly GetModerationEscalations $getModerationEscalations,
        private readonly GetModerationPresence $getModerationPresence,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/admin/puzzle-change-requests',
        name: 'admin_puzzle_change_requests',
    )]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(
        #[CurrentUser] UserInterface $user,
        Request $request,
    ): Response {
        $tab = $request->query->getString('tab', 'pending');
        // Admins also see requests for secret competition puzzles - moderators never do (PuzzleSecrecy)
        $isAdmin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        // Who filed it / one of its tags / the puzzle's brand - kept across the tabs (?source=image_pipeline&tag=artwork_crop)
        $filter = PuzzleChangeRequestFilter::fromRequest($request);

        if (!in_array($tab, ['pending', 'approved', 'rejected', 'outdated'], true)) {
            $tab = 'pending';
        }

        // One page of the tab at a time; a page past the end shows the last one
        $counts = $this->getPuzzleChangeRequests->countByStatus($isAdmin, $filter);
        $pages = max(1, (int) ceil($counts[$tab] / GetPuzzleChangeRequests::PAGE_SIZE));
        $page = min($pages, max(1, $request->query->getInt('page', 1)));

        $requests = match ($tab) {
            'approved' => $this->getPuzzleChangeRequests->allApproved($isAdmin, $filter, $page),
            'rejected' => $this->getPuzzleChangeRequests->allRejected($isAdmin, $filter, $page),
            'outdated' => $this->getPuzzleChangeRequests->allOutdated($isAdmin, $filter, $page),
            default => $this->getPuzzleChangeRequests->allPending($isAdmin, $filter, $page),
        };

        // Pending ones passed to the team ("Not sure") stay listed, marked, at the end of the page (docs/features/moderation-escalation.md)
        $escalations = [];
        $presence = [];

        if ($tab === 'pending') {
            $escalations = $this->getModerationEscalations->latestFor(EscalationSubject::ChangeRequest, array_map(static fn ($request): string => $request->id, $requests));
            $requests = WithTheTeamLast::sort($requests, $escalations, static fn ($request): string => $request->id);
            // Who has which one open right now (docs/features/moderation-presence.md)
            $presence = $this->getModerationPresence->othersOnEach(
                EscalationSubject::ChangeRequest,
                array_map(static fn ($request): string => $request->id, $requests),
                ($this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException())->playerId,
            );
        }

        return $this->render('admin/puzzle_change_requests.html.twig', [
            'requests' => $requests,
            // Karma (docs/features/karma.md): one statement for the whole page
            'track_records' => $this->getProposerTrackRecords->forPlayers(array_map(static fn ($request): string => $request->reporterId, $requests)),
            'active_tab' => $tab,
            'escalations' => $escalations,
            'presence' => $presence,
            'counts' => $counts,
            'page' => $page,
            'pages' => $pages,
            'filter' => $filter,
            'sources' => PuzzleChangeRequestSource::cases(),
            'brands' => $this->getPuzzleChangeRequests->brands(PuzzleReportStatus::from($tab), $filter, $isAdmin),
            'known_tags' => $this->getPuzzleChangeRequests->knownTags(),
            // The picture review grid (PuzzleChangeRequestPicturesController) has work
            'pending_pictures' => $this->getPuzzleChangeRequests->countPendingPictureProposals($filter, $isAdmin),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\PuzzleBoxes;

use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetModerationPresence;
use SpeedPuzzling\Web\Query\GetPuzzleBoxChanges;
use SpeedPuzzling\Web\Query\GetPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Results\PuzzleBoxCard;
use SpeedPuzzling\Web\Results\PuzzleBoxChangeListItem;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\WithTheTeamLast;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Is this one box?" - what waits for a moderator (docs/features/multi-box/README.md "Moderators").
 */
final class PuzzleBoxesController extends AbstractController
{
    public function __construct(
        private readonly GetPuzzleBoxSuggestions $getPuzzleBoxSuggestions,
        private readonly GetPuzzleBoxChanges $getPuzzleBoxChanges,
        private readonly GetPuzzleOverview $getPuzzleOverview,
        private readonly GetModerationEscalations $getModerationEscalations,
        private readonly GetModerationPresence $getModerationPresence,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(path: '/admin/puzzle-boxes', name: 'admin_puzzle_boxes', methods: ['GET'])]
    #[IsGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS)]
    public function __invoke(Request $request): Response
    {
        $viewerId = ($this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException())->playerId;
        $changesCount = $this->getPuzzleBoxChanges->countPending();
        $pendingCount = $changesCount + $this->getPuzzleBoxSuggestions->countPending();
        $pages = max(1, (int) ceil($pendingCount / GetPuzzleBoxSuggestions::PAGE_SIZE));
        $page = min($pages, max(1, $request->query->getInt('page', 1)));
        $offset = ($page - 1) * GetPuzzleBoxSuggestions::PAGE_SIZE;
        // The changes first: a player said each of them, as the first cards
        $changes = $this->getPuzzleBoxChanges->pending(GetPuzzleBoxSuggestions::PAGE_SIZE, $offset);
        $changeIds = array_map(static fn (PuzzleBoxChangeListItem $change): string => $change->id, $changes);
        $changeEscalations = $this->getModerationEscalations->latestFor(EscalationSubject::PuzzleBoxChange, $changeIds);
        $cards = $this->getPuzzleBoxSuggestions->pending(GetPuzzleBoxSuggestions::PAGE_SIZE - count($changes), max(0, $offset - $changesCount));
        $cardIds = array_map(static fn (PuzzleBoxCard $card): string => $card->id, $cards);
        $escalations = $this->getModerationEscalations->latestFor(EscalationSubject::PuzzleBox, $cardIds);

        return $this->render('admin/puzzle_boxes.html.twig', [
            'page' => $page,
            'pages' => $pages,
            'pending_count' => $pendingCount,
            'changes' => WithTheTeamLast::sort($changes, $changeEscalations, static fn (PuzzleBoxChangeListItem $change): string => $change->id),
            'cards' => WithTheTeamLast::sort($cards, $escalations, static fn (PuzzleBoxCard $card): string => $card->id),
            'puzzles' => $this->getPuzzleOverview->byIds(array_merge([], ...array_map(static fn (PuzzleBoxCard $card): array => $card->puzzleIds, $cards))),
            'escalations' => [...$escalations, ...$changeEscalations],
            'presence' => [
                ...$this->getModerationPresence->othersOnEach(EscalationSubject::PuzzleBox, $cardIds, $viewerId),
                ...$this->getModerationPresence->othersOnEach(EscalationSubject::PuzzleBoxChange, $changeIds, $viewerId),
            ],
        ]);
    }
}

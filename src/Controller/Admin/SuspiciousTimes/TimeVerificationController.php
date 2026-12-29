<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Admin\SuspiciousTimes;

use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\WithTheTeamLast;
use SpeedPuzzling\Web\Query\GetSuspiciousTimeCaseDetail;
use SpeedPuzzling\Web\Query\GetSuspiciousTimeComparisons;
use SpeedPuzzling\Web\Query\GetSuspiciousTimeQueue;
use SpeedPuzzling\Web\Query\GetSuspiciousTimesOverview;
use SpeedPuzzling\Web\Results\SuspiciousTimeCaseCard;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\SuspiciousResultsVoter;
use SpeedPuzzling\Web\Value\SuspicionDirection;
use SpeedPuzzling\Web\Value\SuspiciousTimeQueueTab;
use SpeedPuzzling\Web\Value\SuspiciousTimeReasonCode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The time verification queue (docs/features/suspicious-time-review.md, "Moderator queue") - admins and community
 * moderators. English only, never "suspicious" in what a person reads. A private player's times are for admins only:
 * every read below is told whether the reviewer is one (TimeVerificationPrivacy).
 */
#[IsGranted(SuspiciousResultsVoter::REVIEW_SUSPICIOUS_TIMES)]
final class TimeVerificationController extends AbstractController
{
    public const string ID_REQUIREMENT = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
    public const int NOTE_MAX_LENGTH = 1000;

    public function __construct(
        private readonly GetSuspiciousTimeQueue $getSuspiciousTimeQueue,
        private readonly GetSuspiciousTimeCaseDetail $getSuspiciousTimeCaseDetail,
        private readonly GetSuspiciousTimeComparisons $getSuspiciousTimeComparisons,
        private readonly GetSuspiciousTimesOverview $getSuspiciousTimesOverview,
        private readonly GetModerationEscalations $getModerationEscalations,
    ) {
    }

    #[Route(path: '/admin/time-verification', name: 'admin_time_verification', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $tab = SuspiciousTimeQueueTab::tryFrom($request->query->getString('tab')) ?? SuspiciousTimeQueueTab::Fast;
        $page = max(1, $request->query->getInt('page', 1));
        $isAdmin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        $counts = $this->getSuspiciousTimeQueue->counts($isAdmin);
        $direction = $tab->direction();
        $puzzleCards = [];
        $importCards = [];
        // One import's cases opened one by one ("Open them one by one" of an import card)
        $onlyImportBatch = preg_match('/^' . self::ID_REQUIREMENT . '$/i', $request->query->getString('import')) === 1 ? strtolower($request->query->getString('import')) : null;
        $puzzleCardCases = [];
        $caseIds = [];
        $total = 0;
        $perPage = $tab === SuspiciousTimeQueueTab::Log ? GetSuspiciousTimesOverview::LOG_PER_PAGE : GetSuspiciousTimeQueue::PER_PAGE;

        if ($direction !== null) {
            $pending = $this->getSuspiciousTimeQueue->pending($direction, $page, $isAdmin, $onlyImportBatch);
            $caseIds = $pending->caseIds;
            $total = $pending->total;

            // One decision about the puzzle settles many cases - on top of the first page, each case decided right in it
            if ($page === 1 && $onlyImportBatch === null) {
                // A history brought in at once is judged at once: one card per "Add" of a spreadsheet import
                $importCards = $this->getSuspiciousTimeQueue->importCards($direction, $isAdmin);
                $puzzleCards = $this->getSuspiciousTimeQueue->puzzleCards($direction, $isAdmin);
                $cardCaseIds = [];

                foreach ($puzzleCards as $card) {
                    foreach ($card->cases as $line) {
                        $cardCaseIds[] = $line->caseId;
                    }
                }

                foreach ($this->getSuspiciousTimeCaseDetail->cards($cardCaseIds, $isAdmin) as $cardCase) {
                    $puzzleCardCases[$cardCase->caseId] = $cardCase;
                }
            }
        } elseif ($tab->listsCases()) {
            $caseIds = $this->getSuspiciousTimeQueue->decidedCaseIds($tab, $page, $isAdmin);
            $total = $counts->of($tab) ?? 0;
        } elseif ($tab === SuspiciousTimeQueueTab::Log) {
            $total = $counts->decisions;
        }

        // One case on its own (?case=<id>) - where "Passed to the team" links to (docs/features/moderation-escalation.md)
        $onlyCase = preg_match('/^' . self::ID_REQUIREMENT . '$/i', $request->query->getString('case')) === 1 ? strtolower($request->query->getString('case')) : null;

        // Moderators open only a case passed to the team on its own: a case is read by its id here, without the queue's
        // filters (a puzzle a competition keeps secret) - an escalation is never made for such a case
        if (
            $onlyCase !== null
            && $isAdmin === false
            && $this->getModerationEscalations->latestOf(EscalationSubject::TimeCase, $onlyCase) === null
        ) {
            $onlyCase = null;
        }

        if ($onlyCase !== null) {
            $caseIds = [$onlyCase];
            $total = 1;
            $puzzleCards = [];
            $importCards = [];
            $puzzleCardCases = [];
        }

        // A moderator never gets a card of a private player's time - also not one opened by its id
        $cases = $this->getSuspiciousTimeCaseDetail->cards($caseIds, $isAdmin);

        if ($onlyCase !== null) {
            $total = count($cases);
        }

        // The team's list links to the case alone: one the player replied to is decided as on "Player replied"
        if ($onlyCase !== null && ($cases[0] ?? null)?->hasPlayerReply() === true) {
            $tab = SuspiciousTimeQueueTab::Replied;
        }

        // Cases a moderator passed to the team ("Not sure", docs/features/moderation-escalation.md) - pending ones and
        // the player's replies: listed, marked, at the end of the page, only an admin decides them. "Needs verification"
        // keeps its order (a record, newest first) and only locks them
        $escalations = $direction !== null || $onlyCase !== null || $tab === SuspiciousTimeQueueTab::Replied || $tab === SuspiciousTimeQueueTab::Marked
            ? $this->getModerationEscalations->latestFor(EscalationSubject::TimeCase, [...$caseIds, ...array_keys($puzzleCardCases)])
            : [];

        if ($tab !== SuspiciousTimeQueueTab::Marked) {
            $cases = WithTheTeamLast::sort($cases, $escalations, static fn ($case): string => $case->caseId);
        }

        // The other people's times beside a time that is too slow, where somebody decides it
        $slowToDecide = static fn (SuspiciousTimeCaseCard $case): bool => $case->direction === SuspicionDirection::Slow && $case->isToBeDecided();
        $comparisons = $direction === SuspicionDirection::Slow || $tab === SuspiciousTimeQueueTab::Replied || $onlyCase !== null
            ? $this->getSuspiciousTimeComparisons->of(
                array_values(array_filter($cases, $slowToDecide)),
                array_values(array_filter($puzzleCardCases, $slowToDecide)),
                $isAdmin,
            )
            : ['cases' => [], 'puzzles' => []];

        return $this->render('admin/suspicious_times/queue.html.twig', [
            'tab' => $tab,
            'tabs' => SuspiciousTimeQueueTab::cases(),
            'counts' => $counts,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / $perPage)),
            'total' => $total,
            'puzzle_cards' => $puzzleCards,
            'import_cards' => $importCards,
            'only_import_batch' => $onlyImportBatch,
            'only_case' => $onlyCase,
            'puzzle_card_cases' => $puzzleCardCases,
            'cases' => $cases,
            'escalations' => $escalations,
            'comparisons' => $comparisons['cases'],
            'puzzle_comparisons' => $comparisons['puzzles'],
            'log' => $tab === SuspiciousTimeQueueTab::Log ? $this->getSuspiciousTimesOverview->log($page, $isAdmin) : [],
            'numbers' => $tab === SuspiciousTimeQueueTab::Numbers ? $this->getSuspiciousTimesOverview->numbers() : null,
            'reason_codes' => SuspiciousTimeReasonCode::cases(),
            'note_max_length' => self::NOTE_MAX_LENGTH,
        ]);
    }

    /**
     * Where an action sends the moderator back to: the tab and page the form was on - and the one import whose
     * cases were opened one by one, when the form was in that view.
     *
     * @return array{tab: string, page: null|int, import: null|string}
     */
    public static function returnParameters(Request $request): array
    {
        $tab = SuspiciousTimeQueueTab::tryFrom($request->request->getString('tab')) ?? SuspiciousTimeQueueTab::Fast;
        $page = max(1, $request->request->getInt('page', 1));

        $import = $request->request->getString('import');

        return [
            'tab' => $tab->value,
            'page' => $page > 1 ? $page : null,
            'import' => preg_match('/^' . self::ID_REQUIREMENT . '$/', $import) === 1 ? strtolower($import) : null,
        ];
    }

    /**
     * The note as the moderator typed it, or null when empty. False when it is too long.
     */
    public static function note(Request $request): null|false|string
    {
        $note = trim($request->request->getString('note'));

        if ($note === '') {
            return null;
        }

        return mb_strlen($note) > self::NOTE_MAX_LENGTH ? false : $note;
    }
}

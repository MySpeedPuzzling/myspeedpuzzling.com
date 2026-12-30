<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ModerationEscalation;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\SuspiciousTimeCase;
use SpeedPuzzling\Web\Exceptions\ModerationItemNotEscalatable;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\SuspiciousTimeCaseNotFound;
use SpeedPuzzling\Web\Message\EscalateModerationItem;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Repository\ModerationEscalationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxSuggestionRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\SuspiciousTimeCaseRepository;
use SpeedPuzzling\Web\Repository\SuspiciousTimeNoticeRepository;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxChangeRequests;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\TimeVerificationPrivacy;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Passes an item to the team (docs/features/moderation-escalation.md). Only an item that still waits for a decision,
 * not one with the team already, and only by a moderator - an admin decides it right away. A puzzle a competition
 * keeps secret is answered like an unknown one (moderators never see it).
 */
#[AsMessageHandler]
readonly final class EscalateModerationItemHandler
{
    public function __construct(
        private ModerationEscalationRepository $moderationEscalationRepository,
        private PlayerRepository $playerRepository,
        private PuzzleChangeRequestRepository $puzzleChangeRequestRepository,
        private PuzzleMergeRequestRepository $puzzleMergeRequestRepository,
        private PuzzleRepository $puzzleRepository,
        private PuzzleBoxSuggestionRepository $puzzleBoxSuggestionRepository,
        private PuzzleBoxChangeRequestRepository $puzzleBoxChangeRequestRepository,
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PuzzleBoxChangeRequests $puzzleBoxChangeRequests,
        private SuspiciousTimeCaseRepository $suspiciousTimeCaseRepository,
        private SuspiciousTimeNoticeRepository $suspiciousTimeNoticeRepository,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ModerationItemNotEscalatable
     * @throws PlayerNotFound
     * @throws PuzzleBoxChangeRequestNotFound
     * @throws PuzzleChangeRequestNotFound
     * @throws PuzzleMergeRequestNotFound
     * @throws PuzzleNotFound
     * @throws SuspiciousTimeCaseNotFound
     */
    public function __invoke(EscalateModerationItem $message): void
    {
        $moderator = $this->playerRepository->get($message->moderatorId);

        if ($moderator->isAdmin) {
            throw new ModerationItemNotEscalatable('An admin decides it - there is nobody to pass it to.');
        }

        $puzzleId = $this->waitingItemPuzzleId($message->subject, $message->subjectId, $moderator);

        if ($puzzleId !== null && $this->isPuzzleKeptSecret->byId($puzzleId)) {
            throw new PuzzleNotFound();
        }

        if ($this->moderationEscalationRepository->findOpen($message->subject, $message->subjectId) !== null) {
            throw new ModerationItemNotEscalatable('It is with the team already.');
        }

        $note = $message->note !== null ? trim($message->note) : null;

        $this->moderationEscalationRepository->save(new ModerationEscalation(
            id: Uuid::fromString($message->escalationId),
            subject: $message->subject,
            subjectId: Uuid::fromString(strtolower($message->subjectId)),
            escalatedBy: $moderator,
            escalatedAt: $this->clock->now(),
            note: $note !== '' ? $note : null,
        ));
    }

    /**
     * The puzzle of an item that still waits for a decision (null when it has none) - refused when it waits no more.
     *
     * @throws ModerationItemNotEscalatable
     * @throws SuspiciousTimeCaseNotFound
     */
    private function waitingItemPuzzleId(EscalationSubject $subject, string $subjectId, Player $moderator): null|string
    {
        switch ($subject) {
            case EscalationSubject::ChangeRequest:
                $changeRequest = $this->puzzleChangeRequestRepository->get($subjectId);

                if ($changeRequest->status !== PuzzleReportStatus::Pending) {
                    throw new ModerationItemNotEscalatable('It was decided meanwhile.');
                }

                return $changeRequest->puzzle->id->toString();

            case EscalationSubject::MergeRequest:
                $mergeRequest = $this->puzzleMergeRequestRepository->get($subjectId);

                if ($mergeRequest->status !== PuzzleReportStatus::Pending) {
                    throw new ModerationItemNotEscalatable('It was decided meanwhile.');
                }

                return $mergeRequest->sourcePuzzle?->id->toString();

            case EscalationSubject::PuzzleApproval:
                $puzzle = $this->puzzleRepository->get($subjectId);

                if ($puzzle->approved) {
                    throw new ModerationItemNotEscalatable('It was approved meanwhile.');
                }

                return $puzzle->id->toString();

            case EscalationSubject::PuzzleBox:
                $suggestion = $this->puzzleBoxSuggestionRepository->get($subjectId);

                if ($suggestion->isPending() === false) {
                    throw new ModerationItemNotEscalatable('It was decided meanwhile.');
                }

                foreach ($suggestion->puzzleIds as $puzzleId) {
                    if ($this->isPuzzleKeptSecret->byId($puzzleId)) {
                        throw new PuzzleNotFound();
                    }
                }

                return null;

            case EscalationSubject::PuzzleBoxChange:
                $boxChange = $this->puzzleBoxChangeRequestRepository->get($subjectId);

                if ($boxChange->isPending() === false) {
                    throw new ModerationItemNotEscalatable('It was decided meanwhile.');
                }

                $this->puzzleBoxChangeRequests->assertNothingSecret($boxChange, $this->puzzleBoxRepository->get($boxChange->puzzleBoxId->toString()));

                return null;

            case EscalationSubject::TimeCase:
                $case = $this->suspiciousTimeCaseRepository->get($subjectId);
                // A private player's time is for admins only - answered like an unknown case (TimeVerificationPrivacy)
                TimeVerificationPrivacy::assertShownTo($moderator, $case->time);

                // A pending case, or a marked one whose player waits for an answer (the "Player replied" tab)
                if ($case->isPending() === false && $this->hasPlayerReply($case) === false) {
                    throw new ModerationItemNotEscalatable('It was decided meanwhile.');
                }

                return $case->time->puzzle->id->toString();
        }
    }

    /**
     * A marked case on the "Player replied" tab: "The time is correct" without an answer, or an entry that changed.
     */
    private function hasPlayerReply(SuspiciousTimeCase $case): bool
    {
        if ($case->isMarked() === false) {
            return false;
        }

        if ($case->playerEditedAt !== null) {
            return true;
        }

        foreach ($this->suspiciousTimeNoticeRepository->findOfCase($case) as $notice) {
            if ($notice->isAbout($case) && $notice->isOpenReply()) {
                return true;
            }
        }

        return false;
    }
}

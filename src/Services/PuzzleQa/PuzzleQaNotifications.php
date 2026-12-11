<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleQa;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\PuzzleQaEntry;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\FeedSettingsRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\NotificationType;

/**
 * The bell rows of puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications"), no actor - the text is
 * built when it is read:
 * - PuzzleQuestionAsked: one per routed player and question, never reopened (the routing decided who - eligibility,
 *   blocks, switches and caps are its rules);
 * - PuzzleQuestionAnswered: one per question for the asker, reopened by every answer - never for a shadowed answer (the
 *   asker blocks its author), a block either way, the asker's own answer, "Answers to my questions" off or the flag off
 *   for the asker;
 * - PuzzleAnswerHelpful: the asker marked the reader's answer - one per answer ever, in-app only.
 */
readonly final class PuzzleQaNotifications
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private NotificationRepository $notificationRepository,
        private FeedSettingsRepository $feedSettingsRepository,
        private GetUserBlocks $getUserBlocks,
        private PuzzleQaFeature $puzzleQaFeature,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $receiverIds
     */
    public function asked(PuzzleQaEntry $question, array $receiverIds): void
    {
        $now = $this->clock->now();

        foreach ($receiverIds as $receiverId) {
            if ($this->notificationRepository->findForPuzzleQaEntry($receiverId, NotificationType::PuzzleQuestionAsked, $question->id->toString()) !== null) {
                continue;
            }

            $this->write($receiverId, NotificationType::PuzzleQuestionAsked, $question, $now);
        }
    }

    public function answered(PuzzleQaEntry $question, PuzzleQaEntry $answer): void
    {
        $asker = $question->player;
        $author = $answer->player;

        if ($asker === null || $author === null || $asker->id->equals($author->id)) {
            return;
        }

        $askerId = $asker->id->toString();
        $authorId = $author->id->toString();

        // Shadowed, or blocked the other way: nobody is told (the blocked side must not be able to tell)
        if ($this->getUserBlocks->blockedEitherWay($authorId, [$askerId]) !== []) {
            return;
        }

        if ($this->puzzleQaFeature->isOnFor($asker->isAdmin) === false) {
            return;
        }

        if (($this->feedSettingsRepository->find($askerId)->notifyQuestionAnswers ?? true) === false) {
            return;
        }

        $now = $this->clock->now();
        $existing = $this->notificationRepository->findForPuzzleQaEntry($askerId, NotificationType::PuzzleQuestionAnswered, $question->id->toString());

        if ($existing !== null) {
            $existing->happenedAgain($now);

            return;
        }

        $this->write($askerId, NotificationType::PuzzleQuestionAnswered, $question, $now);
    }

    public function markedHelpful(PuzzleQaEntry $answer, string $askerId): void
    {
        $author = $answer->player;

        if ($author === null || $author->id->toString() === strtolower($askerId)) {
            return;
        }

        $authorId = $author->id->toString();

        if ($this->getUserBlocks->blockedEitherWay($authorId, [$askerId]) !== []) {
            return;
        }

        if ($this->puzzleQaFeature->isOnFor($author->isAdmin) === false) {
            return;
        }

        if ($this->notificationRepository->findForPuzzleQaEntry($authorId, NotificationType::PuzzleAnswerHelpful, $answer->id->toString()) !== null) {
            return;
        }

        $this->write($authorId, NotificationType::PuzzleAnswerHelpful, $answer, $this->clock->now());
    }

    private function write(string $receiverId, NotificationType $type, PuzzleQaEntry $entry, DateTimeImmutable $now): void
    {
        $this->notificationRepository->save(new Notification(
            id: Uuid::uuid7(),
            player: $this->playerRepository->get($receiverId),
            type: $type,
            notifiedAt: $now,
            targetPuzzleQaEntry: $entry,
        ));
    }
}

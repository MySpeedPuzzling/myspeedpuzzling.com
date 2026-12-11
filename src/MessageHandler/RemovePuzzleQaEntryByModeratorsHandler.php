<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ModerationAction;
use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Message\RemovePuzzleQaEntryByModerators;
use SpeedPuzzling\Web\Repository\ModerationActionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Value\ModerationActionType;
use SpeedPuzzling\Web\Value\PuzzleQaDeletedBy;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Remove" by an admin (docs/features/home-feed/phase-5-puzzle-qa.md D-moderators): a soft delete by the moderators - the
 * 30-day retention applies - and a line on the author's moderation history. Only admins (checked here too).
 */
#[AsMessageHandler]
readonly final class RemovePuzzleQaEntryByModeratorsHandler
{
    public function __construct(
        private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        private PlayerRepository $playerRepository,
        private ModerationActionRepository $moderationActionRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RemovePuzzleQaEntryByModerators $message): void
    {
        $admin = $this->playerRepository->get($message->adminId);

        if ($admin->isAdmin === false) {
            throw new PuzzleQaNotWritable();
        }

        $entry = $this->puzzleQaEntryRepository->get($message->entryId);

        if ($entry->deletedBy === PuzzleQaDeletedBy::Moderator) {
            return;
        }

        $now = $this->clock->now();

        if ($entry->isDeleted() === false) {
            $entry->delete(PuzzleQaDeletedBy::Moderator, $now);
        }

        if ($entry->player === null) {
            return;
        }

        $this->moderationActionRepository->save(new ModerationAction(
            id: Uuid::uuid7(),
            targetPlayer: $entry->player,
            admin: $admin,
            actionType: ModerationActionType::PuzzleQaEntryRemoved,
            performedAt: $now,
            reason: trim(sprintf('Puzzle %s, %s %s.%s', $entry->puzzle->id->toString(), $entry->kind->value, $entry->id->toString(), $message->reportId !== null ? ' Report ' . $message->reportId . '.' : '')),
        ));
    }
}

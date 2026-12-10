<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Exceptions\PuzzleQaRefused;
use SpeedPuzzling\Web\Message\EditPuzzleQaEntry;
use SpeedPuzzling\Web\Query\GetPuzzleQaWriteContext;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaWriteGate;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The author changes their entry (docs/features/home-feed/phase-5-puzzle-qa.md "Edits, deletes, retention"): a question
 * until its first answer shown to the asker, an answer for 15 minutes, a tip any time (a changed tip needs a solve again).
 */
#[AsMessageHandler]
readonly final class EditPuzzleQaEntryHandler
{
    public function __construct(
        private PuzzleQaWriteGate $gate,
        private GetPuzzleQaWriteContext $context,
        private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(EditPuzzleQaEntry $message): void
    {
        $entry = $this->puzzleQaEntryRepository->get($message->entryId);

        if ($entry->isWrittenBy($message->playerId) === false || $entry->isDeleted()) {
            throw new PuzzleQaNotWritable();
        }

        $author = $this->gate->writer($message->playerId, $entry->puzzle->id->toString());
        $now = $this->clock->now();
        $hasAnswer = $entry->kind === PuzzleQaKind::Question && $this->context->questionHasAnswer($entry->id->toString());

        if ($entry->isEditableAt($now, $hasAnswer) === false) {
            throw new PuzzleQaRefused('puzzle_qa.error.not_editable');
        }

        $text = $this->gate->text($message->text, $entry->kind);
        $language = $message->language !== null && $entry->kind !== PuzzleQaKind::Answer
            ? $this->gate->language($message->language, $author)
            : null;

        if ($entry->kind === PuzzleQaKind::Tip) {
            $this->gate->solved($message->playerId, $entry->puzzle->id->toString());
        }

        $entry->edit($text, $language, $now);
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleQaEntry;
use SpeedPuzzling\Web\Exceptions\PuzzleQaNotWritable;
use SpeedPuzzling\Web\Message\AnswerPuzzleQuestion;
use SpeedPuzzling\Web\Query\GetPuzzleQaWriteContext;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaNotifications;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaWriteGate;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An answer under a question (docs/features/home-feed/phase-5-puzzle-qa.md "Who may write"): anyone signed in but the
 * asker, on a live question they are shown, on an open puzzle. It takes the question's language and puzzle. An answer by
 * somebody the asker blocks is accepted the same way and told to nobody (the shadow rule).
 */
#[AsMessageHandler]
readonly final class AnswerPuzzleQuestionHandler
{
    public function __construct(
        private PuzzleQaWriteGate $gate,
        private GetPuzzleQaWriteContext $context,
        private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        private PuzzleQaNotifications $notifications,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(AnswerPuzzleQuestion $message): void
    {
        $answerable = $this->context->answerableQuestion($message->questionId, $message->playerId)
            ?? throw new PuzzleQaNotWritable();
        $author = $this->gate->writer($message->playerId, $answerable['puzzle_id']);
        $text = $this->gate->text($message->text, PuzzleQaKind::Answer);
        $question = $this->puzzleQaEntryRepository->get($message->questionId);

        $answer = new PuzzleQaEntry(
            id: Uuid::fromString($message->entryId),
            kind: PuzzleQaKind::Answer,
            puzzle: $question->puzzle,
            player: $author,
            language: $question->language,
            content: $text->value,
            createdAt: $this->clock->now(),
            question: $question,
        );

        $this->puzzleQaEntryRepository->save($answer);
        $this->notifications->answered($question, $answer);
    }
}

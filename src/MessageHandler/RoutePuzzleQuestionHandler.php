<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RoutePuzzleQuestion;
use SpeedPuzzling\Web\Query\GetPuzzleQaWriteContext;
use SpeedPuzzling\Web\Repository\PuzzleQaEntryRepository;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaNotifications;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaRouting;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * One routing wave of a question (docs/features/home-feed/phase-5-puzzle-qa.md "Waves"). Wave 1 runs at ask time, in its
 * own transaction right after the question committed (the controller's second dispatch, not routed); it stamps
 * `routed_at` (also with nobody to ask) and, when anybody was asked, schedules wave 2 in 24 hours on `async`. Wave 2 asks
 * up to 5 more only while the question still has no answer its asker is shown - at most 10 per question, ever. Every
 * wave checks the question again (deleted, too old, its puzzle closed - candidatesFor() then finds nobody).
 */
#[AsMessageHandler]
readonly final class RoutePuzzleQuestionHandler
{
    public function __construct(
        private PuzzleQaEntryRepository $puzzleQaEntryRepository,
        private PuzzleQaRouting $routing,
        private PuzzleQaNotifications $notifications,
        private GetPuzzleQaWriteContext $context,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RoutePuzzleQuestion $message): void
    {
        $question = $this->puzzleQaEntryRepository->get($message->questionId);
        $now = $this->clock->now();

        if ($question->kind !== PuzzleQaKind::Question) {
            return;
        }

        $tooOld = $question->createdAt < $now->modify('-' . PuzzleQaRouting::ROUTABLE_DAYS . ' days');
        $answered = $message->wave > 1 && $this->context->questionHasAnswer($question->id->toString());
        $asked = [];

        if ($question->isDeleted() === false && $tooOld === false && $answered === false) {
            $room = min(PuzzleQaRouting::WAVE_SIZE, PuzzleQaRouting::MAX_ASKS_PER_QUESTION - $this->routing->askedCount($question->id->toString()));

            foreach ($this->routing->candidatesFor($question->id->toString(), $room) as $receiverId) {
                if ($this->routing->recordAsk($question->id->toString(), $receiverId, $message->wave)) {
                    $asked[] = $receiverId;
                }
            }
        }

        $this->notifications->asked($question, $asked);

        if ($message->wave === 1) {
            $question->routed($now);

            if ($asked !== []) {
                $this->messageBus->dispatch(new RoutePuzzleQuestion($question->id->toString(), 2), [
                    new DelayStamp(PuzzleQaRouting::WAVE_2_DELAY_HOURS * 3600 * 1000),
                    new TransportNamesStamp(['async']),
                ]);
            }
        }
    }
}

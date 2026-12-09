<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\RecordResultInFeed;
use SpeedPuzzling\Web\Repository\FeedEventRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\HomeFeed\FeedResultRows;
use SpeedPuzzling\Web\Message\NotifyFasterThanYou;
use SpeedPuzzling\Web\Value\PuzzlingType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * A saved result becomes a `finish` row of Home's feed (docs/features/home-feed/phase-2-feed.md "Write path"), with its
 * facts and weight worked out now. Idempotent by the dedupe key; a result deleted before this ran leaves nothing.
 */
#[AsMessageHandler]
readonly final class RecordResultInFeedHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private FeedEventRepository $feedEventRepository,
        private FeedResultRows $feedResultRows,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(RecordResultInFeed $message): void
    {
        try {
            $solvingTime = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId);
        } catch (PuzzleSolvingTimeNotFound) {
            return;
        }

        if ($this->feedResultRows->belongsInFeed($solvingTime) === false) {
            return;
        }

        if ($this->feedEventRepository->findByDedupeKey(FeedResultRows::dedupeKey($message->solvingTimeId)) !== null) {
            return;
        }

        $this->feedEventRepository->save($this->feedResultRows->create($solvingTime));

        // "Someone was faster than you" (docs/features/home-feed/phase-3-reactions-share.md): live finishes only - the
        // backfill and the edit refresh never notify. An hour later, checked again then; a solo timed finish only
        if ($solvingTime->secondsToSolve !== null && $solvingTime->puzzlingType === PuzzlingType::Solo && $solvingTime->player !== null) {
            $this->messageBus->dispatch(
                new NotifyFasterThanYou($message->solvingTimeId, $solvingTime->secondsToSolve, $solvingTime->puzzle->id->toString()),
                [new DelayStamp(NotifyFasterThanYouHandler::DELAY_MINUTES * 60 * 1000)],
            );
        }
    }
}

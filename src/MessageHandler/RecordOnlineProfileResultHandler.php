<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineProfileResult;
use SpeedPuzzling\Web\Message\RecordOnlineProfileResult;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineProfileResultRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The one writer of OnlineProfileResult: one row per official entry of a round, overwritten with what happened last.
 */
#[AsMessageHandler]
readonly final class RecordOnlineProfileResultHandler
{
    public function __construct(
        private OnlineProfileResultRepository $repository,
        private CompetitionRoundRepository $roundRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordOnlineProfileResult $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $now = $this->clock->now();
        $link = $this->repository->ofEntry($message->roundId, $message->entryRef);

        if ($link === null) {
            $this->repository->save(new OnlineProfileResult(
                id: Uuid::uuid7(),
                round: $this->roundRepository->get($message->roundId),
                entryRef: $message->entryRef,
                player: $player,
                timeId: Uuid::fromString($message->timeId),
                status: $message->status,
                updatedAt: $now,
                reason: $message->reason,
                seconds: $message->seconds,
                piecesPlaced: $message->piecesPlaced,
                firstTry: $message->firstTry,
                photoPath: $message->photoPath,
                revealsAt: $message->revealsAt,
                fingerprint: $message->fingerprint,
                photosPublic: $message->photosPublic,
            ));

            return;
        }

        $link->record(
            $player,
            Uuid::fromString($message->timeId),
            $message->status,
            $now,
            $message->reason,
            $message->seconds,
            $message->piecesPlaced,
            $message->firstTry,
            $message->photoPath,
            $message->revealsAt,
            $message->fingerprint,
            $message->photosPublic,
        );
    }
}

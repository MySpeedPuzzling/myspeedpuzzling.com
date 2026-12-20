<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\UnofficialResultRefused;
use SpeedPuzzling\Web\Message\RecordUnofficialResult;
use SpeedPuzzling\Web\Message\SendUnofficialResult;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultPhotos;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Send your time" (docs/features/online-competitions/venue-parts.md §5 "Steps of the absent one"), outside any
 * transaction (SendUnofficialResult is HandledOutsideTransaction), the shape of AddEventPhoto:
 * 1. a photo is checked, converted to a plain JPEG and written to object storage (UnofficialResultPhotos::store()) -
 *    the slow part, without the event's participants lock and without a transaction;
 * 2. RecordUnofficialResult checks every rule and writes the row under the lock, in its own transaction;
 * 3. when that throws - a refusal, or the commit failing - the object written in 1. is deleted again and the exception
 *    goes on: no photo stays that no row holds. (A process that dies between 1. and 3. leaves one: the daily
 *    PruneUnofficialResults sweeps objects no row references.)
 */
#[AsMessageHandler]
readonly final class SendUnofficialResultHandler
{
    public function __construct(
        private UnofficialResultPhotos $photos,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws UnofficialResultRefused
     */
    public function __invoke(SendUnofficialResult $message): void
    {
        $photoPath = $message->photo !== null ? $this->photos->store($message->roundId, $message->photo) : null;

        try {
            $this->messageBus->dispatch(new RecordUnofficialResult(
                resultId: $message->resultId,
                venueId: $message->venueId,
                competitionId: $message->competitionId,
                roundId: $message->roundId,
                passcode: $message->passcode,
                playerId: $message->playerId,
                senderKey: $message->senderKey,
                names: $message->names,
                seconds: $message->seconds,
                piecesPlaced: $message->piecesPlaced,
                note: $message->note,
                photoPath: $photoPath,
            ));
        } catch (\Throwable $notRecorded) {
            if ($photoPath !== null) {
                $this->photos->delete([$photoPath]);
            }

            throw $notRecorded;
        }
    }
}

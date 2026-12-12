<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\HiddenResultNotFound;
use SpeedPuzzling\Web\Exceptions\HiddenResultRefused;
use SpeedPuzzling\Web\Exceptions\InvalidPiecesPlaced;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\SuspiciousPpm;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTypedTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedTotalTimeWithinLimit;
use SpeedPuzzling\Web\Message\AddPuzzleTracking;
use SpeedPuzzling\Web\Message\EditHiddenResult;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\HiddenResults\ApiHiddenResultCheck;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * docs/features/hidden-results.md §17: new values for a waiting result, refused where the save would refuse them - the
 * add message the release would dispatch with the new values goes through the public save's own checks
 * (ApiHiddenResultCheck::assertSavable(): the puzzle, the people, the unfinished rules, first try via FirstTryAssessor,
 * PPM < 100), then a waiting first try of the same puzzle among the tracker's other rows. Nothing is written before
 * every check passed. The moment and the status stay (HiddenResult::changeValues()).
 */
#[AsMessageHandler]
readonly final class EditHiddenResultHandler
{
    public function __construct(
        private HiddenResultRepository $hiddenResultRepository,
        private ApiHiddenResultCheck $check,
    ) {
    }

    /**
     * @throws HiddenResultNotFound somebody else's, gone, or a stored form this code can not read
     * @throws HiddenResultRefused
     * @throws PuzzleNotFound
     * @throws PuzzleNotRevealedYet
     * @throws PlayerNotFound
     * @throws CanNotAssembleEmptyGroup
     * @throws CompetitionRoundNotFound
     * @throws UnfinishedResultNeedsTimeLimit
     * @throws UnfinishedResultNeedsTypedTimeLimit
     * @throws InvalidPiecesPlaced
     * @throws UnfinishedTotalTimeWithinLimit
     * @throws FirstTryAlreadyTaken
     * @throws SuspiciousPpm
     */
    public function __invoke(EditHiddenResult $message): void
    {
        $hiddenResult = $this->hiddenResultRepository->getTrackedBy($message->hiddenResultId, $message->playerId);
        $payload = $hiddenResult->readablePayload() ?? throw new HiddenResultNotFound();
        $playerId = $hiddenResult->player->id->toString();
        $puzzleId = $hiddenResult->puzzle->id->toString();

        $edited = $payload->withValues(
            time: $message->time,
            piecesPlaced: $message->piecesPlaced,
            finishedAt: $message->finishedAt,
            comment: $message->comment !== null && trim($message->comment) !== '' ? $message->comment : null,
            firstAttempt: $message->firstAttempt,
            unboxed: $message->unboxed,
        );

        if ($edited->kind !== HiddenResultKind::Relax) {
            $addMessage = ReleaseHiddenResultHandler::addMessage(
                $hiddenResult->id->toString(),
                $hiddenResult->player->userId ?? '',
                $puzzleId,
                $edited,
                null,
            );
            assert(!$addMessage instanceof AddPuzzleTracking);

            $this->check->assertSavable($addMessage, $playerId);
        }

        if ($edited->firstAttempt) {
            foreach ($this->hiddenResultRepository->trackedBy($playerId) as $other) {
                if (
                    $other->id->equals($hiddenResult->id) === false
                    && $other->puzzle->id->equals($hiddenResult->puzzle->id)
                    && $other->readablePayload()?->firstAttempt === true
                ) {
                    throw new HiddenResultRefused(HiddenResultRefused::FIRST_TRY_WAITING);
                }
            }
        }

        $hiddenResult->changeValues($edited);
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Exceptions\CanNotModifyOtherPlayersTime;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Message\EditPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EditUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Value\ApiFinishDay;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Security\ApiUser;
use SpeedPuzzling\Web\Services\Api\SolvingTimeEventLinkResolver;
use SpeedPuzzling\Web\Services\PuzzlersGrouping;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use SpeedPuzzling\Web\Value\UnfinishedFinishEstimate;

/**
 * @implements ProcessorInterface<UpdateSolvingTimeInput, SolvingTimeResponse>
 */
final readonly class UpdateSolvingTimeProcessor implements ProcessorInterface
{
    public function __construct(
        private Security $security,
        private MessageBusInterface $messageBus,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private SolvingTimeEventLinkResolver $eventLinkResolver,
        private PuzzlersGrouping $puzzlersGrouping,
    ) {
    }

    /**
     * @param UpdateSolvingTimeInput $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): SolvingTimeResponse
    {
        $user = $this->security->getUser();
        assert($user instanceof ApiUser);

        $player = $user->getPlayer();

        /** @var string $timeId */
        $timeId = $uriVariables['timeId'];

        // Validate here so an invalid/unknown id surfaces as 404/403 instead of a wrapped 500 from the handler
        $solvingTime = $this->puzzleSolvingTimeRepository->get($timeId);

        if ($solvingTime->canBeModifiedBy($player) === false) {
            throw new CanNotModifyOtherPlayersTime();
        }

        // The handler resolves the player by its user_id identity (and creates one when missing),
        // so passing the player uuid here would attribute the edit to a phantom player
        $userId = $player->userId;

        if ($userId === null) {
            throw new AccessDeniedHttpException('Player account has no linked user login.');
        }

        // The calendar day as the client wrote it, stored at midnight UTC like the add-result form - an offset only says
        // which day it is there, never moves it (ApiFinishDay, docs/features/time-and-clock/STATUS.md, Jan's answer 6)
        // Left out, the stored day stays; null removes it
        $finishedAt = $data->wasSent('finishedAt') ? null : $solvingTime->finishedAt;

        if ($data->wasSent('finishedAt') && $data->finishedAt !== null) {
            $finishedAt = ApiFinishDay::fromInput($data->finishedAt)
                ?? throw new UnprocessableEntityHttpException('finished_at must be a date (2026-02-02) or a date-time (2026-02-02T21:30:00-06:00).');
        }

        // The handler passes the message's link straight to PuzzleSolvingTime::modify(), which assigns it
        // unconditionally - so without competition_id and series_id the current link is carried through exactly:
        // an explicit competition as competitionId, a series pick as seriesId (as competitionId it would turn into an
        // explicit link to the edition found for it). Ids sent are checked here: 404 / 422 before anything is saved
        $eventLink = $this->eventLinkResolver->forUpdate($solvingTime, $data->competitionId, $data->seriesId);

        // An unfinished competition result (docs/features/competitions-management/unfinished-results-plan.md, step 4):
        // pieces_placed saves it unfinished, time = the optional total. An unfinished result sent without either keeps its
        // pieces and total - a client that does not know the field (it reads a null time) never turns it into a relax
        // solve; one sent a time becomes a finished result
        $sentTime = $data->wasSent('time') ? $data->time : null;
        $staysUnfinished = $data->piecesPlaced !== null || ($solvingTime->isUnfinished() && $sentTime === null);
        $piecesPlaced = $data->piecesPlaced ?? $solvingTime->piecesPlaced;

        // What the request leaves out stays as it is stored, a null that was sent is a change (Jan, 2026-12-28)
        $keepsTime = $data->wasSent('time') === false
            || ($sentTime === null && $data->piecesPlaced === null && $solvingTime->isUnfinished());
        $time = $keepsTime ? self::storedTime($solvingTime, $staysUnfinished) : $sentTime;
        $comment = $data->wasSent('comment') ? $data->comment : $solvingTime->comment;
        $unboxed = $data->wasSent('unboxed') ? $data->unboxed : $solvingTime->unboxed;
        $groupPlayers = $data->wasSent('groupPlayers') ? $data->groupPlayers : $this->puzzlersGrouping->inputsOf($solvingTime);

        // A result without a time never carries the first try (first-try-integrity.md): taken away, the tag goes with it
        $losesItsTime = $staysUnfinished === false && $time === null && $solvingTime->secondsToSolve !== null;
        $firstAttempt = $data->wasSent('firstAttempt') ? $data->firstAttempt : $solvingTime->firstAttempt && $losesItsTime === false;

        try {
            $this->messageBus->dispatch($staysUnfinished && $piecesPlaced !== null
                ? new EditUnfinishedPuzzleSolvingTime(
                    currentUserId: $userId,
                    puzzleSolvingTimeId: $timeId,
                    competitionId: $eventLink?->competitionId(),
                    piecesPlaced: $piecesPlaced,
                    totalTime: $time,
                    comment: $comment,
                    groupPlayers: $groupPlayers,
                    finishedAt: $finishedAt,
                    finishedPuzzlesPhoto: null,
                    firstAttempt: $firstAttempt,
                    unboxed: $unboxed,
                    seriesId: $eventLink?->seriesId(),
                    timeLimitMinutes: $data->timeLimitMinutes,
                )
                : new EditPuzzleSolvingTime(
                    currentUserId: $userId,
                    puzzleSolvingTimeId: $timeId,
                    competitionId: $eventLink?->competitionId(),
                    time: $time,
                    comment: $comment,
                    groupPlayers: $groupPlayers,
                    finishedAt: $finishedAt,
                    finishedPuzzlesPhoto: null,
                    firstAttempt: $firstAttempt,
                    unboxed: $unboxed,
                    seriesId: $eventLink?->seriesId(),
                    // The stored row says it, never the request
                    endsUnfinishedResult: $solvingTime->isUnfinished(),
                ),);
        } catch (HandlerFailedException $exception) {
            // The handler decides the first-try rules (docs/features/first-try-integrity.md)
            if ($exception->getPrevious() instanceof FirstTryAlreadyTaken) {
                throw FirstTryConflictResponse::from($exception->getPrevious(), $player->id->toString());
            }

            // An unfinished result the rule refuses (no round with a limit, pieces, total within the limit): 422
            throw UnfinishedResultViolation::from($exception->getPrevious()) ?? $exception;
        }

        // The event link as saved: the handler finds a series pick's edition again and derives the round (P18)
        $solvingTime = $this->puzzleSolvingTimeRepository->get($timeId);

        return new SolvingTimeResponse(
            timeId: $timeId,
            puzzleId: $solvingTime->puzzle->id->toString(),
            timeSeconds: null,
            finishedAt: $finishedAt?->format('c'),
            firstAttempt: $solvingTime->firstAttempt,
            unboxed: $solvingTime->unboxed,
            comment: $solvingTime->comment,
            roundId: $solvingTime->competitionRound?->id->toString(),
            competitionId: $solvingTime->competition?->id->toString(),
            seriesId: ($solvingTime->competitionSeries ?? $solvingTime->competition?->series)?->id->toString(),
            datePrecision: $solvingTime->datePrecision()->value,
            piecesPlaced: $solvingTime->piecesPlaced,
            finishedLaterSeconds: $solvingTime->finishedLaterSeconds,
            timeLimitSeconds: $solvingTime->timeLimitSeconds,
            estimatedFinishLowSeconds: UnfinishedFinishEstimate::forResult($solvingTime->piecesPlaced, $solvingTime->puzzle->piecesCount, $solvingTime->placedInSeconds(), $solvingTime->finishedLaterSeconds)?->lowSeconds,
            estimatedFinishHighSeconds: UnfinishedFinishEstimate::forResult($solvingTime->piecesPlaced, $solvingTime->puzzle->piecesCount, $solvingTime->placedInSeconds(), $solvingTime->finishedLaterSeconds)?->highSeconds,
            keptGoingSeconds: $solvingTime->keptGoingSeconds,
        );
    }

    /**
     * The stored time as the request would send it: the total of an unfinished result, else the time to solve. A finished
     * result that becomes unfinished has no total - its time was never one.
     */
    private static function storedTime(PuzzleSolvingTime $solvingTime, bool $staysUnfinished): null|string
    {
        $seconds = match (true) {
            $solvingTime->isUnfinished() => $solvingTime->finishedLaterSeconds,
            $staysUnfinished => null,
            default => $solvingTime->secondsToSolve,
        };

        return (new SolvingTime($seconds))->toTimeString();
    }
}

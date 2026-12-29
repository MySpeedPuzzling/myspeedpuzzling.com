<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\HiddenResult;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\HiddenResultAlreadySaved;
use SpeedPuzzling\Web\Message\SaveHiddenResult;
use SpeedPuzzling\Web\MessageHandler\ReleaseHiddenResultHandler;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\HiddenResults\ApiHiddenResultCheck;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Exceptions\SolvingTimeAlreadySaved;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdReused;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\RecordDuplicatePrevention;
use SpeedPuzzling\Web\Query\GetGroupShownPrediction;
use SpeedPuzzling\Web\Query\GetSolvingTimePrediction;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Security\ApiUser;
use SpeedPuzzling\Web\Services\Api\ApiTokenOwner;
use SpeedPuzzling\Web\Services\Api\SolvingTimeEventLinkResolver;
use SpeedPuzzling\Web\Value\ApiFinishDay;
use SpeedPuzzling\Web\Value\DuplicatePreventionKind;
use SpeedPuzzling\Web\Value\SolveDate;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use DateTimeImmutable;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use SpeedPuzzling\Web\Value\UnfinishedFinishEstimate;

/**
 * @implements ProcessorInterface<CreateSolvingTimeInput, SolvingTimeResponse>
 */
final readonly class CreateSolvingTimeProcessor implements ProcessorInterface
{
    // Fixed forever: the result id of a retried request is derived from it (Idempotency-Key)
    private const string IDEMPOTENCY_NAMESPACE = 'c3974c43-89ac-4376-a76b-2818d7be9817';

    /** The hide fields as the serializer reads them (snake_case, and the docs' camelCase) */
    private const array HIDE_FIELDS = ['hidden_until', 'hiddenUntil', 'hidden_until_round_id', 'hiddenUntilRoundId'];

    public function __construct(
        private Security $security,
        private MessageBusInterface $messageBus,
        private ApiTokenOwner $tokenOwner,
        private GetSolvingTimePrediction $getSolvingTimePrediction,
        private GetGroupShownPrediction $getGroupShownPrediction,
        private RequestStack $requestStack,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private SolvingTimeEventLinkResolver $eventLinkResolver,
        private ApiHiddenResultCheck $hiddenResultCheck,
        private HiddenResultRepository $hiddenResultRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param CreateSolvingTimeInput $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): SolvingTimeResponse
    {
        $user = $this->security->getUser();
        assert($user instanceof ApiUser);

        // The handler resolves the player by its user_id identity (and creates one when missing),
        // so passing the player uuid here would attribute the time to a phantom player
        $userId = $user->getPlayer()->userId;

        if ($userId === null) {
            throw new AccessDeniedHttpException('Player account has no linked user login.');
        }

        $playerId = $user->getPlayer()->id->toString();
        $hidden = $data->hiddenUntil !== null || $data->hiddenUntilRoundId !== null;

        // Unknown keys are dropped by the serializer - a client who misspelled hidden_until would have its result
        // published at once. Anything that reads like a hide field and is not one of ours is refused instead
        $this->refuseMisspelledHideFields();

        $timeId = $this->timeId($playerId);

        // The optional round, competition and series, checked here so an unknown id or one of an event that is not
        // publicly visible surfaces as 404 and ids that disagree as 422 - before anything is saved
        $eventLink = $this->eventLinkResolver->forCreate($data->roundId, $data->competitionId, $data->seriesId);

        // The calendar day as the client wrote it, stored at midnight UTC like the add-result form - an offset only says
        // which day it is there, never moves it (ApiFinishDay, docs/features/time-and-clock/STATUS.md, Jan's answer 6)
        $finishedAt = null;

        if ($data->finishedAt !== null) {
            $finishedAt = ApiFinishDay::fromInput($data->finishedAt)
                ?? throw new UnprocessableEntityHttpException('finished_at must be a date (2026-02-02) or a date-time (2026-02-02T21:30:00-06:00).');
        }

        // No day sent: today where the player is, like the add form (docs/features/player-timezone.md). A result of an event
        // stays without one - it may be of long ago; a hidden one is added at its release, so it gets the day now even then
        if ($finishedAt === null && ($eventLink === null || $hidden)) {
            $finishedAt = $this->ownDay($timeId, $user->getPlayer());
        }

        $addMessage = $data->piecesPlaced !== null
                // An unfinished competition result: its own message, the time (when sent) is the total
                // (docs/features/competitions-management/unfinished-results-plan.md, step 4)
                ? new AddUnfinishedPuzzleSolvingTime(
                    timeId: $timeId,
                    userId: $userId,
                    puzzleId: $data->puzzleId,
                    competitionId: $eventLink?->competitionId(),
                    piecesPlaced: $data->piecesPlaced,
                    totalTime: trim($data->time) !== '' ? $data->time : null,
                    comment: $data->comment,
                    finishedPuzzlesPhoto: null,
                    groupPlayers: $data->groupPlayers,
                    finishedAt: $finishedAt,
                    firstAttempt: $data->firstAttempt,
                    unboxed: $data->unboxed,
                    roundId: $data->roundId,
                    createdVia: SolvingTimeSource::Api,
                    seriesId: $eventLink?->seriesId(),
                    timeLimitMinutes: $data->timeLimitMinutes,
                )
                : new AddPuzzleSolvingTime(
                    timeId: $timeId,
                    userId: $userId,
                    puzzleId: $data->puzzleId,
                    // Only without a round: the handler derives the round's competition
                    competitionId: $eventLink?->competitionId(),
                    time: $data->time,
                    comment: $data->comment,
                    finishedPuzzlesPhoto: null,
                    groupPlayers: $data->groupPlayers,
                    finishedAt: $finishedAt,
                    firstAttempt: $data->firstAttempt,
                    unboxed: $data->unboxed,
                    roundId: $data->roundId,
                    createdVia: SolvingTimeSource::Api,
                    seriesId: $eventLink?->seriesId(),
                );

        // "Don't show this result yet" (docs/features/hidden-results.md §4): the same add message, kept as a waiting row
        if ($hidden) {
            return $this->createHidden($data, $addMessage, $timeId, $user->getPlayer());
        }

        // An Idempotency-Key of a result still waiting to be shown, sent without hidden_until: another result - never
        // the hidden one published (the add would save it under the waiting row's id)
        if ($this->idempotencyKey() !== '' && $this->hiddenResultRepository->find($timeId->toString()) !== null) {
            throw new IdempotencyKeyReused(new SolvingTimeIdReused());
        }

        try {
            $this->messageBus->dispatch($addMessage);
        } catch (HandlerFailedException $exception) {
            // The handler decides the first-try rules (docs/features/first-try-integrity.md)
            if ($exception->getPrevious() instanceof FirstTryAlreadyTaken) {
                throw FirstTryConflictResponse::from($exception->getPrevious(), $playerId);
            }

            // A retry (same Idempotency-Key) or the same request sent again within seconds: nothing was created,
            // the client gets the saved result exactly as the first request did (docs/features/duplicate-results.md)
            if ($exception->getPrevious() instanceof SolvingTimeAlreadySaved) {
                return $this->answerResend($exception->getPrevious(), $playerId);
            }

            // The key of an earlier request with another puzzle, time or day - no retry, so no answer from it
            if ($exception->getPrevious() instanceof SolvingTimeIdReused) {
                throw new IdempotencyKeyReused($exception->getPrevious());
            }

            // An unfinished result the rule refuses (no round with a limit, pieces, total within the limit): 422
            throw UnfinishedResultViolation::from($exception->getPrevious()) ?? $exception;
        }

        // The same parser the handler stores from (SolvingTime::fromUserInput);
        // the input regex guarantees the HH:MM:SS / MM:SS shape it asserts. An unfinished result has no time to solve
        $timeSeconds = $data->piecesPlaced === null ? SolvingTime::fromUserInput($data->time)->seconds : null;

        // The event link as saved: the handler finds a series pick's edition and the round (P18)
        $solvingTime = $this->puzzleSolvingTimeRepository->get($timeId->toString());

        return new SolvingTimeResponse(
            timeId: $timeId->toString(),
            puzzleId: $data->puzzleId,
            timeSeconds: $timeSeconds,
            finishedAt: $finishedAt?->format('c'),
            firstAttempt: $data->firstAttempt,
            unboxed: $data->unboxed,
            comment: $data->comment,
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
            prediction: $this->predictionBefore($data->groupPlayers !== [], $timeSeconds, $timeId->toString(), $data->puzzleId),
        );
    }

    /**
     * The player's today - or, for a retry (Idempotency-Key), the day its first request was saved with: sent again after
     * midnight it is still the same result.
     */
    private function ownDay(UuidInterface $timeId, Player $player): null|DateTimeImmutable
    {
        if ($this->idempotencyKey() !== '') {
            $saved = $this->puzzleSolvingTimeRepository->findById($timeId);

            if ($saved?->isTrackedBy($player) === true) {
                return $saved->finishedAt;
            }

            $waiting = $this->hiddenResultRepository->find($timeId->toString());

            if ($waiting?->isTrackedBy($player->id->toString()) === true) {
                return $waiting->payload()->finishedAt;
            }
        }

        return SolveDate::dayOf($this->clock->now(), $player->timezone);
    }

    /**
     * Optional `Idempotency-Key` header: the result id is derived from the player and the key, so a retry of a
     * request whose answer got lost finds the result it created. Without the key every request is a new result.
     */
    private function timeId(string $playerId): UuidInterface
    {
        $idempotencyKey = $this->idempotencyKey();

        if ($idempotencyKey === '') {
            return Uuid::uuid7();
        }

        return Uuid::uuid5(self::IDEMPOTENCY_NAMESPACE, $playerId . '|' . $idempotencyKey);
    }

    /**
     * A body key that folds (lowercase, letters and digits only) to something starting with "hid" and is not exactly
     * one of HIDE_FIELDS: 422 naming it, before anything is saved.
     */
    private function refuseMisspelledHideFields(): void
    {
        $content = $this->requestStack->getCurrentRequest()?->getContent() ?? '';

        try {
            $body = json_decode($content, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }

        if (!is_array($body)) {
            return;
        }

        foreach (array_keys($body) as $key) {
            $folded = preg_replace('/[^a-z0-9]/', '', strtolower((string) $key)) ?? '';

            // Only the exact spellings the serializer reads - `Hidden_Until` folds the same but would be dropped
            if (!str_starts_with($folded, 'hid') || in_array($key, self::HIDE_FIELDS, true)) {
                continue;
            }

            throw new UnprocessableEntityHttpException(sprintf('Unknown field "%s" - to keep the result hidden, send hidden_until (ISO 8601 with an offset) or hidden_until_round_id. Nothing was saved.', $key));
        }
    }

    private function idempotencyKey(): string
    {
        return trim($this->requestStack->getCurrentRequest()?->headers->get('Idempotency-Key') ?? '');
    }

    /**
     * The result saved as a waiting row instead (docs/features/hidden-results.md §4): every refusal of the public save
     * first (ApiHiddenResultCheck - the same answers), then SaveHiddenResult with the add message's own fields. The
     * 201 is built from the stored row, so a retry is answered byte for byte the same.
     */
    private function createHidden(
        CreateSolvingTimeInput $data,
        AddPuzzleSolvingTime|AddUnfinishedPuzzleSolvingTime $addMessage,
        UuidInterface $timeId,
        Player $player,
    ): SolvingTimeResponse {
        $field = $data->hiddenUntilRoundId !== null ? 'hidden_until_round_id' : 'hidden_until';
        $playerId = $player->id->toString();

        // A retry (Idempotency-Key) is answered first, as the add handlers find the id first - its checks would now see
        // the saved one (a first try held by the very result it became)
        if ($this->idempotencyKey() !== '') {
            if ($this->hiddenResultRepository->find($timeId->toString())?->isTrackedBy($playerId) === true) {
                return $this->answerHiddenResend(new HiddenResultAlreadySaved($timeId->toString()), $addMessage, $playerId);
            }

            if ($this->puzzleSolvingTimeRepository->findById($timeId)?->isTrackedBy($player) === true) {
                return $this->answerHiddenResend(new HiddenResultAlreadySaved($timeId->toString(), alreadyReleased: true), $addMessage, $playerId);
            }
        }

        // Switched off: refused, never saved shown instead - the client decides
        if ($this->hiddenResultCheck->isEnabled() === false) {
            throw HiddenResultViolation::switchedOff($field);
        }

        try {
            $hiddenUntil = $this->hiddenResultCheck->moment($data->hiddenUntil, $data->hiddenUntilRoundId, $playerId, $player->timezone);
            $this->hiddenResultCheck->assertSavable($addMessage, $playerId);

            $this->messageBus->dispatch(new SaveHiddenResult(
                hiddenResultId: $timeId,
                playerId: $playerId,
                puzzleId: $addMessage->puzzleId,
                hiddenUntil: $hiddenUntil,
                payload: HiddenResultPayload::fromAddMessage($addMessage),
            ));
        } catch (HandlerFailedException $exception) {
            $refusal = $exception->getPrevious();

            if ($refusal instanceof HiddenResultAlreadySaved) {
                return $this->answerHiddenResend($refusal, $addMessage, $playerId);
            }

            throw HiddenResultViolation::from($refusal, $field) ?? $exception;
        } catch (FirstTryAlreadyTaken $refusal) {
            throw FirstTryConflictResponse::from($refusal, $playerId);
        } catch (\Exception $refusal) {
            // HTTP exceptions (404 puzzle / player / round, 409 secret puzzle) answer as themselves, like the add's
            throw HiddenResultViolation::from($refusal, $field) ?? UnfinishedResultViolation::from($refusal) ?? $refusal;
        }

        return $this->hiddenAnswer($this->hiddenResultRepository->getTrackedBy($timeId->toString(), $playerId));
    }

    /**
     * The same create again (Idempotency-Key): its waiting row, or - shown meanwhile - the result, when it is the same
     * result (puzzle, time, day, pieces); a key used for another one is refused as for a shown result.
     */
    private function answerHiddenResend(
        HiddenResultAlreadySaved $resend,
        AddPuzzleSolvingTime|AddUnfinishedPuzzleSolvingTime $addMessage,
        string $playerId,
    ): SolvingTimeResponse {
        $seconds = SolvingTime::fromUserInput($addMessage instanceof AddUnfinishedPuzzleSolvingTime ? $addMessage->totalTime : $addMessage->time)->seconds;
        $piecesPlaced = $addMessage instanceof AddUnfinishedPuzzleSolvingTime ? $addMessage->piecesPlaced : null;

        if ($resend->alreadyReleased) {
            $solvingTime = $this->puzzleSolvingTimeRepository->get($resend->hiddenResultId);
            // The comparison the add handlers make for a resend
            $sameEntry = $solvingTime->piecesPlaced === $piecesPlaced && $solvingTime->isSameEntryAs(
                $addMessage->puzzleId,
                $piecesPlaced === null ? $seconds : null,
                $addMessage->finishedAt,
                $this->clock->now(),
            );

            if ($sameEntry === false) {
                throw new IdempotencyKeyReused(new SolvingTimeIdReused());
            }

            return $this->answerResend(new SolvingTimeAlreadySaved($resend->hiddenResultId, $solvingTime->puzzle->id->toString()), $playerId);
        }

        $hiddenResult = $this->hiddenResultRepository->getTrackedBy($resend->hiddenResultId, $playerId);
        $payload = $hiddenResult->payload();

        if (
            $hiddenResult->puzzle->id->toString() !== strtolower($addMessage->puzzleId)
            || SolvingTime::fromUserInput($payload->time)->seconds !== $seconds
            || $payload->piecesPlaced !== $piecesPlaced
            || $payload->finishedAt?->format('Y-m-d') !== $addMessage->finishedAt?->format('Y-m-d')
        ) {
            throw new IdempotencyKeyReused(new SolvingTimeIdReused());
        }

        return $this->hiddenAnswer($hiddenResult);
    }

    /**
     * The 201 of a hidden result, from its row: what it will be saved with at its moment. No prediction (nothing is
     * saved yet), the event link as sent (a series pick's edition is found when it is shown), no time limit or finish
     * estimate of an unfinished result (its round's limit is read then).
     */
    private function hiddenAnswer(HiddenResult $hiddenResult): HiddenSolvingTimeResponse
    {
        $payload = $hiddenResult->payload();
        $unfinished = $payload->kind === HiddenResultKind::Unfinished;
        $seconds = SolvingTime::fromUserInput($payload->time)->seconds;

        $result = new SolvingTimeResponse(
            timeId: $hiddenResult->id->toString(),
            puzzleId: $hiddenResult->puzzle->id->toString(),
            timeSeconds: $unfinished ? null : $seconds,
            finishedAt: $payload->finishedAt?->format('c'),
            firstAttempt: $payload->firstAttempt,
            unboxed: $payload->unboxed,
            comment: $payload->comment,
            roundId: $payload->roundId,
            competitionId: $payload->competitionId,
            seriesId: $payload->seriesId,
            prediction: null,
            datePrecision: DatePrecision::Day->value,
            piecesPlaced: $payload->piecesPlaced,
            finishedLaterSeconds: $unfinished ? $seconds : null,
        );

        return new HiddenSolvingTimeResponse(
            $result,
            hiddenUntil: HiddenUntil::utcSeconds(ReleaseHiddenResultHandler::effectiveReleaseAt($hiddenResult))->format('c'),
            hiddenUntilRoundId: $hiddenResult->releaseRound?->id->toString(),
        );
    }

    private function answerResend(SolvingTimeAlreadySaved $resend, string $playerId): SolvingTimeResponse
    {
        // A dispatch of its own - the refused add was rolled back with everything written in it
        $this->messageBus->dispatch(new RecordDuplicatePrevention(
            playerId: $playerId,
            kind: DuplicatePreventionKind::ResendCaught,
            timeId: $resend->timeId,
            puzzleId: $resend->puzzleId,
            via: SolvingTimeSource::Api,
        ));

        $solvingTime = $this->puzzleSolvingTimeRepository->get($resend->timeId);

        return new SolvingTimeResponse(
            timeId: $resend->timeId,
            puzzleId: $solvingTime->puzzle->id->toString(),
            timeSeconds: $solvingTime->secondsToSolve,
            finishedAt: $solvingTime->finishedAt?->format('c'),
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
            prediction: $this->predictionBefore($solvingTime->puzzlingTeam !== null, $solvingTime->secondsToSolve, $resend->timeId, $solvingTime->puzzle->id->toString()),
        );
    }

    /**
     * The prediction that applied *before* this solve - what the website's added-time
     * recap shows (AddedTimeRecapController: time present, the token owner not opted out;
     * the template reveals it to members only). Solo: the stored prediction - the new time is
     * excluded from the prediction query, so personal_solve_count is the count before it.
     * A pair/team time: its frozen prediction (GetGroupShownPrediction - the line-up's estimate
     * as the puzzle page showed it, docs/features/pair-team-predictions/README.md step 3) in the
     * same fields: is_personalized = after the line-up's own earlier time on the puzzle, no solve
     * count / attempt / last time (nothing about one member), and a rough estimate (D5) carries no
     * window at all - the website shows it without a "likely" range either. Null when the token is
     * not entitled to one: no time, not a member, opted out, or an OAuth2 token without
     * results:read (the write scope alone does not grant reading insights - the same PAT /
     * results:read rule as every other prediction object). The cheap checks come first so a
     * non-eligible request costs at most the one owner-profile query.
     */
    private function predictionBefore(bool $isGroup, null|int $timeSeconds, string $timeId, string $puzzleId): null|TimePredictionResponse
    {
        if ($timeSeconds === null) {
            return null;
        }

        if ($this->tokenOwner->canReadResults() === false || $this->tokenOwner->isMember() === false) {
            return null;
        }

        $profile = $this->tokenOwner->profile();

        if ($profile === null || $profile->timePredictionsOptedOut) {
            return null;
        }

        // A non-empty group_players list always makes a duo/team time (or fails in the handler); D8: the owner's own
        // switch decides, not a partner's
        if ($isGroup) {
            return TimePredictionResponse::fromLineUpEstimate($this->getGroupShownPrediction->ofTime($timeId, $puzzleId));
        }

        // Stored by the add handler before the new time reached the insights tables
        return TimePredictionResponse::fromResult($this->getSolvingTimePrediction->resultForTime($timeId));
    }
}

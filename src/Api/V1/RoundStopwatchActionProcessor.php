<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\RoundStopwatchRefused;
use SpeedPuzzling\Web\Message\CancelRoundStart;
use SpeedPuzzling\Web\Message\ResetRoundStopwatch;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Message\StartRoundStopwatch;
use SpeedPuzzling\Web\Message\StopRoundStopwatch;
use SpeedPuzzling\Web\Query\GetRoundStopwatchState;
use SpeedPuzzling\Web\Services\Api\ApiRoundStopwatchActions;
use SpeedPuzzling\Web\Services\Api\ManagedCompetitionAccess;
use SpeedPuzzling\Web\Services\Api\ManagedRoundsReader;
use SpeedPuzzling\Web\Services\SecretRevealPreview;
use SpeedPuzzling\Web\Value\RoundStopwatchRefusal;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use SpeedPuzzling\Web\Value\ScheduledRoundStart;
use SpeedPuzzling\Web\Value\ScheduledStartKind;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The round stopwatch through API v1 (docs/features/api/README.md "Competition management") - the messages the
 * website's stopwatch controls dispatch (StartRoundStopwatchController, ScheduleRoundStartController,
 * CancelRoundStartController, StopRoundStopwatchController, ResetRoundStopwatchController), with the same checks and
 * the same pushes after the commit (ApiRoundStopwatchActions).
 *
 * "Reveal the puzzles": the website confirms the list its page showed with a hash (SecretRevealPreview::
 * stopwatchStartHash()); a client cannot compute it, so it sends the round puzzle ids it expects to reveal. They must
 * be exactly the round's rows waiting for the stopwatch start now (CompetitionRoundPuzzle::waitsForStopwatchStart() -
 * the rows byStopwatchStart() lists), else 409 and nothing starts; then the processor computes the hash of what it
 * just checked and the handler checks it again under its locks, so anything changed in between refuses too (fail
 * closed). The client confirms the puzzles, not the scope (how far each comes out) nor the stopwatch state the hash
 * also covers - the handler's own refusals (a countdown running, an online round that ended) still apply.
 *
 * Confirmations the website asks for with confirm() (Stop, Reset) are an explicit `confirm: true` here.
 *
 * @implements ProcessorInterface<StartRoundStopwatchInput|ScheduleRoundStartInput|CancelRoundStartInput|StopRoundStopwatchInput|ResetRoundStopwatchInput, ManagedRoundActionResponse>
 */
final readonly class RoundStopwatchActionProcessor implements ProcessorInterface
{
    public function __construct(
        private ManagedCompetitionAccess $access,
        private ManagedRoundsReader $reader,
        private ApiRoundStopwatchActions $actions,
        private SecretRevealPreview $secretRevealPreview,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
        private GetRoundStopwatchState $getRoundStopwatchState,
    ) {
    }

    /**
     * @param StartRoundStopwatchInput|ScheduleRoundStartInput|CancelRoundStartInput|StopRoundStopwatchInput|ResetRoundStopwatchInput $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ManagedRoundActionResponse
    {
        /** @var string $competitionId */
        $competitionId = $uriVariables['competitionId'];
        /** @var string $roundId */
        $roundId = $uriVariables['roundId'];

        // First, before anything about the round is looked at - 404 for anybody who does not organise it
        $playerId = $this->access->assertManages($competitionId);
        $competitionId = strtolower($competitionId);
        $round = $this->access->round($competitionId, $roundId);
        $roundId = $round->id->toString();

        if (($data instanceof StopRoundStopwatchInput || $data instanceof ResetRoundStopwatchInput) && $data->confirm !== true) {
            throw new CompetitionManagementConflict(
                CompetitionManagementConflict::CONFIRMATION_REQUIRED,
                $data instanceof StopRoundStopwatchInput
                    ? 'Stopping the stopwatch ends an online round (a pause in person). Send "confirm": true to stop it.'
                    : 'Reset puts the stopwatch back to not started. Send "confirm": true to reset it.',
            );
        }

        // The stored stopwatch right before the action - the outcome says what the action changed, never what was asked
        $before = $this->getRoundStopwatchState->forRound($roundId)->clock->stateHash();

        try {
            [$message, $outcome] = match (true) {
                $data instanceof StartRoundStopwatchInput => [
                    new StartRoundStopwatch($roundId, revealPuzzles: $data->revealPuzzles, revealListHash: $this->confirmedHash($round, $data->revealPuzzles, $data->expectedIds(), startNow: true)),
                    ManagedRoundActionResponse::STARTED,
                ],
                $data instanceof ScheduleRoundStartInput => [
                    new ScheduleRoundStart(
                        roundId: $roundId,
                        startsAt: $data->countdownSeconds !== null
                            ? ScheduledRoundStart::inSeconds((string) $data->countdownSeconds, $this->clock->now())
                            : ScheduledRoundStart::at((string) $data->startsAt, $round->displayTimezone()),
                        actingPlayerId: $playerId,
                        revealPuzzles: $data->revealPuzzles,
                        revealListHash: $this->confirmedHash($round, $data->revealPuzzles, $data->expectedIds(), startNow: false),
                        kind: $data->countdownSeconds !== null ? ScheduledStartKind::Countdown : ScheduledStartKind::ExactMoment,
                    ),
                    ManagedRoundActionResponse::SCHEDULED,
                ],
                $data instanceof CancelRoundStartInput => [new CancelRoundStart($roundId, actingPlayerId: $playerId), ManagedRoundActionResponse::CANCELLED],
                $data instanceof StopRoundStopwatchInput => [new StopRoundStopwatch($roundId), ManagedRoundActionResponse::STOPPED],
                $data instanceof ResetRoundStopwatchInput => [new ResetRoundStopwatch($roundId, competitionId: $competitionId), ManagedRoundActionResponse::RESET],
            };

            $this->actions->dispatch($message);
        } catch (RoundStopwatchRefused $refused) {
            throw $this->refusal($refused);
        }

        $after = $this->reader->oneRound($competitionId, $roundId);

        return new ManagedRoundActionResponse($this->outcome($data, $outcome, $before, $after), $after);
    }

    /**
     * What the action did, read from the state after it: a stopwatch left exactly as it was is `already_running` for a
     * start (the website's double click - nothing revealed either) and `unchanged` otherwise (a stop of a stopwatch
     * that never ran, …). A start with reveal_puzzles whose puzzles still wait (the stopwatch was started by someone
     * else while this request waited for the lock - the handler then reveals nothing) is `already_running` too.
     */
    private function outcome(object $data, string $outcome, string $before, ManagedRoundResponse $after): string
    {
        $unchanged = $this->getRoundStopwatchState->forRound($after->id)->clock->stateHash() === $before;

        if ($data instanceof StartRoundStopwatchInput) {
            $stillWaiting = $data->revealPuzzles
                && array_intersect($data->expectedIds(), $after->revealsOnStopwatchStart) !== [];

            return $unchanged || $stillWaiting ? ManagedRoundActionResponse::ALREADY_RUNNING : ManagedRoundActionResponse::STARTED;
        }

        return $unchanged ? ManagedRoundActionResponse::UNCHANGED : $outcome;
    }

    /**
     * The hash the handler checks for "Reveal the puzzles" - only after the client's list was found to be exactly the
     * round's list now. Null = nothing to reveal (unticked), or a start of a running stopwatch: the handler changes and
     * reveals nothing then, and refuses (null hash) if the stopwatch stopped meanwhile.
     *
     * @param list<string> $expected lowercased
     */
    private function confirmedHash(CompetitionRound $round, bool $revealPuzzles, array $expected, bool $startNow): null|string
    {
        if ($revealPuzzles === false) {
            return null;
        }

        $now = $this->clock->now();

        // A second "Start" changes nothing - the website's double click
        if ($startNow && $round->stopwatchStatusAt($now) === RoundStopwatchStatus::RUNNING) {
            return null;
        }

        $current = [];

        foreach ($round->roundPuzzles as $row) {
            if ($row->waitsForStopwatchStart($now)) {
                $current[] = $row->id->toString();
            }
        }

        sort($current);
        sort($expected);

        if ($current !== $expected) {
            throw new CompetitionManagementConflict(
                CompetitionManagementConflict::REVEAL_CHANGED_MEANWHILE,
                sprintf(
                    'expected_round_puzzle_ids is not the list a start would reveal now: %s. Nothing started - read the round again (reveals_on_stopwatch_start) and confirm that list.',
                    $current === [] ? 'nothing waits for the stopwatch start' : implode(', ', $current),
                ),
            );
        }

        return SecretRevealPreview::stopwatchStartHash($this->secretRevealPreview->byStopwatchStart($round, $now), $round);
    }

    private function refusal(RoundStopwatchRefused $refused): \Throwable
    {
        $detail = $this->translator->trans($refused->reason->translationKey(), [], null, 'en');

        if ($refused->reason === RoundStopwatchRefusal::InvalidStart) {
            return new CompetitionManagementInvalidStart($detail, $refused);
        }

        return new CompetitionManagementConflict($refused->reason->value, $detail, $refused);
    }
}

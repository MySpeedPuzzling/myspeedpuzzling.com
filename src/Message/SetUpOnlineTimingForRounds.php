<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use InvalidArgumentException;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;

/**
 * "Online timing for all dates" of a series (docs/features/online-competitions/venue-parts.md "As built: season"): online
 * timing turned on for rounds of several of its events at once, all with the same settings, in one transaction. A round
 * that has it already, has started or cannot have it is left as it is - so the same message again changes nothing. Holds
 * every event's participants lock until the commit (like EnableOnlineRound, it gives personal links).
 */
readonly final class SetUpOnlineTimingForRounds implements SerializedByLocks
{
    public const int MAX_DATES = 24;

    /** @var non-empty-array<string, list<string>> */
    public array $roundIds;

    /**
     * @param array<string, list<string>> $roundIds event id => its rounds - the handler refuses a round of another event
     */
    public function __construct(
        public string $seriesId,
        public string $actingPlayerId,
        array $roundIds,
        public OnlineCameraMode $cameraMode,
        public OnlineConfirmation $confirmation,
        public OnlineDetectionMode $detectionMode,
        public OnlineUnfinishedMeasure $unfinishedMeasure,
        public OnlineMissingPieceRule $missingPieceRule,
        public bool $videoEnabled,
        public bool $participantsSeeEachOther,
        public bool $publishesItself,
        public int $unofficialDays,
        // "Ask puzzlers to tap I'm ready" (ready-step.md)
        public bool $asksReady = true,
    ) {
        $rounds = [];

        foreach ($roundIds as $competitionId => $ids) {
            $competitionId = strtolower($competitionId);
            $rounds[$competitionId] = array_values(array_unique([...$rounds[$competitionId] ?? [], ...array_map(strtolower(...), $ids)]));
        }

        if ($rounds === [] || count($rounds) > self::MAX_DATES) {
            throw new InvalidArgumentException(sprintf('Set up 1 to %d dates at once.', self::MAX_DATES));
        }

        // One order for everybody: two of these messages never wait for each other's locks
        ksort($rounds);

        $this->roundIds = $rounds;
    }

    /**
     * The same settings for one of the rounds - what UpdateOnlineRoundSettings would say
     */
    public function settingsOf(string $roundId): UpdateOnlineRoundSettings
    {
        return new UpdateOnlineRoundSettings(
            roundId: $roundId,
            detectionMode: $this->detectionMode,
            videoEnabled: $this->videoEnabled,
            participantsSeeEachOther: $this->participantsSeeEachOther,
            // In no form (OnlineRoundSettingsFormData): off, as in every new round
            studioEnabled: false,
            recordingEnabled: false,
            unfinishedMeasure: $this->unfinishedMeasure,
            missingPieceRule: $this->missingPieceRule,
            cameraMode: $this->cameraMode,
            confirmation: $this->confirmation,
            publishesItself: $this->publishesItself,
            unofficialDays: $this->unofficialDays,
            asksReady: $this->asksReady,
        );
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key(array_key_first($this->roundIds));
    }

    public function moreLockKeys(): array
    {
        return array_map(CompetitionParticipantsLock::key(...), array_slice(array_keys($this->roundIds), 1));
    }
}

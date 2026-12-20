<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RoundClock;

/**
 * What a participant's own page says about one pair or team round (GetPartnersAtEvent): they play with somebody, whom they
 * typed waits for the organiser, or they have nobody yet - and until when (stands())
 */
readonly final class PartnersAtEvent
{
    public const string WITH = 'with';
    public const string TO_CONFIRM = 'to_confirm';
    public const string NOBODY = 'nobody';

    /**
     * @param self::WITH|self::TO_CONFIRM|self::NOBODY $state
     * @param string $names with: the organiser's names - to_confirm: exactly what the person typed, never whom it may be
     */
    public function __construct(
        public string $roundId,
        public string $round,
        public string $state,
        public string $names,
        public null|int $startsAtMs = null,
        public null|int $endsAtMs = null,
    ) {
    }

    /**
     * Whether there is still something to say at this moment, by the round's clock as it was read: a host may confirm a pair
     * until the round is over (VenueTeamPlanner::hostMayChange()), the rest is about rounds to come
     */
    public function stands(int $nowMs): bool
    {
        $until = $this->state === self::TO_CONFIRM ? $this->endsAtMs : $this->startsAtMs;

        return $until === null || $nowMs < $until;
    }

    /**
     * The round is over and no host said who they play with: no line any more - their page says what happened (OnlineAccess)
     */
    public function wasNeverConfirmed(int $nowMs): bool
    {
        return $this->state === self::TO_CONFIRM && $this->stands($nowMs) === false;
    }

    public function hasBegun(int $nowMs): bool
    {
        return $this->startsAtMs !== null && $nowMs >= $this->startsAtMs;
    }

    /**
     * @return array{null|int, null|int} the start and the end stands() goes by
     */
    public static function momentsOf(RoundClock $clock): array
    {
        return $clock->isWaiting() ? [null, null] : [$clock->startedAtMs, $clock->endsAtMs];
    }

    /**
     * As the page reads it
     *
     * @return array{roundId: string, round: string, state: string, names: string}
     */
    public function toPage(): array
    {
        return ['roundId' => $this->roundId, 'round' => $this->round, 'state' => $this->state, 'names' => $this->names];
    }
}

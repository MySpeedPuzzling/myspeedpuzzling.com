<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RoundClock;

/**
 * What a participant's own page says about one pair or team round (GetPartnersAtEvent): they play with somebody
 * (BY_ORGANISER: not whom they typed - the organiser's word stays), whom they typed waits for the organiser, or they have
 * nobody yet - and until when (stands())
 */
readonly final class PartnersAtEvent
{
    public const string WITH = 'with';
    public const string BY_ORGANISER = 'by_organiser';
    public const string TO_CONFIRM = 'to_confirm';
    public const string NOBODY = 'nobody';
    // Only as the page reads it: the round is over and no host had confirmed them
    public const string NOT_CONFIRMED = 'not_confirmed';

    /**
     * @param self::WITH|self::BY_ORGANISER|self::TO_CONFIRM|self::NOBODY $state
     * @param string $names with, by organiser: the organiser's names - to_confirm: exactly what the person typed, never whom it may be
     */
    public function __construct(
        public string $roundId,
        public string $round,
        public string $state,
        public string $names,
        public null|int $startsAtMs = null,
        public null|int $endsAtMs = null,
        // A host can still make the pair while the round runs - everything else is about rounds to come
        public bool $untilTheEnd = false,
        // with, by organiser: what the pair/team is called, for who typed another name - null: nothing to say about it
        public null|string $teamName = null,
    ) {
    }

    /**
     * Whether there is still something to say at this moment, by the round's clock as it was read: a host may put somebody who has nobody in a pair
     * until the round is over (VenueTeamPlanner::hostMayChange()), the rest is about rounds to come
     */
    public function stands(int $nowMs): bool
    {
        $until = $this->untilTheEnd ? $this->endsAtMs : $this->startsAtMs;

        return $until === null || $nowMs < $until;
    }

    /**
     * The round is over and no host said who they play with: the line says it "was not confirmed", and so does
     * their page (OnlineAccess)
     */
    public function wasNeverConfirmed(int $nowMs): bool
    {
        return $this->state === self::TO_CONFIRM && $this->untilTheEnd && $this->stands($nowMs) === false;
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
     * @return array{roundId: string, round: string, state: string, names: string, teamName?: string}
     */
    public function toPage(int $nowMs): array
    {
        return ['roundId' => $this->roundId, 'round' => $this->round, 'state' => $this->wasNeverConfirmed($nowMs) ? self::NOT_CONFIRMED : $this->state, 'names' => $this->names, ...($this->teamName !== null ? ['teamName' => $this->teamName] : [])];
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The rounds of an event where people choose their rounds, with the viewer's own places and waits
 * (docs/features/competitions-management/registration.md "Per round") - the registration card and the choice page
 */
readonly final class RoundChoice
{
    /** A month with more rounds is folded on the pages that list them - all evenings of a club are not scrolled past */
    public const int MOST_UNFOLDED = 20;

    /** @var array<string, RoundRegistrant> round id => the viewer's place or wait there */
    public array $mine;

    /** @var list<RoundPayment> what they paid that no place of theirs needs */
    public array $paidAhead;

    public function __construct(
        /** @var array<string, RegistrationRound> round id => round, by start */
        public array $rounds,
        PersonsRounds $person = new PersonsRounds(),
        /** @var array<string, RoundRegistrant> "Not on the list?": what they chose on the name they let go of (ownChoices()) - chosen again it goes on with them */
        public array $letGoOf = [],
    ) {
        $this->mine = $person->rounds;
        $this->paidAhead = $person->paidAhead;
    }

    /**
     * What the choice page lists: rounds on offer, and the viewer's own still ahead (also ones the organiser left out)
     *
     * @return array<string, list<RegistrationRound>> `Y-m` => rounds
     */
    public function months(): array
    {
        $months = [];

        foreach ($this->rounds as $round) {
            if ($round->isOffered() || ($round->isAhead && (isset($this->mine[$round->id]) || isset($this->letGoOf[$round->id])))) {
                $months[$round->month()][] = $round;
            }
        }

        return $months;
    }

    /**
     * @return list<string> the places of the listed rounds, when there are at least two to choose from
     */
    public function places(): array
    {
        $places = [];

        foreach ($this->months() as $rounds) {
            foreach ($rounds as $round) {
                if ($round->place !== null) {
                    $places[$round->place] = $round->place;
                }
            }
        }

        sort($places);

        return count($places) > 1 ? $places : [];
    }

    /**
     * @return list<RoundDivision> every division a round on offer uses, once
     */
    public function divisions(): array
    {
        $divisions = [];

        foreach ($this->rounds as $round) {
            foreach ($round->isOffered() ? $round->divisions : [] as $division) {
                $divisions[$division->id] ??= $division;
            }
        }

        return array_values($divisions);
    }

    /**
     * @return list<string> the rounds the page lists: each of them can be ticked, or is
     */
    public function listedIds(): array
    {
        return array_map(static fn (RegistrationRound $round): string => $round->id, array_merge(...array_values($this->months())));
    }

    public function offeredCount(): int
    {
        return count(array_filter($this->rounds, static fn (RegistrationRound $round): bool => $round->isOffered()));
    }

    public function openCount(): int
    {
        return count(array_filter($this->rounds, static fn (RegistrationRound $round): bool => $round->isOffered() && $round->isFull() === false));
    }

    /**
     * Every payment the page tells of - a yes to giving one back is to these (ChooseRegistrationRounds::$releasedPayments)
     *
     * @return list<string> RoundPayment::$id
     */
    public function paymentIds(): array
    {
        $payments = $this->paidAhead;

        foreach ([...$this->mine, ...$this->letGoOf] as $registrant) {
            if ($registrant->payment !== null) {
                $payments[] = $registrant->payment;
            }

            // Whoever looks after a pair or team gives all of it back
            if ($registrant->team?->isLedBy($registrant->participantId) === true) {
                array_push($payments, ...$registrant->team->ownPayments);
            }
        }

        return array_values(array_unique(array_map(static fn (RoundPayment $payment): string => $payment->id, $payments)));
    }

    public function hasPaid(): bool
    {
        return $this->paymentIds() !== [];
    }

    public function hasRoundsAhead(): bool
    {
        return array_any($this->mine, fn (RoundRegistrant $registrant): bool => $this->rounds[$registrant->roundId]->isAhead);
    }

    /** Something they paid for goes when they give back every round still ahead */
    public function hasPaidRoundsAhead(): bool
    {
        return array_any($this->mine, fn (RoundRegistrant $registrant): bool => $registrant->isPaid() && $this->rounds[$registrant->roundId]->isAhead);
    }

    /**
     * @return list<RegistrationRound> what they can give back by themselves
     */
    public function cancellableRounds(): array
    {
        $theirs = array_filter($this->mine, fn (RoundRegistrant $registrant): bool => $registrant->isCancellable() && $this->rounds[$registrant->roundId]->isAhead);

        return array_values(array_map(fn (RoundRegistrant $registrant): RegistrationRound => $this->rounds[$registrant->roundId], $theirs));
    }

    /**
     * @return list<RegistrationRound> what they can still change until it begins: what they can give back, and their place in a
     *                                 pair or team somebody registered as a whole
     */
    public function changeableRounds(): array
    {
        $theirs = array_filter($this->mine, fn (RoundRegistrant $registrant): bool => $this->rounds[$registrant->roundId]->isAhead
            && ($registrant->isCancellable() || ($registrant->team !== null && $registrant->team->places > 0 && $registrant->isWaiting() === false)));

        return array_values(array_map(fn (RoundRegistrant $registrant): RegistrationRound => $this->rounds[$registrant->roundId], $theirs));
    }

    /**
     * @return list<RegistrationRound> still ahead, theirs by the organiser's hand (a pair or team put together, the organiser's list)
     */
    public function organisersRounds(): array
    {
        $theirs = array_filter($this->mine, fn (RoundRegistrant $registrant): bool => $registrant->isCancellable() === false && $this->rounds[$registrant->roundId]->isAhead);

        return array_values(array_map(fn (RoundRegistrant $registrant): RegistrationRound => $this->rounds[$registrant->roundId], $theirs));
    }

    /**
     * Their only round is one where they have a place in a pair or team somebody registered as a whole: cancelling asks what becomes of it
     */
    public function onlyWholeTeamRoundId(): null|string
    {
        $only = count($this->mine) === 1 ? array_first($this->mine) : null;

        return $only !== null && $only->team?->teamId !== null && $only->team->places > 0 && $only->isWaiting() === false && $this->rounds[$only->roundId]->isAhead
            ? $only->roundId
            : null;
    }

    /** One of their rounds has a pair or team that one person registers - what it looks like, GetOwnWholeTeams reads */
    public function hasWholeTeams(): bool
    {
        return array_any($this->mine, static fn (RoundRegistrant $registrant): bool => $registrant->team !== null);
    }

    /** They look after a pair or team in a round that is ahead: without them somebody else does */
    public function leadsAWholeTeam(): bool
    {
        return array_any($this->mine, fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false
            && $registrant->team?->isLedBy($registrant->participantId) === true
            && $this->rounds[$registrant->roundId]->isAhead);
    }

    /**
     * @return list<string> of owedRoundNames(), where one payment is for everybody in their pair or team
     */
    public function owedForEverybody(): array
    {
        return array_values(array_map(
            fn (RoundRegistrant $registrant): string => $this->rounds[$registrant->roundId]->name,
            array_filter($this->mine, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false && $registrant->isPaid() === false
                && $registrant->team?->isLedBy($registrant->participantId) === true),
        ));
    }

    /** A round of theirs is over: giving back the others does not end the registration */
    public function hasRoundsOver(): bool
    {
        return array_any($this->mine, fn (RoundRegistrant $registrant): bool => $this->rounds[$registrant->roundId]->isAhead === false);
    }

    /**
     * @return list<string> the rounds with a place of theirs that is not paid - a pair or team is paid by whoever looks after it
     */
    public function owedRoundNames(): array
    {
        return array_values(array_map(
            fn (RoundRegistrant $registrant): string => $this->rounds[$registrant->roundId]->name,
            array_filter($this->mine, static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false && $registrant->isPaid() === false
                && ($registrant->team === null || $registrant->team->isLedBy($registrant->participantId))),
        ));
    }

    /**
     * "Not on the list?": what they chose themselves on the name they let go of, still ahead - it goes with the name unless
     * they choose it again
     *
     * @return array<string, RoundRegistrant> round id => their place or wait
     */
    public function ownChoices(): array
    {
        return array_filter($this->mine, fn (RoundRegistrant $registrant): bool => $registrant->wasAskedForByThem()
            && $this->rounds[$registrant->roundId]->isAhead);
    }

    /**
     * What is ticked when the page opens: the viewer's rounds, else the only round there is to choose
     *
     * @return list<string>
     */
    public function tickedFirst(): array
    {
        $offered = array_keys(array_filter($this->rounds, static fn (RegistrationRound $round): bool => $round->isOffered()));

        $theirs = array_keys([...$this->mine, ...$this->letGoOf]);

        return $theirs === [] && count($offered) === 1 ? $offered : $theirs;
    }

    /**
     * @param list<string> $roundIds
     *
     * @return list<string> those of them the viewer can still ask for
     */
    public function offeredOf(array $roundIds): array
    {
        return array_values(array_filter(
            array_keys($this->rounds),
            fn (string $roundId): bool => in_array($roundId, $roundIds, true) && $this->rounds[$roundId]->isOffered() && isset($this->mine[$roundId]) === false,
        ));
    }

    /** A round that is not theirs yet can be added */
    public function canAdd(bool $registrationOpen): bool
    {
        return $registrationOpen && $this->offeredOf(array_keys($this->rounds)) !== [];
    }

    /** Something to choose or to give back */
    public function canChange(bool $registrationOpen): bool
    {
        return ($registrationOpen && $this->offeredCount() > 0)
            || $this->cancellableRounds() !== [];
    }
}

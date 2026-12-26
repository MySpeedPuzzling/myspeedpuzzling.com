<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;

/**
 * Takes turns with every write to the event's participants (CompetitionParticipantsLock): a category change is refused
 * while the round holds official results, checked under the same lock the results desk records under.
 */
readonly final class EditCompetitionRound implements SerializedByLock
{
    public const array FIELDS = ['name', 'minutesLimit', 'startsAt', 'timezone', 'badgeBackgroundColor', 'badgeTextColor', 'category', 'resultsLink'];

    /**
     * @param list<string> $keepFields
     */
    public function __construct(
        public string $roundId,
        // The round's event, as the caller authorised it - the handler refuses a round of another event
        public string $competitionId,
        public string $name,
        public int $minutesLimit,
        // The instant (UTC); the organiser typed it as local time in $timezone
        public DateTimeImmutable $startsAt,
        public string $timezone,
        public null|string $badgeBackgroundColor,
        public null|string $badgeTextColor,
        public RoundCategory $category = RoundCategory::Solo,
        public null|string $resultsLink = null,
        // Refuse (SecretPuzzlesWouldBeRevealed) when the change moves the round's automatic reveal (start + reveal delay)
        // earlier for secret puzzles - by default, so no caller reveals anything early without asking. The internal API
        // passes !confirmReveal; the organiser's form asks before it dispatches (SecretRevealPreview) and passes false
        // together with $confirmedRevealHash
        public bool $refuseToReveal = true,
        // The organiser's yes, bound to exactly the list they were shown (SecretRevealPreview::hash() - also of an empty
        // list): re-checked after the locks, a different list now is refused (SecretPuzzlesWouldBeRevealed). Null = no
        // check (the caller asked differently)
        public null|string $confirmedRevealHash = null,
        // Fields to keep as the round has them when the handler holds its lock (EditCompetitionRound::FIELDS) - the
        // values given for them are ignored. A partial update (the internal API's PATCH) never writes back a value it
        // read before another change of the round committed.
        public array $keepFields = [],
        // Minutes after the start when the round's secret puzzles with an automatic reveal come out (RoundPuzzleReveal).
        // Null = keep the round's value as it is under the handler's lock (callers that do not set it)
        public null|int $revealDelayMinutes = null,
        // The expected size of a team round's teams (CompetitionRound::TEAM_SIZE_MIN..TEAM_SIZE_MAX). Null = keep the
        // round's value as it is under the handler's lock, unless $clearTeamSize; ignored for solo and pair rounds
        public null|int $teamSize = null,
        // The organiser emptied the expected team size (the form's blank field, the internal API's `"teamSize": null`)
        public bool $clearTeamSize = false,
        // How the round's puzzles are solved (competition toolkit A2) with K for `pick`. Null = keep the round's format
        // as it is under the handler's lock (every caller but the toolkit's round form field)
        public null|RoundPuzzleFormat $puzzleFormat = null,
        public null|int $puzzlesToSolve = null,
        // Minutes after the stopwatch start with "Reveal the puzzles" ticked when the round's secret puzzles with a
        // stopwatch reveal come out (RoundPuzzleReveal::stopwatchRevealAt()). Null = keep the round's value as it is under
        // the handler's lock. Read by the next start only - a reveal moment already written never moves
        public null|int $stopwatchRevealDelayMinutes = null,
        // false = still only the day is known, $startsAt is noon of it (CompetitionRound::$startTimeKnown). Ignored while
        // `startsAt` is kept
        public bool $startTimeKnown = true,
        // false = played on one of the 7 days from $startsAt, which one is not known yet (CompetitionRound::$dayKnown).
        // Null = as the round has it under the handler's lock (every caller that does not set it). Ignored while
        // `startsAt` is kept
        public null|bool $dayKnown = null,
        // What $name says when we made it ourselves (the event wizard), null = somebody typed it or it is not changed
        public null|GeneratedRoundName $generatedName = null,
    ) {
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }
}

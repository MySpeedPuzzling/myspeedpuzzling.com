<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

/**
 * "An online evening" (creation-wizard.md "An online evening") - the whole event of an organisation with an online venue
 * from one page, in one transaction. An orchestration of the existing messages, in this order:
 *
 * 1. $competition - AddCompetition: a draft (the wizard's state), online, under the organisation (OrganizationApprovalPolicy
 *    approves it at once under an approved organisation);
 * 2. $rounds - AddCompetitionRound per round;
 * 3. $puzzles - AddPuzzleToCompetitionRound per round, secret, with the automatic reveal of the round just added
 *    (`shownAutomaticRevealAt`, the safety contract of that message), then $reveals - ChangeRoundPuzzleReveal to the
 *    stopwatch start: nothing is ever visible with the automatic moment in between (W1's rule);
 * 4. $onlineTiming - SaveEventWizardExtras with every round's EnableOnlineRound, the venue's proposed settings and the join
 *    link (EnableOnlineJoin) - the Extras step's own write path and refusals;
 * 5. $likeCompetitionId - the online settings of that event of the organisation, its latest (OnlineSettingsLikeEvent): the
 *    venue's proposals of 4 are what a first evening has;
 * 6. at most one of $publish (PublishCompetition), $publishIntoSeries (PublishEventIntoSeries) or $moveToSeries
 *    (MoveEventToSeries, kept as a draft there) - Review's two buttons.
 *
 * Whatever any of them refuses rolls back everything: no half-made evening. The page's own event id makes a resend
 * harmless - the handler finds the event under the lock and writes nothing (answers false). Takes the new event's
 * participants lock, the key every nested message that locks takes too (LockUntilCommittedMiddleware lets them through).
 */
readonly final class SetUpOnlineEvening implements SerializedByLocks
{
    /**
     * @param list<AddCompetitionRound> $rounds at least one
     * @param list<AddPuzzleToCompetitionRound> $puzzles
     * @param list<ChangeRoundPuzzleReveal> $reveals
     */
    public function __construct(
        public string $competitionId,
        public AddCompetition $competition,
        public array $rounds,
        public array $puzzles,
        public array $reveals,
        public SaveEventWizardExtras $onlineTiming,
        public null|PublishCompetition $publish = null,
        public null|PublishEventIntoSeries $publishIntoSeries = null,
        public null|MoveEventToSeries $moveToSeries = null,
        public null|string $likeCompetitionId = null,
    ) {
        $competitionId = strtolower($competitionId);

        if ($competition->isDraft === false || $competition->isOnline === false || $competition->organizationId === null) {
            throw new \InvalidArgumentException('An online evening starts as an online draft of its organisation.');
        }

        if (strtolower($competition->competitionId->toString()) !== $competitionId) {
            throw new \InvalidArgumentException('The event created must be the one locked.');
        }

        if ($rounds === []) {
            throw new \InvalidArgumentException('An evening has at least one round.');
        }

        $roundIds = [];

        foreach ($rounds as $round) {
            if (strtolower($round->competitionId) !== $competitionId) {
                throw new \InvalidArgumentException('Every round must belong to the new event.');
            }

            $roundIds[] = strtolower($round->roundId->toString());
        }

        foreach ($puzzles as $puzzle) {
            if (in_array(strtolower($puzzle->roundId), $roundIds, true) === false) {
                throw new \InvalidArgumentException('The puzzles must go into the evening\'s rounds.');
            }
        }

        $puzzleIds = array_map(static fn (AddPuzzleToCompetitionRound $puzzle): string => strtolower($puzzle->roundPuzzleId->toString()), $puzzles);

        foreach ($reveals as $reveal) {
            if (in_array(strtolower($reveal->roundPuzzleId), $puzzleIds, true) === false || $reveal->revealMode === RoundPuzzleReveal::Automatic) {
                throw new \InvalidArgumentException('A reveal changes a puzzle added here, away from the automatic one it was added with.');
            }
        }

        if (strtolower($onlineTiming->competitionId) !== $competitionId) {
            throw new \InvalidArgumentException('The online timing must be the new event\'s.');
        }

        $endings = array_filter([$publish, $publishIntoSeries, $moveToSeries]);

        if (count($endings) > 1) {
            throw new \InvalidArgumentException('Published, published into a series, or kept as a draft in one - one of them.');
        }

        foreach ($endings as $ending) {
            if (strtolower($ending->competitionId) !== $competitionId) {
                throw new \InvalidArgumentException('The event published must be the new one.');
            }
        }
    }

    public function lockKey(): string
    {
        return CompetitionParticipantsLock::key($this->competitionId);
    }

    public function moreLockKeys(): array
    {
        return $this->onlineTiming->moreLockKeys();
    }
}

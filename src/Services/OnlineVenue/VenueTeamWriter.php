<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Results\VenueTeamsMade;
use SpeedPuzzling\Web\Results\VenueTeamPlan;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTeamSetUp;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\VenueTeam;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Does what VenueTeamPlanner decided (docs/features/online-competitions/venue-parts.md §9), and undoes it when a host takes
 * the check-in back. Inside a handler under the event's participants lock. The one thing looked at again here are the online
 * entries, which the phones write without that lock: a pair/team that would hold two, or - without a host's word - share a
 * solve recorded in advance, is not made, its round is a host's question (VenueTeamsMade::$notMade). Whatever it changes is told to the event's open pages after the commit
 * (SignalOnlineEventPeopleChanged, the live boards too); the caller forgets the cached heartbeat lookups of the links it
 * returns (OnlineAccessLight::forget()).
 *
 * @phpstan-import-type CameWith from OnlineCheckInRequest
 */
readonly final class VenueTeamWriter
{
    public function __construct(
        private OnlineTeamSetUp $teamSetUp,
        private CompetitionTeamRepository $teamRepository,
        private CompetitionRoundRepository $competitionRoundRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineCheckInRequestRepository $requestRepository,
        private VenueTeamRecordings $teamRecordings,
        private MessageBusInterface $messageBus,
        private RoundRegistrations $roundRegistrations,
    ) {
    }

    /**
     * @param list<VenueTeamPlan> $plans
     * @param bool $byHost a host said who plays with whom, and read of a solve recorded in advance
     * @param DateTimeImmutable $typedAt when their names were typed - the first name a team got stays (nameFor())
     * @param null|RegistrationStatus $registration of the new people, where the event manages registration
     */
    public function write(array $plans, CompetitionParticipant $own, null|Player $player, bool $byHost, DateTimeImmutable $typedAt, null|RegistrationStatus $registration = null): VenueTeamsMade
    {
        // Before the first write: a phone may have made an entry, or recorded a solve in advance, since the plan (the phones'
        // writes take another lock)
        $notMade = array_values(array_filter($plans, fn (VenueTeamPlan $plan): bool => $this->wouldHoldTwoEntries($plan) || ($byHost === false && $this->teamRecordings->needAHost($plan))));
        $cameWith = [];
        $tokens = [];
        $partners = [];
        $leftAlone = [];
        $isNamed = false;
        // One new person, however many rounds they were named for
        $created = [];

        foreach ($plans as $plan) {
            $round = $plan->round;

            if (in_array($plan, $notMade, true)) {
                continue;
            }

            if ($plan->alreadyIn && $plan->team !== null) {
                $partners[] = ['round' => $round->name, 'names' => $this->othersIn($plan->team, $own)];
                $named = $this->nameTheTeam($plan, $plan->team, $own, $typedAt);
                $tokens = [...$tokens, ...self::tokensOf($named)];
                $isNamed = $isNamed || $named !== [];

                continue;
            }

            $ownRow = $plan->ownRow ?? new CompetitionParticipantRound(Uuid::uuid7(), $own, $round);

            if ($plan->ownRow === null) {
                $this->participantRoundRepository->save($ownRow);
                $this->roundRegistrations->entriesMade($ownRow);
            }

            $inIt = $plan->team === null ? [] : array_filter($this->participantRoundRepository->findByTeam($plan->team), static fn (CompetitionParticipantRound $row): bool => in_array($row, $plan->leaving, true) === false);
            $teamName = $plan->team?->name === null ? $this->nameFor($plan, $inIt, $own, $typedAt) : null;
            $wasInIt = $plan->team !== null && $plan->ownRow?->team === $plan->team;

            if ($plan->leaving !== []) {
                $left = $this->leave($plan->leaving, $plan->team);
                $tokens = [...$tokens, ...self::tokensOf($left['people'])];

                if ($left['alone'] !== []) {
                    $leftAlone[] = ['round' => $round->name, 'names' => self::namesOf($left['alone'])];
                }
            }

            $team = $plan->team ?? $this->teamSetUp->create($round, $ownRow, $teamName);

            if ($plan->team !== null) {
                $this->join($team, $ownRow, $teamName);
            }

            $members = [];

            foreach ($plan->members as $member) {
                $participantId = $member->participantId ?? $created[self::keyOf($member)] ?? null;
                $members[] = $participantId === null ? $member : new OnlineJoinMember($member->name, participantId: $participantId);
            }

            $added = $this->teamSetUp->addMembers($team, $members, null, $registration, $player);
            $people = [];

            foreach ($added as $index => $one) {
                $participant = $one['participant'];

                if ($one['created']) {
                    $created[self::keyOf($plan->members[$index])] = $participant->id->toString();
                } elseif ($participant->effectiveRegistrationStatus() === RegistrationStatus::Waitlisted) {
                    // Only a host brings somebody from the waitlist along: they are going now
                    $participant->promoteFromWaitlist();
                }

                $people[] = ['id' => $participant->id->toString(), 'created' => $one['created'], 'entered' => $one['entered'], 'by' => $byHost ? 'host' : 'form'];
            }

            $cameWith[] = [
                'round' => $round->id->toString(),
                'team' => $team->id->toString(),
                'made' => $plan->team === null,
                'entered' => $plan->ownRow === null,
                'by' => $wasInIt ? null : ($byHost ? 'host' : 'form'),
                'participants' => $people,
            ];
            $together = [
                ...array_map(static fn (CompetitionParticipantRound $row): CompetitionParticipant => $row->participant, array_values(array_filter($inIt, static fn (CompetitionParticipantRound $row): bool => $row->participant !== $own))),
                ...array_column($added, 'participant'),
            ];
            $tokens = [...$tokens, ...self::tokensOf([$own, ...$together])];
            $partners[] = ['round' => $round->name, 'names' => self::namesOf($together)];
        }

        if ($cameWith !== [] || $isNamed) {
            $this->tellThePages($own);
        }

        return new VenueTeamsMade(
            $cameWith,
            array_values(array_unique($tokens)),
            $partners,
            array_map(static fn (VenueTeamPlan $plan): string => $plan->round->id->toString(), $notMade),
            $leftAlone,
        );
    }

    /**
     * The host takes the check-ins back: a pair/team one of them made is dissolved, one it joined loses them and whoever they
     * brought along - only while the round has not started and nothing official was recorded. The entries it made go (unless
     * a phone joined the round with one, or the partner came themselves since), and so do the people it made who never came.
     * A pair/team it made that somebody else joined since stays theirs, without this person only.
     *
     * @param list<OnlineCheckInRequest> $records
     *
     * @return list<string> the links whose cached lookups go
     */
    public function takeBack(array $records, CompetitionParticipant $participant, DateTimeImmutable $now): array
    {
        $tokens = [];
        $changed = false;
        $deleted = [];
        $created = [];

        foreach ($records as $record) {
            foreach ($record->cameWith as $cameWith) {
                $team = $this->teamRepository->find($cameWith['team']);

                if ($team === null) {
                    $row = $this->takeOutOfTheRound($cameWith, $participant, $now);

                    if ($row !== null) {
                        $deleted[$row->id->toString()] = $row;
                    }

                    continue;
                }

                $this->competitionRoundRepository->lockForChange($team->round);

                if (VenueTeamPlanner::mayChange($team->round, $now) === false || $team->hasOfficialData()) {
                    continue;
                }

                $entered = [$participant->id->toString() => $cameWith['entered']];

                foreach ($cameWith['participants'] as $one) {
                    $entered[$one['id']] = $one['entered'];

                    if ($one['created']) {
                        $created[] = $one['id'];
                    }
                }

                $rows = $this->participantRoundRepository->findByTeam($team);
                $somebodyElse = array_any($rows, static fn (CompetitionParticipantRound $row): bool => isset($entered[$row->participant->id->toString()]) === false);
                $tokens = [...$tokens, ...self::tokensOf(array_map(static fn (CompetitionParticipantRound $row): CompetitionParticipant => $row->participant, $rows))];

                foreach ($rows as $row) {
                    $id = $row->participant->id->toString();
                    $isOwn = $row->participant === $participant;
                    $cameThemselves = $isOwn === false && $row->participant->checkedInAt !== null;

                    if (isset($entered[$id]) === false || ($somebodyElse && $isOwn === false && ($cameWith['made'] || $cameThemselves))) {
                        continue;
                    }

                    // Any online entry keeps the row, also one of a solve recorded in advance: it would go with it
                    if ($entered[$id] && $cameThemselves === false && $row->hasOfficialData() === false && $this->onlineEntryRepository->ofEntry($row->id->toString()) === null) {
                        $this->participantRoundRepository->delete($row);
                        $deleted[$row->id->toString()] = $row;
                    } else {
                        $row->removeFromTeam();
                    }
                }

                if ($somebodyElse === false) {
                    $this->roundRegistrations->teamIsDissolved($team, $this->participantRoundRepository->findByTeam($team));
                    $this->teamRepository->delete($team);
                }

                $changed = true;
            }
        }

        foreach (array_unique($created) as $participantId) {
            $this->removeIfNobodyCame($participantId, array_keys($deleted), $now);
        }

        // Where people choose their rounds, whoever waited for one waits again
        $this->roundRegistrations->entriesRemoved(...array_values($deleted));

        if ($changed) {
            $this->tellThePages($participant);
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Their pair/team is gone since (the partner left it for another one): the entry the check-in made goes too, while nothing
     * hangs on it and they are with nobody else
     *
     * @param CameWith $cameWith
     *
     * @return null|CompetitionParticipantRound the entry that goes
     */
    private function takeOutOfTheRound(array $cameWith, CompetitionParticipant $participant, DateTimeImmutable $now): null|CompetitionParticipantRound
    {
        $row = $cameWith['entered'] ? $this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $cameWith['round']) : null;

        if ($row === null || $row->team !== null) {
            return null;
        }

        $this->competitionRoundRepository->lockForChange($row->round);

        if (VenueTeamPlanner::mayChange($row->round, $now) === false || $row->hasOfficialData() || $this->onlineEntryRepository->ofEntry($row->id->toString()) !== null) {
            return null;
        }

        $this->participantRoundRepository->delete($row);

        return $row;
    }

    /**
     * Out of the pair/team a guest's form had put them into (VenueTeamPlan::$leaving). Whoever stays there with nobody has no
     * pair/team any more: they are in the round without a partner
     *
     * @param null|CompetitionTeam $stays the pair/team the others leave to the organiser's person in it
     * @param list<CompetitionParticipantRound> $leaving
     *
     * @return array{people: list<CompetitionParticipant>, alone: list<CompetitionParticipant>} everybody it was about, and who
     *     has nobody to play with now
     */
    private function leave(array $leaving, null|CompetitionTeam $stays): array
    {
        $people = [];
        $alone = [];

        foreach ($leaving as $row) {
            $team = $row->team;

            if ($team === null) {
                continue;
            }

            $rows = $this->participantRoundRepository->findByTeam($team);
            $people = [...$people, ...array_map(static fn (CompetitionParticipantRound $one): CompetitionParticipant => $one->participant, $rows)];
            $left = array_values(array_filter($rows, static fn (CompetitionParticipantRound $one): bool => $one !== $row && $one->participant->isDeleted() === false));
            $team->letGoOfOnlineCaptain($row);
            $row->removeFromTeam();

            if ($team === $stays) {
                $alone[] = $row->participant;

                continue;
            }

            if (count($left) > 1) {
                continue;
            }

            foreach ($left as $one) {
                $one->removeFromTeam();
                $alone[] = $one->participant;
            }

            $this->roundRegistrations->teamIsDissolved($team, $left);
            $this->teamRepository->delete($team);
        }

        return ['people' => $people, 'alone' => $alone];
    }

    /**
     * They are in the pair/team already and typed a name for it, which nobody had done: no member changes, only what it is called
     *
     * @return list<CompetitionParticipant> everybody whose page shows it - none: it stays as it is
     */
    private function nameTheTeam(VenueTeamPlan $plan, CompetitionTeam $team, CompetitionParticipant $own, DateTimeImmutable $typedAt): array
    {
        if ($plan->teamName === null || $team->name !== null || $team->hasOfficialData()) {
            return [];
        }

        $rows = $this->participantRoundRepository->findByTeam($team);
        $team->rename($this->nameFor($plan, $rows, $own, $typedAt));

        return array_map(static fn (CompetitionParticipantRound $row): CompetitionParticipant => $row->participant, $rows);
    }

    /**
     * What a pair/team without a name is called: the first name one of them typed for this round, whoever's form completes it.
     * Only a name typed for these people: whoever named nobody of them meant another pair/team
     *
     * @param array<CompetitionParticipantRound> $inIt
     */
    private function nameFor(VenueTeamPlan $plan, array $inIt, CompetitionParticipant $own, DateTimeImmutable $typedAt): null|string
    {
        $typed = [];
        $people = [$own->id->toString() => new OnlineJoinMember($own->name, $own->player?->id->toString())];

        foreach ($inIt as $row) {
            $people[$row->participant->id->toString()] = new OnlineJoinMember($row->participant->name, $row->participant->player?->id->toString());
        }

        $joining = $this->participantRepository->findByIds(array_values(array_filter(array_map(static fn (OnlineJoinMember $member): null|string => $member->participantId, $plan->members))));

        foreach ($joining as $participant) {
            $people[$participant->id->toString()] = new OnlineJoinMember($participant->name, $participant->player?->id->toString());
        }

        $newPeople = array_values(array_filter($plan->members, static fn (OnlineJoinMember $member): bool => $member->participantId === null));

        foreach (array_keys($people) as $participantId) {
            if ($participantId === $own->id->toString()) {
                continue;
            }

            $theirs = null;

            // Their last word about the round
            foreach ($this->requestRepository->inOfParticipant($participantId) as $record) {
                foreach ($record->teams() as $team) {
                    if ($team->roundId === $plan->round->id->toString() && ($theirs === null || $record->createdAt >= $theirs[0])) {
                        $theirs = [$record->createdAt, $team];
                    }
                }
            }

            $mates = [...array_values(array_diff_key($people, [$participantId => true])), ...$newPeople];

            if ($theirs !== null && $theirs[1]->teamName !== null && self::namesOneOf($theirs[1], $mates)) {
                $typed[] = [$theirs[0], $theirs[1]->teamName];
            }
        }

        if ($plan->teamName !== null) {
            $typed[] = [$typedAt, $plan->teamName];
        }

        usort($typed, static fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return $typed[0][1] ?? null;
    }

    /**
     * @param list<OnlineJoinMember> $people
     */
    private static function namesOneOf(VenueTeam $team, array $people): bool
    {
        return array_any($team->members, static fn (OnlineJoinMember $named): bool => array_any(
            $people,
            static fn (OnlineJoinMember $person): bool => ($named->pickedPlayerId !== null && $named->pickedPlayerId === $person->pickedPlayerId)
                || ($named->name !== '' && (VenueNameMatcher::areSame($named->name, $person->name) || VenueNameMatcher::areSimilar($named->name, $person->name))),
        ));
    }

    /**
     * Somebody joins a pair/team that is there already. Never as its captain, though it may have none yet: the first phone
     * that writes becomes it (ClaimOnlineTeamCaptain), whoever was there before them included
     */
    private function join(CompetitionTeam $team, CompetitionParticipantRound $ownRow, null|string $teamName): void
    {
        $ownRow->assignToTeam($team);

        if ($team->name === null && $teamName !== null) {
            $team->rename($teamName);
        }
    }

    /**
     * Whether somebody who would join the pair/team holds an online entry of their own in the round - the maker of a new one
     * may: they are its captain, the entry is the pair's/team's. And nobody leaves a pair/team in which somebody recorded
     * something since the plan (VenueTeamPlanner::leaves() asks the same of everybody in it: it hangs on one row, whoever goes)
     */
    private function wouldHoldTwoEntries(VenueTeamPlan $plan): bool
    {
        foreach ($plan->leaving as $leaving) {
            $inIt = $leaving->team === null ? [$leaving] : $this->participantRoundRepository->findByTeam($leaving->team);

            if (array_any($inIt, fn (CompetitionParticipantRound $row): bool => $this->onlineEntryRepository->hasRecorded($row->id->toString()))) {
                return true;
            }
        }

        $rows = $plan->team !== null && $plan->ownRow !== null && $plan->ownRow->team !== $plan->team ? [$plan->ownRow] : [];

        foreach ($plan->members as $member) {
            $rows[] = $member->participantId === null ? null : $this->participantRoundRepository->findOfParticipantInRound($member->participantId, $plan->round->id->toString());
        }

        return array_any($rows, fn (null|CompetitionParticipantRound $row): bool => $row !== null && $this->onlineEntryRepository->hasOnlineEntry($row->id->toString()));
    }

    /**
     * @param list<string> $deletedRows entries deleted a moment ago (the database still has them)
     */
    private function removeIfNobodyCame(string $participantId, array $deletedRows, DateTimeImmutable $now): void
    {
        $participant = $this->participantRepository->findByIds([$participantId])[$participantId] ?? null;

        if ($participant === null || $participant->isDeleted() || $participant->checkedInAt !== null || $participant->player !== null || $participant->onlineToken !== null) {
            return;
        }

        foreach ($this->participantRoundRepository->ofParticipant($participantId) as $row) {
            if (in_array($row->id->toString(), $deletedRows, true) === false) {
                return;
            }
        }

        if ($this->roundRegistrations->hasPayment($participant)) {
            // The organiser noted money for them: theirs to sort out
            return;
        }

        $participant->softDelete($now);
    }

    private function tellThePages(CompetitionParticipant $participant): void
    {
        $this->messageBus->dispatch(
            new SignalOnlineEventPeopleChanged($participant->competition->id->toString(), boardToo: true),
            [new DispatchAfterCurrentBusStamp()],
        );
    }

    /**
     * Whom somebody is in with, in the rounds that are not over - for what a host reads after an answer
     *
     * @return array<string, array{round: string, names: list<string>}> by round id
     */
    public function partnersOf(CompetitionParticipant $participant, DateTimeImmutable $now): array
    {
        $partners = [];

        foreach ($this->participantRoundRepository->ofParticipant($participant->id->toString()) as $row) {
            $names = $row->team === null || RoundClock::fromRound($row->round, $now)->hasEnded() ? [] : $this->othersIn($row->team, $participant);

            if ($names !== []) {
                $partners[$row->round->id->toString()] = ['round' => $row->round->name, 'names' => $names];
            }
        }

        return $partners;
    }

    /**
     * @return list<string>
     */
    private function othersIn(CompetitionTeam $team, CompetitionParticipant $own): array
    {
        return self::namesOf(array_map(
            static fn (CompetitionParticipantRound $row): CompetitionParticipant => $row->participant,
            array_values(array_filter($this->participantRoundRepository->findByTeam($team), static fn (CompetitionParticipantRound $row): bool => $row->participant !== $own)),
        ));
    }

    /**
     * @param list<CompetitionParticipant> $participants
     *
     * @return list<string>
     */
    private static function namesOf(array $participants): array
    {
        $names = array_values(array_unique(array_map(
            static fn (CompetitionParticipant $participant): string => $participant->name,
            array_filter($participants, static fn (CompetitionParticipant $participant): bool => $participant->isDeleted() === false),
        )));
        sort($names);

        return $names;
    }

    /**
     * @param list<CompetitionParticipant> $participants
     *
     * @return list<string>
     */
    private static function tokensOf(array $participants): array
    {
        return array_values(array_filter(array_map(static fn (CompetitionParticipant $participant): null|string => $participant->onlineToken, $participants)));
    }

    private static function keyOf(OnlineJoinMember $member): string
    {
        return $member->pickedPlayerId ?? ParticipantNameKey::of($member->name);
    }
}

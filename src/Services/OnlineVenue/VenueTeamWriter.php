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
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Results\VenueTeamsMade;
use SpeedPuzzling\Web\Results\VenueTeamPlan;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTeamSetUp;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\RegistrationStatus;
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
        private VenueTeamRecordings $teamRecordings,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @param list<VenueTeamPlan> $plans
     * @param bool $byHost a host said who plays with whom, and read of a solve recorded in advance
     * @param null|RegistrationStatus $registration of the new people, where the event manages registration
     */
    public function write(array $plans, CompetitionParticipant $own, null|Player $player, bool $byHost, null|RegistrationStatus $registration = null): VenueTeamsMade
    {
        // Before the first write: a phone may have made an entry, or recorded a solve in advance, since the plan (the phones'
        // writes take another lock)
        $notMade = array_values(array_filter($plans, fn (VenueTeamPlan $plan): bool => $this->wouldHoldTwoEntries($plan) || ($byHost === false && $this->teamRecordings->needAHost($plan))));
        $cameWith = [];
        $tokens = [];
        $partners = [];
        // One new person, however many rounds they were named for
        $created = [];

        foreach ($plans as $plan) {
            $round = $plan->round;

            if (in_array($plan, $notMade, true)) {
                continue;
            }

            if ($plan->alreadyIn && $plan->team !== null) {
                $partners[] = ['round' => $round->name, 'names' => $this->othersIn($plan->team, $own)];

                continue;
            }

            $ownRow = $plan->ownRow ?? new CompetitionParticipantRound(Uuid::uuid7(), $own, $round);

            if ($plan->ownRow === null) {
                $this->participantRoundRepository->save($ownRow);
            }

            $inIt = $plan->team === null ? [] : $this->participantRoundRepository->findByTeam($plan->team);
            $team = $plan->team ?? $this->teamSetUp->create($round, $ownRow, $plan->teamName);

            if ($plan->team !== null) {
                $this->join($team, $ownRow, $plan->teamName);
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

                $people[] = ['id' => $participant->id->toString(), 'created' => $one['created'], 'entered' => $one['entered']];
            }

            $cameWith[] = [
                'round' => $round->id->toString(),
                'team' => $team->id->toString(),
                'made' => $plan->team === null,
                'entered' => $plan->ownRow === null,
                'participants' => $people,
            ];
            $together = [
                ...array_map(static fn (CompetitionParticipantRound $row): CompetitionParticipant => $row->participant, array_values(array_filter($inIt, static fn (CompetitionParticipantRound $row): bool => $row->participant !== $own))),
                ...array_column($added, 'participant'),
            ];
            $tokens = [...$tokens, ...self::tokensOf([$own, ...$together])];
            $partners[] = ['round' => $round->name, 'names' => self::namesOf($together)];
        }

        if ($cameWith !== []) {
            $this->tellThePages($own);
        }

        return new VenueTeamsMade(
            $cameWith,
            array_values(array_unique($tokens)),
            $partners,
            array_map(static fn (VenueTeamPlan $plan): string => $plan->round->id->toString(), $notMade),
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
                        $deleted[] = $row->id->toString();
                    } else {
                        $row->removeFromTeam();
                    }
                }

                if ($somebodyElse === false) {
                    $this->teamRepository->delete($team);
                }

                $changed = true;
            }
        }

        foreach (array_unique($created) as $participantId) {
            $this->removeIfNobodyCame($participantId, $deleted, $now);
        }

        if ($changed) {
            $this->tellThePages($participant);
        }

        return array_values(array_unique($tokens));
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
     * may: they are its captain, the entry is the pair's/team's
     */
    private function wouldHoldTwoEntries(VenueTeamPlan $plan): bool
    {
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

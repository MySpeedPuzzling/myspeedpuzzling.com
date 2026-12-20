<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Query\GetVenueNameCandidates;
use SpeedPuzzling\Web\Query\GetVenueReplacement;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\VenueTeamPlan;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCoPuzzlers;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineJoinPartnerSlots;
use SpeedPuzzling\Web\Value\OnlineJoinWindow;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * Pairs and teams at check-in (docs/features/online-competitions/venue-parts.md §9): what the partners somebody named come
 * to, round by round. **Reads only** - called under the event's participants lock before the first write, so a check-in or
 * a host's answer either does everything or leaves the event as it was. The rounds are read again and locked
 * (CompetitionRoundRepository::lockForChange()): a round that started while the request waited never changes.
 *
 * forGuest() - the person at the door decides alone, and only where nothing is in doubt:
 * - they are in a pair/team of the round already: that one, whatever names they typed;
 * - a partner is exactly one person of the event's list, without an account, going: their pair/team when it has a free
 *   place (and nobody in it has an account), else a new one of the two entries;
 * - a partner nobody is called like: a new person - where the round takes people by link, as the join link does;
 * - a partner picked from their co-puzzlers: a name and a question to that player (CompetitionJoinInvite);
 * - anything else (an account, a similar name, several, another pair, no free place, joining closed, the round begun):
 *   null - a host decides about the whole check-in. Never why: every round is worked out, whatever the first one said.
 * An entry of the list is enough to be paired; whoever has none in the round needs it to take people by link.
 *
 * byHost() - the same places, with who is who decided by the host: an account holder too (they know them), never somebody
 * out of another pair. A round that began, or is gone, is left out and told.
 */
readonly final class VenueTeamPlanner
{
    // A host's choice for a named partner besides a participant's id (the attendance view's form)
    public const string NEW_PERSON = 'new';
    public const string NOBODY = 'none';

    public function __construct(
        private GetVenueNameCandidates $getVenueNameCandidates,
        private GetVenueReplacement $getVenueReplacement,
        private OnlineRoundRepository $onlineRoundRepository,
        private CompetitionRoundRepository $competitionRoundRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineCheckInRequestRepository $requestRepository,
        private OnlineJoinCoPuzzlers $coPuzzlers,
        private CompetitionSelfJoin $competitionSelfJoin,
    ) {
    }

    /**
     * @param null|CompetitionParticipant $own  who they are at the event - null: a new person
     * @param list<VenueTeam> $teams
     *
     * @return null|list<VenueTeamPlan> null = a host decides
     */
    public function forGuest(Competition $competition, null|CompetitionParticipant $own, null|Player $player, array $teams, DateTimeImmutable $now): null|array
    {
        $teams = self::named($teams);

        if ($teams === []) {
            return [];
        }

        $people = $this->others($competition, $own);
        $offered = $player !== null && self::anyPicked($teams) ? $this->coPuzzlers->offeredTo($player->id->toString()) : [];
        $rounds = $this->roundsOf($competition);
        $plans = [];
        $needsAHost = false;

        foreach ($teams as $team) {
            $onlineRound = $rounds[$team->roundId] ?? null;

            if ($onlineRound === null) {
                continue;
            }

            $round = $onlineRound->round;
            $this->competitionRoundRepository->lockForChange($round);
            $ownRow = $own === null ? null : $this->participantRoundRepository->findOfParticipantInRound($own->id->toString(), $round->id->toString());

            if ($ownRow?->team !== null) {
                $plans[] = new VenueTeamPlan($round, $ownRow, $ownRow->team, alreadyIn: true);

                continue;
            }

            $members = [];

            foreach ($team->members as $member) {
                $members[] = $this->whoIs($member, $people, $offered, $round);
            }

            $known = array_values(array_filter($members, static fn (null|OnlineJoinMember $member): bool => $member !== null));
            $takesPeople = $competition->onlineJoinToken !== null && $competition->registrationManaged === false && OnlineJoinWindow::isOpen($onlineRound, $now);
            $plan = self::mayChange($round, $now) ? $this->place($round, $ownRow, $known, $team->teamName, takesPeople: $takesPeople, byHost: false) : null;

            if ($plan instanceof VenueTeamPlan && count($known) === count($members)) {
                $plans[] = $plan;
            } else {
                $needsAHost = true;
            }
        }

        return $needsAHost ? null : $plans;
    }

    /**
     * @param null|CompetitionParticipant $own          who the host lets in - null: a new person, called $ownName
     * @param array<string, CompetitionParticipantRound> $takenOver round id => the entry a substitute takes over just now
     * @param null|CompetitionParticipant $replaced     the person a substitute plays for - nobody's partner
     * @param list<VenueTeam> $teams
     * @param array<string, array<int, string>> $choices round id => per named partner: a participant's id, 'new' or 'none'
     * @param array<string, array<int, string>> $names   round id => per named partner: what a new one is called
     *
     * @return array{plans: list<VenueTeamPlan>, unchanged: list<string>} unchanged = the names of the rounds that began
     *
     * @throws CompetitionParticipantNotFound
     * @throws VenueAnswerRefused
     */
    public function byHost(
        Competition $competition,
        null|CompetitionParticipant $own,
        string $ownName,
        array $takenOver,
        null|CompetitionParticipant $replaced,
        null|Player $player,
        array $teams,
        array $choices,
        array $names,
        DateTimeImmutable $now,
    ): array {
        $teams = self::named($teams);

        if ($teams === []) {
            return ['plans' => [], 'unchanged' => []];
        }

        $people = $this->others($competition, $own);
        $offered = $player !== null && self::anyPicked($teams) ? $this->coPuzzlers->offeredTo($player->id->toString()) : [];
        $rounds = $this->roundsOf($competition);
        $plans = [];
        $unchanged = [];

        foreach ($teams as $team) {
            $onlineRound = $rounds[$team->roundId] ?? null;

            if ($onlineRound === null) {
                continue;
            }

            $round = $onlineRound->round;
            $roundId = $round->id->toString();
            $this->competitionRoundRepository->lockForChange($round);
            $ownRow = $takenOver[$roundId] ?? ($own === null ? null : $this->participantRoundRepository->findOfParticipantInRound($own->id->toString(), $roundId));

            if ($ownRow?->team !== null) {
                $plans[] = new VenueTeamPlan($round, $ownRow, $ownRow->team, alreadyIn: true);

                continue;
            }

            if (self::mayChange($round, $now) === false) {
                $unchanged[] = $round->name;

                continue;
            }

            $members = [];

            foreach ($team->members as $index => $member) {
                $chosen = $this->chosen($competition, $round, $member, $choices[$roundId][$index] ?? '', $names[$roundId][$index] ?? '', $ownName, $people, $offered);

                if ($chosen === null) {
                    continue;
                }

                if ($chosen->participantId !== null && in_array($chosen->participantId, [$own?->id->toString(), $replaced?->id->toString()], true)) {
                    throw new VenueAnswerRefused(VenueAnswerRefusal::SamePerson);
                }

                $members[] = $chosen;
            }

            if ($members === []) {
                continue;
            }

            $plan = $this->place($round, $ownRow, $members, $team->teamName, takesPeople: true, byHost: true);
            $plans[] = $plan instanceof VenueTeamPlan ? $plan : throw new VenueAnswerRefused($plan);
        }

        return ['plans' => $plans, 'unchanged' => $unchanged];
    }

    /**
     * A pair/team of this round may still be made or changed: its clock has not started
     */
    public static function mayChange(CompetitionRound $round, DateTimeImmutable $now): bool
    {
        $clock = RoundClock::fromRound($round, $now);

        return $clock->status === RoundClock::WAITING || $clock->status === RoundClock::SCHEDULED;
    }

    /**
     * Who a named partner is, without asking anybody - null: only a host can tell
     *
     * @param list<array{id: string, name: string, linked: bool, used: bool, going: bool}> $people
     * @param array<string, string> $offered
     */
    private function whoIs(OnlineJoinMember $member, array $people, array $offered, CompetitionRound $round): null|OnlineJoinMember
    {
        $picked = $member->pickedPlayerId;

        // Not offered (any more): only the name is left - an error here would tell somebody that they were blocked
        if ($picked !== null && isset($offered[$picked])) {
            if ($this->competitionSelfJoin->isPlayerEnteredInRound($picked, $round->id->toString())) {
                return null;
            }

            foreach (VenueNameMatcher::matchAmong($people, $offered[$picked])->all() as $candidate) {
                // Somebody of the list has the name and is not (known to be) the picked player
                if ($this->participantRepository->get($candidate->participantId)->player?->id->toString() !== $picked) {
                    return null;
                }
            }

            return new OnlineJoinMember($offered[$picked], $picked);
        }

        $matches = VenueNameMatcher::matchAmong($people, $member->name);

        if ($matches->isEmpty()) {
            return new OnlineJoinMember($member->name);
        }

        $candidate = $matches->similar === [] ? $matches->single() : null;

        if (
            $candidate === null
            || $candidate->linked
            || $candidate->going === false
            || $this->requestRepository->wasLastTakenBack($candidate->participantId)
            || $this->getVenueReplacement->isReplaced($candidate->participantId)
        ) {
            return null;
        }

        return new OnlineJoinMember($candidate->name, participantId: $candidate->participantId);
    }

    /**
     * Who the host says a named partner is - null: they leave that one out. Without a word from them the one clear answer.
     *
     * @param list<array{id: string, name: string, linked: bool, used: bool, going: bool}> $people
     * @param array<string, string> $offered
     *
     * @throws CompetitionParticipantNotFound
     * @throws VenueAnswerRefused
     */
    private function chosen(
        Competition $competition,
        CompetitionRound $round,
        OnlineJoinMember $member,
        string $choice,
        string $newName,
        string $ownName,
        array $people,
        array $offered,
    ): null|OnlineJoinMember {
        if ($choice === self::NOBODY) {
            return null;
        }

        if ($choice === '') {
            $matches = VenueNameMatcher::matchAmong($people, $member->name);
            $choice = match (true) {
                $matches->isEmpty() => self::NEW_PERSON,
                $matches->similar === [] && $matches->single() !== null => $matches->single()->participantId,
                default => throw new VenueAnswerRefused(VenueAnswerRefusal::PartnerNotChosen),
            };
        }

        if ($choice !== self::NEW_PERSON) {
            $participant = $this->participantRepository->getActiveOfCompetition($competition->id->toString(), $choice);

            return new OnlineJoinMember($participant->name, participantId: $participant->id->toString());
        }

        $name = VenueCheckInRepeat::normalized($newName);
        $name = $name !== '' ? $name : $member->name;

        if ($name === '') {
            throw new VenueAnswerRefused(VenueAnswerRefusal::PartnerNotChosen);
        }

        if (mb_strlen($name) > OnlineCheckInRequest::NAME_MAX_LENGTH) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::NameTooLong);
        }

        // Two people of one name must stay apart (§8) - also from the person they come with
        if (VenueNameMatcher::matchAmong($people, $name)->exact !== [] || VenueNameMatcher::areSame($ownName, $name)) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::NameTaken);
        }

        $picked = $member->pickedPlayerId;
        $mayBeAsked = $picked !== null && isset($offered[$picked]) && $this->competitionSelfJoin->isPlayerEnteredInRound($picked, $round->id->toString()) === false;

        return new OnlineJoinMember($name, $mayBeAsked ? $picked : null);
    }

    /**
     * The pair/team these people make: the one a partner is in already, or a new one - or why it can not be
     *
     * @param list<OnlineJoinMember> $members
     */
    private function place(
        CompetitionRound $round,
        null|CompetitionParticipantRound $ownRow,
        array $members,
        null|string $teamName,
        bool $takesPeople,
        bool $byHost,
    ): VenueTeamPlan|VenueAnswerRefusal {
        $team = null;
        $joining = [];
        $somebodyEnters = $ownRow === null;

        if ($ownRow !== null && $ownRow->hasOfficialData()) {
            return VenueAnswerRefusal::PartnerInATeam;
        }

        foreach ($members as $member) {
            $row = $member->participantId === null ? null : $this->participantRoundRepository->findOfParticipantInRound($member->participantId, $round->id->toString());

            if ($row === null) {
                $somebodyEnters = true;
            } elseif ($row->hasOfficialData() || ($row->team !== null && $team !== null && $row->team !== $team)) {
                return VenueAnswerRefusal::PartnerInATeam;
            }

            if ($row?->team !== null) {
                $team = $row->team;
            } else {
                $joining[] = $member;
            }
        }

        if ($somebodyEnters && $takesPeople === false) {
            return VenueAnswerRefusal::PartnerInATeam;
        }

        $inIt = $team === null ? [] : $this->membersOf($team);
        $size = OnlineJoinPartnerSlots::of($round)->count + 1;

        if ($team?->hasOfficialData() === true || count($inIt) + count($joining) + 1 > $size) {
            return VenueAnswerRefusal::PartnerInATeam;
        }

        // Nobody gets an account holder as their partner by typing a name
        if ($byHost === false && array_any($inIt, static fn (CompetitionParticipantRound $row): bool => $row->participant->player !== null)) {
            return VenueAnswerRefusal::PartnerInATeam;
        }

        return new VenueTeamPlan($round, $ownRow, $team, members: $joining, teamName: $teamName);
    }

    /**
     * @return list<CompetitionParticipantRound>
     */
    private function membersOf(CompetitionTeam $team): array
    {
        return array_values(array_filter(
            $this->participantRoundRepository->findByTeam($team),
            static fn (CompetitionParticipantRound $row): bool => $row->participant->isDeleted() === false,
        ));
    }

    /**
     * The event's people without themselves: nobody is their own partner
     *
     * @return list<array{id: string, name: string, linked: bool, used: bool, going: bool}>
     */
    private function others(Competition $competition, null|CompetitionParticipant $own): array
    {
        return array_values(array_filter(
            $this->getVenueNameCandidates->ofCompetition($competition->id->toString()),
            static fn (array $person): bool => $person['id'] !== $own?->id->toString(),
        ));
    }

    /**
     * @return array<string, OnlineRound> the event's pair and team rounds with online timing
     */
    private function roundsOf(Competition $competition): array
    {
        $rounds = [];

        foreach ($this->onlineRoundRepository->ofCompetition($competition->id->toString()) as $onlineRound) {
            if ($onlineRound->round->category !== RoundCategory::Solo) {
                $rounds[$onlineRound->round->id->toString()] = $onlineRound;
            }
        }

        return $rounds;
    }

    /**
     * @param list<VenueTeam> $teams
     *
     * @return list<VenueTeam> those with somebody named
     */
    private static function named(array $teams): array
    {
        return array_values(array_filter($teams, static fn (VenueTeam $team): bool => $team->members !== []));
    }

    /**
     * @param list<VenueTeam> $teams
     */
    private static function anyPicked(array $teams): bool
    {
        return array_any($teams, static fn (VenueTeam $team): bool => array_any($team->members, static fn (OnlineJoinMember $member): bool => $member->pickedPlayerId !== null));
    }
}

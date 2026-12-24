<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use Closure;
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
use SpeedPuzzling\Web\Exceptions\VenueTogetherNotConfirmed;
use SpeedPuzzling\Web\Query\GetVenueFormPlacements;
use SpeedPuzzling\Web\Query\GetVenueNameCandidates;
use SpeedPuzzling\Web\Query\GetVenueReplacement;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\VenueGuestTeams;
use SpeedPuzzling\Web\Results\VenueNameCandidate;
use SpeedPuzzling\Web\Results\VenueTeamPlan;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCoPuzzlers;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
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
 * forGuest() - the person at the door decides alone, round by round, and only where nothing is in doubt:
 * - they are in a pair/team of the round already: that one, when they named nobody new or an organiser made it and it is
 *   full; where only a guest's form put them together, or it has a free place, what they say themselves is a host's question
 *   (VenuePartnerQuestion) - never dropped, and nothing changes before the answer;
 * - a partner is exactly one person of the event's list, without an account, going, and **has not come** (mayBeTaken()):
 *   their pair/team when it has a free place and nobody in it has come either, else a new one of the two entries;
 * - the partner has come, or has an account, and **named this person themselves** for the round - a question still open
 *   in their own check-in (VenueTeamPlanner::namedThem()): both gave their word;
 * - a partner nobody is called like: a new person - where the round takes people by link, as the join link does, and
 *   never more than MAX_NEW_PEOPLE of one form, nor than its address has room for (OnlineVenueAttempts);
 * - a partner picked from their co-puzzlers: a name and a question to that player (CompetitionJoinInvite);
 * - a solve recorded in advance comes with it (VenueTeamRecordings): a host's word, whoever named whom;
 * - anything else (somebody who came, an account, a similar name, several, another pair, no free place, joining closed, the
 *   round begun): a host says who it is (VenueGuestTeams::$toConfirm). Never why: every round is worked out, whatever the
 *   first one said.
 * An entry of the list is enough to be paired; whoever has none in the round needs it to take people by link.
 *
 * byHost() - the same places, with who is who decided by the host: an account holder or somebody who came too, but only when
 * they chose them; never somebody out of another pair - only the person themselves leaves the one a guest's form had put
 * them into, before the round begins and while nothing was recorded (leaves()) - never somebody whose phone has an online entry of its own in the
 * round (a pair/team has one). **While the round runs too** (hostMayChange()): with a hall at the door not every pair is
 * confirmed at GO, and a late one starts on the round's clock like everybody who comes late - into a pair/team that plays or
 * has finished already only once the host read what that means (VenueTeamsInPlay). A round that is over, or is
 * gone, is left out and told.
 *
 * @phpstan-import-type VenuePerson from GetVenueNameCandidates
 */
readonly final class VenueTeamPlanner
{
    // A host's choice for a named partner besides a participant's id (the attendance view's form)
    public const string NEW_PERSON = 'new';
    public const string NOBODY = 'none';
    // So many people of nobody's list may come in by the names of one form - the rest is a host's word
    public const int MAX_NEW_PEOPLE = 10;

    public function __construct(
        private GetVenueNameCandidates $getVenueNameCandidates,
        private GetVenueReplacement $getVenueReplacement,
        private OnlineRoundRepository $onlineRoundRepository,
        private CompetitionRoundRepository $competitionRoundRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineCheckInRequestRepository $requestRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineJoinCoPuzzlers $coPuzzlers,
        private CompetitionSelfJoin $competitionSelfJoin,
        private VenueTeamRecordings $teamRecordings,
        private VenueTeamsInPlay $teamsInPlay,
        private GetVenueFormPlacements $getVenueFormPlacements,
    ) {
    }

    /**
     * @param null|CompetitionParticipant $own  who they are at the event - null: a new person
     * @param string $ownName                   what they typed (a player's own name)
     * @param list<VenueTeam> $teams
     * @param int $newPeopleLeft how many people nobody has on the list the names may bring in - a round that needs more waits
     *     for a host
     */
    public function forGuest(Competition $competition, null|CompetitionParticipant $own, string $ownName, null|Player $player, array $teams, DateTimeImmutable $now, int $newPeopleLeft = self::MAX_NEW_PEOPLE): VenueGuestTeams
    {
        $teams = self::named($teams);

        if ($teams === []) {
            return new VenueGuestTeams();
        }

        $people = $this->others($competition, $own);
        $offered = $player !== null && self::anyPicked($teams) ? $this->coPuzzlers->offeredTo($player->id->toString()) : [];
        $rounds = $this->roundsOf($competition);
        $ownNames = array_values(array_unique([$ownName, ...($own !== null ? [$own->name] : [])]));
        $plans = [];
        $toConfirm = [];
        $newPeople = [];

        foreach ($teams as $team) {
            $onlineRound = $rounds[$team->roundId] ?? null;

            if ($onlineRound === null) {
                continue;
            }

            $round = $onlineRound->round;
            $this->competitionRoundRepository->lockForChange($round);
            $ownRow = $own === null ? null : $this->participantRoundRepository->findOfParticipantInRound($own->id->toString(), $round->id->toString());

            if ($ownRow?->team !== null) {
                $mates = $this->matesOf($ownRow, $ownRow->team);
                $question = VenuePartnerQuestion::of($team, self::namesOf($mates), $round->category, $round->teamSize, $this->areTogetherByAForm($ownRow, $mates), self::mayChange($round, $now));

                if ($question === null) {
                    // A name they typed for these people - not for whom they asked and the organiser's pair has no place for
                    $isAboutThem = self::mayChange($round, $now) && VenuePartnerQuestion::namesNobodyOf($team, self::namesOf($mates)) === false;
                    $plans[] = new VenueTeamPlan($round, $ownRow, $ownRow->team, alreadyIn: true, teamName: $isAboutThem ? $team->teamName : null);
                } else {
                    $toConfirm[] = $team->roundId;
                }

                continue;
            }

            $mayBeTaken = fn (VenueNameCandidate $candidate): bool => $candidate->isFree() || $this->namedThem($candidate, $round, $ownNames, $player);
            $members = [];

            foreach ($team->members as $member) {
                $members[] = $this->whoIs($member, $people, $offered, $round, $mayBeTaken);
            }

            $known = array_values(array_filter($members, static fn (null|OnlineJoinMember $member): bool => $member !== null));
            $takesPeople = $competition->onlineJoinToken !== null && $competition->registrationManaged === false && OnlineJoinWindow::isOpen($onlineRound, $now);
            $plan = self::mayChange($round, $now) ? $this->place($round, $ownRow, $known, $team->teamName, takesPeople: $takesPeople) : null;
            $brought = $newPeople;

            foreach ($known as $member) {
                if ($member->participantId === null) {
                    $brought[$member->pickedPlayerId ?? ParticipantNameKey::of($member->name)] = true;
                }
            }

            if (
                $plan instanceof VenueTeamPlan
                && count($known) === count($members)
                && count($brought) <= max(count($newPeople), min(self::MAX_NEW_PEOPLE, $newPeopleLeft))
                && $this->nobodyIsSurprised($plan, $people, $mayBeTaken)
                && $this->teamRecordings->needAHost($plan) === false
            ) {
                $plans[] = $plan;
                $newPeople = $brought;
            } else {
                $toConfirm[] = $team->roundId;
            }
        }

        return new VenueGuestTeams($plans, $toConfirm);
    }

    /**
     * "Who is your partner?" for somebody the door knows (venue.md "As built: A1", "The partner step asks only who plays in
     * a pair"): of these pair and team rounds only those they play in without a full pair or team yet - entered alone, or in
     * one with a free place (a team of open size: alone in it) - or in one only another guest's form made (their own word
     * stands above a form). A round the list does not enter them in is not asked about: the organiser decided they play
     * alone there. Reads only.
     *
     * @param list<string> $roundIds
     * @return list<string>
     */
    public function roundsToAsk(CompetitionParticipant $own, array $roundIds): array
    {
        $asked = [];

        foreach ($roundIds as $roundId) {
            $row = $this->participantRoundRepository->findOfParticipantInRound($own->id->toString(), $roundId);

            if ($row === null || $row->round->category === RoundCategory::Solo) {
                continue;
            }

            $mates = $row->team === null ? [] : $this->matesOf($row, $row->team);
            $needed = $row->round->teamSize === null && $row->round->category === RoundCategory::Team ? 1 : OnlineJoinPartnerSlots::of($row->round)->count;

            // A pair another guest's form made is asked about still: their own word stands above a form (§9)
            if (count($mates) < $needed || $this->areTogetherByAForm($row, $mates)) {
                $asked[] = strtolower($roundId);
            }
        }

        return $asked;
    }

    /**
     * @param null|CompetitionParticipant $own          who the host lets in - null: a new person, called $ownName
     * @param array<string, CompetitionParticipantRound> $takenOver round id => the entry a substitute takes over just now
     * @param null|CompetitionParticipant $replaced     the person a substitute plays for - nobody's partner
     * @param list<VenueTeam> $teams
     * @param array<string, array<int, string>> $choices round id => per named partner: a participant's id, 'new' or 'none'
     * @param array<string, array<int, string>> $names   round id => per named partner: what a new one is called
     * @param list<string> $together what the host read and confirmed about pairs/teams that play already (VenueTogetherQuestion::$key)
     *
     * @return array{plans: list<VenueTeamPlan>, unchanged: list<string>, alone: list<string>} unchanged = the names of the
     *     rounds that are over, alone = the ids of those where the host chose none of the partners
     *
     * @throws CompetitionParticipantNotFound
     * @throws VenueAnswerRefused
     * @throws VenueTogetherNotConfirmed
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
        array $together = [],
    ): array {
        $teams = self::named($teams);

        if ($teams === []) {
            return ['plans' => [], 'unchanged' => [], 'alone' => []];
        }

        $people = $this->others($competition, $own);
        $offered = $player !== null && self::anyPicked($teams) ? $this->coPuzzlers->offeredTo($player->id->toString()) : [];
        $rounds = $this->roundsOf($competition);
        $plans = [];
        $unchanged = [];
        $alone = [];

        foreach ($teams as $team) {
            $onlineRound = $rounds[$team->roundId] ?? null;

            if ($onlineRound === null) {
                continue;
            }

            $round = $onlineRound->round;
            $roundId = $round->id->toString();
            $this->competitionRoundRepository->lockForChange($round);
            $ownRow = $takenOver[$roundId] ?? ($own === null ? null : $this->participantRoundRepository->findOfParticipantInRound($own->id->toString(), $roundId));

            $ownTeam = $ownRow?->team;
            $mates = $ownRow === null || $ownTeam === null ? [] : $this->matesOf($ownRow, $ownTeam);
            $inIt = array_map(static fn (CompetitionParticipantRound $row): string => $row->participant->id->toString(), $mates);
            $mateNames = self::namesOf($mates);

            if (self::hostMayChange($onlineRound, $now) === false) {
                if ($ownTeam !== null) {
                    $plans[] = new VenueTeamPlan($round, $ownRow, $ownTeam, alreadyIn: true);
                }

                if ($ownTeam === null || VenuePartnerQuestion::isAboutNobodyNew($team, $mateNames) === false) {
                    $unchanged[] = $round->name;
                }

                continue;
            }

            $members = [];
            // Somebody they play with already is among the names: it is this pair/team they talk about
            $stays = false;

            foreach ($team->members as $index => $member) {
                // Plays with them already: the host was not asked
                if (($choices[$roundId][$index] ?? '') === '' && VenuePartnerQuestion::isAmong($member->name, $mateNames)) {
                    $stays = true;

                    continue;
                }

                $chosen = $this->chosen($competition, $round, $member, $choices[$roundId][$index] ?? '', $names[$roundId][$index] ?? '', $ownName, $people, $offered);

                if ($chosen === null) {
                    continue;
                }

                if ($chosen->participantId !== null && in_array($chosen->participantId, [$own?->id->toString(), $replaced?->id->toString()], true)) {
                    throw new VenueAnswerRefused(VenueAnswerRefusal::SamePerson);
                }

                if ($chosen->participantId !== null && in_array($chosen->participantId, $inIt, true)) {
                    $stays = true;

                    continue;
                }

                $members[] = $chosen;
            }

            if ($members === []) {
                if ($ownTeam !== null) {
                    // With nobody of those they named: the team name was not meant for this pair/team
                    $plans[] = new VenueTeamPlan($round, $ownRow, $ownTeam, alreadyIn: true, teamName: $stays ? $team->teamName : null);
                } else {
                    $alone[] = $roundId;
                }

                continue;
            }

            // What they say themselves stands above the form that put them together - an organiser's pair/team takes whom it has
            // room for, or refuses: never another partner than the host chose, in silence
            $leaving = $ownRow !== null && $mates !== [] && $stays === false && $this->areTogetherByAForm($ownRow, $mates) ? $this->leaves($ownRow, $mates, $now) : [];
            $plan = $this->place($round, $ownRow, $members, $team->teamName, takesPeople: true, leaving: $leaving);
            $plans[] = $plan instanceof VenueTeamPlan ? $plan : throw new VenueAnswerRefused($plan);
        }

        $questions = [];

        foreach ($plans as $plan) {
            $question = $this->teamsInPlay->questionOf($plan, $own !== null ? $own->name : $ownName, $now);

            if ($question !== null && in_array($question->key, $together, true) === false) {
                $questions[] = $question;
            }
        }

        if ($questions !== []) {
            throw new VenueTogetherNotConfirmed($questions);
        }

        return ['plans' => $plans, 'unchanged' => $unchanged, 'alone' => $alone];
    }

    /**
     * A pair/team of this round may still be made or changed by a name typed at the door, or taken back: its clock has not
     * started. A host's own word counts longer (hostMayChange())
     */
    public static function mayChange(CompetitionRound $round, DateTimeImmutable $now): bool
    {
        $clock = RoundClock::fromRound($round, $now);

        return $clock->status === RoundClock::WAITING || $clock->status === RoundClock::SCHEDULED;
    }

    /**
     * A host may still bring people into this round - until it is over, as on the participants sheet: with its extra time
     * after the limit, until the extra time's end (extra-time.md) - the attendance keeps the round open as long
     * (GetVenueAttendance::teamRounds())
     */
    public static function hostMayChange(OnlineRound $onlineRound, DateTimeImmutable $now): bool
    {
        return RoundClock::ofOnlineRound($onlineRound, $now)->isOverForEverybody() === false;
    }

    /**
     * Who a named partner is, without asking anybody - null: only a host can tell
     *
     * @param list<VenuePerson> $people
     * @param array<string, string> $offered
     * @param Closure(VenueNameCandidate): bool $mayBeTaken
     */
    private function whoIs(OnlineJoinMember $member, array $people, array $offered, CompetitionRound $round, Closure $mayBeTaken): null|OnlineJoinMember
    {
        $picked = $member->pickedPlayerId;

        // Not offered (any more): only the name is left - an error here would tell somebody that they were blocked
        if ($picked !== null && isset($offered[$picked])) {
            $same = VenueNameMatcher::matchAmong($people, $offered[$picked])->single();

            // The picked player is here under their name, and named them too
            if ($same !== null && $same->linked && $this->isPlayer($same, $picked) && $mayBeTaken($same)) {
                return new OnlineJoinMember($same->name, participantId: $same->participantId);
            }

            if ($this->competitionSelfJoin->isPlayerEnteredInRound($picked, $round->id->toString())) {
                return null;
            }

            foreach (VenueNameMatcher::matchAmong($people, $offered[$picked])->all() as $candidate) {
                // Somebody of the list has the name and is not (known to be) the picked player
                if ($this->isPlayer($candidate, $picked) === false) {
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

        return $candidate !== null && $mayBeTaken($candidate) ? new OnlineJoinMember($candidate->name, participantId: $candidate->participantId) : null;
    }

    private function isPlayer(VenueNameCandidate $candidate, string $playerId): bool
    {
        return $this->participantRepository->get($candidate->participantId)->player?->id->toString() === $playerId;
    }

    /**
     * Whether somebody who came (or has an account) named this person for the round themselves, at their own check-in, and
     * the question is still open: the same name typed exactly, or their account picked - never a similar name, never the name of a picked account. What a host
     * answered since counts - a no, or another partner, closed it. An account holder's word is one given signed in.
     *
     * @param list<string> $names
     */
    private function namedThem(VenueNameCandidate $candidate, CompetitionRound $round, array $names, null|Player $player): bool
    {
        if ($candidate->arrived === false || $candidate->going === false || $this->getVenueReplacement->isReplaced($candidate->participantId)) {
            return false;
        }

        foreach ($this->requestRepository->inOfParticipant($candidate->participantId) as $record) {
            if ($candidate->linked && ($record->player === null || $record->participant?->isConnectedTo($record->player) !== true)) {
                continue;
            }

            foreach ($record->teamsToConfirm() as $team) {
                if (
                    $team->roundId === $round->id->toString() && array_any(
                        $team->members,
                        // Picked from the co-puzzlers: that account alone, never somebody who has (or types) its name
                        static fn (OnlineJoinMember $member): bool => $member->pickedPlayerId !== null
                            ? $member->pickedPlayerId === $player?->id->toString()
                            : array_any($names, static fn (string $name): bool => VenueNameMatcher::areSame($member->name, $name)),
                    )
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Joining the pair/team of somebody they named: everybody in it could have been named alike - nobody who came finds a
     * stranger in it, nobody gets an account holder as their partner by typing another member's name
     *
     * @param list<VenuePerson> $people
     * @param Closure(VenueNameCandidate): bool $mayBeTaken
     */
    private function nobodyIsSurprised(VenueTeamPlan $plan, array $people, Closure $mayBeTaken): bool
    {
        if ($plan->team === null) {
            return true;
        }

        $inIt = array_map(static fn (CompetitionParticipantRound $row): string => $row->participant->id->toString(), $this->membersOf($plan->team));

        return array_all(
            array_filter($people, static fn (array $person): bool => in_array($person['id'], $inIt, true)),
            static fn (array $person): bool => $mayBeTaken(VenueNameCandidate::of($person)),
        );
    }

    /**
     * Who the host says a named partner is - null: they leave that one out. Without a word from them only
     * what needs none: a new person, or the one free name of the list - never an account holder or somebody who came.
     *
     * @param list<VenuePerson> $people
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
                $matches->theOneFree() !== null => $matches->theOneFree()->participantId,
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
     * @param list<CompetitionParticipantRound> $leaving who goes out of the person's pair/team for it
     */
    private function place(
        CompetitionRound $round,
        null|CompetitionParticipantRound $ownRow,
        array $members,
        null|string $teamName,
        bool $takesPeople,
        array $leaving = [],
    ): VenueTeamPlan|VenueAnswerRefusal {
        $ownTeam = $ownRow !== null && in_array($ownRow, $leaving, true) ? null : $ownRow?->team;
        $team = $ownTeam;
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

                continue;
            }

            if ($row !== null && $this->holdsAnEntry($row)) {
                return VenueAnswerRefusal::PartnerIsPlaying;
            }

            $joining[] = $member;
        }

        if ($somebodyEnters && $takesPeople === false) {
            return VenueAnswerRefusal::PartnerInATeam;
        }

        $inIt = $team === null ? [] : array_filter($this->membersOf($team), static fn (CompetitionParticipantRound $row): bool => in_array($row, $leaving, true) === false);
        $size = OnlineJoinPartnerSlots::of($round)->count + 1;

        if ($team?->hasOfficialData() === true || count($inIt) + count($joining) + ($ownTeam === null ? 1 : 0) > $size) {
            return VenueAnswerRefusal::PartnerInATeam;
        }

        // The pair/team they join plays on its captain's row
        if ($ownRow !== null && $team !== null && $ownTeam === null && $this->holdsAnEntry($ownRow)) {
            return VenueAnswerRefusal::PartnerIsPlaying;
        }

        return new VenueTeamPlan($round, $ownRow, $team, members: $joining, teamName: $teamName, leaving: $leaving);
    }

    /**
     * Whether a guest's form put this person and the others of their pair/team together, no organiser
     *
     * @param list<CompetitionParticipantRound> $mates
     */
    private function areTogetherByAForm(CompetitionParticipantRound $ownRow, array $mates): bool
    {
        return $ownRow->team !== null && $this->getVenueFormPlacements->ofTeam($ownRow->round->competition->id->toString(), $ownRow->team->id->toString())->whoPutTogether(
            $ownRow->participant->id->toString(),
            array_map(static fn (CompetitionParticipantRound $row): string => $row->participant->id->toString(), $mates),
            $ownRow->team->id->toString(),
        ) !== null;
    }

    /**
     * Who goes out of a pair/team a guest's form had put together: the person themselves - unless the place in it is theirs by
     * the organiser's list and one person joined them, then that one. Only before the round begins, and only while nobody of it
     * recorded anything or has a result.
     *
     * @param list<CompetitionParticipantRound> $mates
     *
     * @return list<CompetitionParticipantRound>
     *
     * @throws VenueAnswerRefused
     */
    private function leaves(CompetitionParticipantRound $ownRow, array $mates, DateTimeImmutable $now): array
    {
        $team = $ownRow->team;

        if (
            $team === null
            || self::mayChange($ownRow->round, $now) === false
            || $team->hasOfficialData()
            || array_any([$ownRow, ...$mates], fn (CompetitionParticipantRound $row): bool => $row->hasOfficialData() || $this->onlineEntryRepository->hasRecorded($row->id->toString()))
        ) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::PartnerInATeam);
        }

        $isOwnByAForm = $this->getVenueFormPlacements->ofTeam($ownRow->round->competition->id->toString(), $team->id->toString())->placedBy($ownRow->participant->id->toString(), $team->id->toString()) !== null;

        return $isOwnByAForm === false && count($mates) === 1 ? $mates : [$ownRow];
    }

    /**
     * @return list<CompetitionParticipantRound> the others in it
     */
    private function matesOf(CompetitionParticipantRound $ownRow, CompetitionTeam $team): array
    {
        return array_values(array_filter($this->membersOf($team), static fn (CompetitionParticipantRound $row): bool => $row !== $ownRow));
    }

    /**
     * @param list<CompetitionParticipantRound> $rows
     *
     * @return list<string>
     */
    private static function namesOf(array $rows): array
    {
        return array_map(static fn (CompetitionParticipantRound $row): string => $row->participant->name, $rows);
    }

    private function holdsAnEntry(CompetitionParticipantRound $row): bool
    {
        return $this->onlineEntryRepository->hasOnlineEntry($row->id->toString());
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
     * @return list<VenuePerson>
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

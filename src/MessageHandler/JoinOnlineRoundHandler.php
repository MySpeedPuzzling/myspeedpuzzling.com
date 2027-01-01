<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineJoinRefused;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Message\JoinOnlineRound;
use SpeedPuzzling\Web\Message\SendOnlineJoinLinkEmail;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\OnlineJoinOutcome;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCoPuzzlers;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTeamSetUp;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoor;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineJoinRefusal;
use SpeedPuzzling\Web\Value\OnlineJoinWindow;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantEmail;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationAvailability;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Joining an online round through the event's join link (docs/features/online-competitions/join-link.md §3.4 steps
 * 1-6). Runs under CompetitionParticipantsLock (JoinOnlineRound is SerializedByLock) and decides everything before the
 * first change - a refusal (OnlineJoinRefused) leaves the event as it was (rolled-back-handler rule):
 * 1. the token is the event's current join link, the event is online, the round is an online round of it offered on
 *    the link and its clock still takes people (OnlineJoinWindow: waiting / scheduled, or not ended with `round_end`);
 *    the organisation's venue door lets the link work (VenueDoor::joinLinkRefusal(): `list_only` / `account_required`);
 * 2. the people fit the round (solo: nobody else; pair: one partner; team: 1..teamSize-1, or 1..19 when the size is not
 *    set), names are trimmed, non-empty, at most 255 characters; a pick is one of the joiner's co-puzzlers
 *    (OnlineJoinCoPuzzlers - never a guest, a masked private player or anybody blocked either way), never twice;
 * 3. on an event that manages registration the new rows are a registration (JoinCompetitionHandler's rules): only while
 *    its window is open (the token is the right - a draft counts as visible here), waitlisted all together when they do
 *    not all fit under the capacity - a waitlisted joiner gets no personal link (they do not compete);
 * 4. who joins: signed in, the player's live row at the event (their own or the organiser's they are linked to - never
 *    a second one) or a new own row (CompetitionSelfJoin::takeOwnRow(), link `join_link`, source `self_joined` - it is
 *    the player's own row, they may leave it like an "I'm going"); a guest, the participant behind the browser's known
 *    personal link (same event) or a new row with source `join_link`. Already entered in the round: `already_joined`
 *    (the page shows their link instead).
 * Then the round entries, for a pair/team (OnlineTeamSetUp) a CompetitionTeam whose online entry is the joiner's (the captain), a personal
 * link for the joiner, a claim link for every typed partner, a CompetitionJoinInvite + notification (+ e-mail, after the
 * commit) for every pick - silently none when the picked player blocks the joiner (the joiner cannot tell: the page says
 * "Request sent" either way) - and the e-mail of the joiner's link (D7), queued after the commit.
 */
#[AsMessageHandler]
readonly final class JoinOnlineRoundHandler
{
    public const int NAME_MAX_LENGTH = 255;

    /** A team round without a set size takes up to this many people (CompetitionRound::TEAM_SIZE_MAX) */
    public const int UNSET_TEAM_SIZE_MAX = CompetitionRound::TEAM_SIZE_MAX;

    public function __construct(
        private CompetitionRepository $competitionRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private PlayerRepository $playerRepository,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private CountCompetitionRegistrations $countCompetitionRegistrations,
        private OnlineJoinCoPuzzlers $coPuzzlers,
        private OnlineTeamSetUp $teamSetUp,
        private CompetitionSelfJoin $competitionSelfJoin,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private VenueDoor $venueDoor,
        private GetRegistrationRounds $getRegistrationRounds,
        private RoundRegistrations $roundRegistrations,
        private AdvanceSolving $advanceSolving,
    ) {
    }

    /**
     * @throws OnlineJoinRefused
     * @throws CompetitionNotFound
     */
    public function __invoke(JoinOnlineRound $message): OnlineJoinOutcome
    {
        $now = $this->clock->now();
        $competition = $this->competitionRepository->get($message->competitionId);

        // 1. The link, the event, the round
        if ($competition->onlineJoinToken === null || hash_equals($competition->onlineJoinToken, $message->joinToken) === false) {
            throw new OnlineJoinRefused(OnlineJoinRefusal::LinkOff);
        }

        if (EventIsOnline::of($competition) === false) {
            throw new OnlineJoinRefused(OnlineJoinRefusal::NotOnline);
        }

        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound === null || $onlineRound->round->competition->id->equals($competition->id) === false || $onlineRound->joinOpen === false) {
            throw new OnlineJoinRefused(OnlineJoinRefusal::RoundNotOpen);
        }

        // Over, and still open to whoever solves it offline (venue-parts.md §7)
        if (OnlineJoinWindow::isOpen($onlineRound, $now) === false && $this->advanceSolving->takesJoinersAfterTheRound($onlineRound) === false) {
            throw new OnlineJoinRefused(OnlineJoinWindow::refusalOf($onlineRound, $now));
        }

        $round = $onlineRound->round;

        // The organisation's venue door rules the link too (venue.md §3 "As built: the door"): "only my list" = off for
        // everybody, an account-only door = no guests; an event without a venue as ever
        // Read again under the lock: the join page asked the same door before it. The refresh discards unflushed changes of
        // the event and the venue - safe only because nothing is written before this point, here and in
        // CheckInToVenueHandler, which runs this handler nested in its step 5 and writes nothing before that step; a write
        // moved ahead of it would be lost (VenueDoor::ofEvent() asserts no new row is pending)
        $doorRefusal = $this->venueDoor->joinLinkRefusal($competition, $message->playerId !== null, fresh: true);

        if ($doorRefusal !== null) {
            throw new OnlineJoinRefused($doorRefusal);
        }

        // 2. The people
        $player = $message->playerId !== null ? $this->playerRepository->get($message->playerId) : null;
        $joinerName = $player === null ? self::checkedName($message->joinerName, null) : null;
        $country = self::cleanCountry($message->country);
        $members = $this->checkedMembers($round, $message->members, $player);
        $teamName = $round->category === RoundCategory::Solo ? null : CompetitionTeam::cleanName($message->teamName);

        if ($teamName !== null && mb_strlen($teamName) > CompetitionTeam::NAME_MAX_LENGTH) {
            throw new OnlineJoinRefused(OnlineJoinRefusal::TeamNameTooLong);
        }

        $email = ParticipantEmail::read($message->email);

        if ($email === false) {
            throw new OnlineJoinRefused(OnlineJoinRefusal::EmailInvalid);
        }

        // 4 (read only). Who joins
        $joiner = $player !== null
            ? $this->playersRowAt($competition, $player)
            : $this->knownGuest($competition, $message->knownParticipantToken);

        if ($joiner !== null && $this->participantRoundRepository->findOfParticipantInRound($joiner->id->toString(), $round->id->toString()) !== null) {
            throw new OnlineJoinRefused(OnlineJoinRefusal::AlreadyJoined);
        }

        // 3. A registration of the new rows - decided before anything changes
        $newRows = count($members) + ($joiner === null ? 1 : 0);
        $registration = $competition->registrationManaged && $newRows > 0 ? $this->newRegistrationStatus($competition, $newRows) : null;

        // People choose their rounds (registration.md "Per round"): the round's own places hold for the link too
        if ($competition->takesRegistrationsByRound()) {
            $places = $this->getRegistrationRounds->ofCompetition($competition->id->toString())[$round->id->toString()] ?? null;

            // Somebody on the waitlist needs a spot at the event like the new people do
            $waits = $joiner?->registrationStatus === RegistrationStatus::Waitlisted ? 1 : 0;
            $hasSpots = $newRows + $waits === 0
                || $this->countCompetitionRegistrations->of($competition->id->toString())->hasRoomPastTheWaitlist($competition->capacity, $newRows + $waits, $waits);

            // Whoever waits for this very round has no better right by the link; without a spot at the event nobody plays it
            if (($places !== null && $places->hasRoomFor(count($members) + 1) === false) || $hasSpots === false) {
                throw new OnlineJoinRefused(OnlineJoinRefusal::RoundFull);
            }
        }

        // Nothing has changed so far - from here on, the writes
        if ($joiner === null) {
            if ($player !== null) {
                $joiner = $this->competitionSelfJoin->takeOwnRow($competition, $player, ParticipantLinkMethod::JoinLink);
            } else {
                $joiner = new CompetitionParticipant(
                    id: Uuid::uuid7(),
                    name: $joinerName,
                    country: $country,
                    competition: $competition,
                    source: ParticipantSource::JoinLink,
                );
                $this->participantRepository->save($joiner);
            }

            if ($registration !== null) {
                $joiner->register($registration, $now);
            }
        }

        // An entry of a registration they cancelled that holds an online record is used again (RoundRegistrations::enter())
        $joinerRound = $this->participantRoundRepository->findOfParticipantInRound($joiner->id->toString(), $round->id->toString())
            ?? new CompetitionParticipantRound(Uuid::uuid7(), $joiner, $round);
        $this->participantRoundRepository->save($joinerRound);
        // Where people choose their rounds: they waited for other rounds only - this one has a place, so they are going now
        $this->roundRegistrations->entriesMade($joinerRound);

        if ($joiner->country === null && $country !== null) {
            $joiner->updateCountry($country);
        }

        if ($email !== null) {
            $joiner->updateEmail($email);
        }

        if ($joiner->isGoing()) {
            if ($player !== null) {
                $this->competitionSelfJoin->handOwnLink($joiner);
            } elseif ($joiner->onlineToken === null) {
                $joiner->assignOnlineToken(OnlineToken::generate(), $now);
            }
        }

        if ($round->category !== RoundCategory::Solo) {
            $this->teamSetUp->addMembers($this->teamSetUp->create($round, $joinerRound, $teamName), $members, $country, $registration, $player);
        }

        // The open pages of the event: a new name for `people`, a new entry for the live boards (after the commit)
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($round->competition->id->toString(), boardToo: true), [new DispatchAfterCurrentBusStamp()]);

        if ($email !== null && $joiner->onlineToken !== null) {
            $this->messageBus->dispatch(
                new SendOnlineJoinLinkEmail($joiner->id->toString(), $round->id->toString(), $message->locale),
                [new DispatchAfterCurrentBusStamp()],
            );
        }

        return new OnlineJoinOutcome(
            participantId: $joiner->id->toString(),
            roundId: $round->id->toString(),
            onlineToken: $joiner->isGoing() ? $joiner->onlineToken : null,
            waitlisted: $joiner->isGoing() === false,
        );
    }

    /**
     * @param list<OnlineJoinMember> $members
     * @return list<OnlineJoinMember> trimmed
     *
     * @throws OnlineJoinRefused
     */
    private function checkedMembers(CompetitionRound $round, array $members, null|Player $player): array
    {
        [$min, $max] = match ($round->category) {
            RoundCategory::Solo => [0, 0],
            RoundCategory::Duo => [1, 1],
            RoundCategory::Team => [1, ($round->teamSize ?? self::UNSET_TEAM_SIZE_MAX) - 1],
        };

        if (count($members) > $max) {
            throw new OnlineJoinRefused(OnlineJoinRefusal::TooManyMembers);
        }

        if (count($members) < $min) {
            throw new OnlineJoinRefused(OnlineJoinRefusal::TooFewMembers, count($members));
        }

        $offered = null;
        $picked = [];
        $checked = [];

        foreach ($members as $index => $member) {
            $name = self::checkedName($member->name, $index);

            if ($member->pickedPlayerId !== null) {
                // Only a signed-in joiner picks, and only from the people the form offered them
                $offered ??= $player !== null ? $this->coPuzzlers->offeredTo($player->id->toString()) : [];

                if (isset($offered[$member->pickedPlayerId]) === false) {
                    throw new OnlineJoinRefused(OnlineJoinRefusal::PickNotOffered, $index);
                }

                if (isset($picked[$member->pickedPlayerId])) {
                    throw new OnlineJoinRefused(OnlineJoinRefusal::PickedTwice, $index);
                }

                // Asked for a place they could only take by leaving their own entry - or holding two
                if ($this->competitionSelfJoin->isPlayerEnteredInRound($member->pickedPlayerId, $round->id->toString())) {
                    throw new OnlineJoinRefused(OnlineJoinRefusal::PickAlreadyIn, $index);
                }

                $picked[$member->pickedPlayerId] = true;
            }

            $checked[] = new OnlineJoinMember($name, $member->pickedPlayerId);
        }

        return $checked;
    }

    /**
     * @throws OnlineJoinRefused
     */
    private static function checkedName(null|string $name, null|int $memberIndex): string
    {
        $name = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $name ?? ''));

        if ($name === '') {
            throw new OnlineJoinRefused(OnlineJoinRefusal::NameMissing, $memberIndex);
        }

        if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new OnlineJoinRefused(OnlineJoinRefusal::NameTooLong, $memberIndex);
        }

        return $name;
    }

    private static function cleanCountry(null|string $country): null|string
    {
        return CountryCode::fromCode($country === null ? null : trim($country))?->name;
    }

    /**
     * The signed-in player's live row at the event - their own, or the organiser's row they are linked to (the oldest
     * link first) - so a second round never makes a second row. Null: none, takeOwnRow() makes one.
     */
    private function playersRowAt(Competition $competition, Player $player): null|CompetitionParticipant
    {
        $connections = $this->getCompetitionParticipants->getPlayerConnections($competition->id->toString(), $player->id->toString());

        return $connections === [] ? null : $this->participantRepository->get($connections[0]);
    }

    /**
     * The participant whose personal link this browser holds - only a live row of this very event
     */
    private function knownGuest(Competition $competition, null|string $token): null|CompetitionParticipant
    {
        if ($token === null || $token === '') {
            return null;
        }

        try {
            $participant = $this->participantRepository->getByOnlineToken($token);
        } catch (OnlineLinkNotFound) {
            return null;
        }

        // A guest's own row only: a row linked to a player is theirs, whatever browser still holds its link
        if ($participant->isDeleted() || $participant->player !== null || $participant->competition->id->equals($competition->id) === false) {
            return null;
        }

        return $participant;
    }

    /**
     * @throws OnlineJoinRefused
     */
    private function newRegistrationStatus(Competition $competition, int $newRows): RegistrationStatus
    {
        // The token is the right: a draft's link takes registrations like a public event's page would
        $availability = $competition->registrationAvailability($this->clock->now(), true);

        if ($availability !== RegistrationAvailability::Open) {
            throw new OnlineJoinRefused(OnlineJoinRefusal::RegistrationClosed);
        }

        $counts = $this->countCompetitionRegistrations->of($competition->id->toString());

        // A pair/team goes together: all of them hold a spot, or all of them wait
        if ($competition->capacity !== null && $counts->placesTaken() + $newRows > $competition->capacity) {
            return RegistrationStatus::Waitlisted;
        }

        return RegistrationStatus::Reserved;
    }
}

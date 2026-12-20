<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionJoinInvite;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineJoinRefused;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Message\JoinOnlineRound;
use SpeedPuzzling\Web\Message\SendCompetitionJoinInviteEmail;
use SpeedPuzzling\Web\Message\SendOnlineJoinLinkEmail;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\CompetitionJoinInviteRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\OnlineJoinOutcome;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineJoinCoPuzzlers;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\NotificationType;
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
 * Then the round entries, for a pair/team a CompetitionTeam whose online entry is the joiner's (the captain), a personal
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
        private CompetitionTeamRepository $teamRepository,
        private CompetitionJoinInviteRepository $joinInviteRepository,
        private NotificationRepository $notificationRepository,
        private PlayerRepository $playerRepository,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private CountCompetitionRegistrations $countCompetitionRegistrations,
        private GetUserBlocks $getUserBlocks,
        private OnlineJoinCoPuzzlers $coPuzzlers,
        private CompetitionSelfJoin $competitionSelfJoin,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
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

        if (OnlineJoinWindow::isOpen($onlineRound, $now) === false) {
            throw new OnlineJoinRefused(OnlineJoinRefusal::JoiningClosed);
        }

        $round = $onlineRound->round;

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

        $joinerRound = new CompetitionParticipantRound(Uuid::uuid7(), $joiner, $round);
        $this->participantRoundRepository->save($joinerRound);

        if ($round->category !== RoundCategory::Solo) {
            $this->setUpTeam($round, $joinerRound, $teamName, $members, $country, $registration, $player);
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
     * The pair/team (§3.4 step 5): the team, the joiner as its captain (the member row holding the team's online entry),
     * a row per partner - typed partners with a claim link to share, picks as the name the joiner saw plus a request to
     * the picked player.
     *
     * @param list<OnlineJoinMember> $members
     */
    private function setUpTeam(
        CompetitionRound $round,
        CompetitionParticipantRound $joinerRound,
        null|string $teamName,
        array $members,
        null|string $country,
        null|RegistrationStatus $registration,
        null|Player $joiningPlayer,
    ): void {
        $now = $this->clock->now();
        $competition = $round->competition;
        $team = new CompetitionTeam(Uuid::uuid7(), $round, $teamName);
        $this->teamRepository->save($team);
        $joinerRound->assignToTeam($team);
        // The joiner is the captain from the start (join-link.md "As built: Stream B"): the team's online entry lives on their row
        $team->claimOnlineCaptain($joinerRound);

        $pickedIds = array_values(array_filter(array_map(static fn (OnlineJoinMember $member): null|string => $member->pickedPlayerId, $members)));
        // A picked player who blocks the joiner is never asked - the member stays the name, nobody can tell
        $blockers = $joiningPlayer !== null && $pickedIds !== [] ? $this->getUserBlocks->blockersOf([$joiningPlayer->id->toString()]) : [];

        foreach ($members as $member) {
            $participant = new CompetitionParticipant(
                id: Uuid::uuid7(),
                name: $member->name,
                country: $country,
                competition: $competition,
                source: ParticipantSource::JoinLink,
            );
            $this->participantRepository->save($participant);

            if ($registration !== null) {
                $participant->register($registration, $now);
            }

            $memberRound = new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round, $team);
            $this->participantRoundRepository->save($memberRound);

            if ($member->pickedPlayerId === null) {
                $participant->assignClaimToken(OnlineToken::generate());

                continue;
            }

            if (in_array($member->pickedPlayerId, $blockers, true)) {
                continue;
            }

            $picked = $this->playerRepository->get($member->pickedPlayerId);
            $invite = new CompetitionJoinInvite(Uuid::uuid7(), $memberRound, $picked, $joiningPlayer, $now);
            $this->joinInviteRepository->save($invite);

            $this->notificationRepository->save(new Notification(
                Uuid::uuid7(),
                $picked,
                NotificationType::CompetitionJoinInvited,
                $now,
                actorPlayer: $joiningPlayer,
                targetCompetitionParticipant: $participant,
            ));

            $this->messageBus->dispatch(new SendCompetitionJoinInviteEmail($invite->id->toString()), [new DispatchAfterCurrentBusStamp()]);
        }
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
        $name = trim((string) preg_replace('/\s+/u', ' ', $name ?? ''));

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
        if ($competition->capacity !== null && $counts->spotsTaken + $newRows > $competition->capacity) {
            return RegistrationStatus::Waitlisted;
        }

        return RegistrationStatus::Reserved;
    }
}

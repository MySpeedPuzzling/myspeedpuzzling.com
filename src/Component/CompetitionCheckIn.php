<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Message\CheckInParticipant;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Message\MarkParticipantPaid;
use SpeedPuzzling\Web\Message\UndoParticipantCheckIn;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionParticipantsForManagement;
use SpeedPuzzling\Web\Query\GetParticipantTeamNames;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\ManageableCompetitionParticipant;
use SpeedPuzzling\Web\Results\NotInRound;
use SpeedPuzzling\Web\Results\RoundPlacesToGive;
use SpeedPuzzling\Web\Results\RoundRegistrant;
use SpeedPuzzling\Web\Results\WholeTeamLine;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\WholeTeamByHand;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PostHydrate;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * Event-day check-in (managed registration, docs/features/competitions-management/registration.md): everybody holding
 * a spot - the waitlist is not here. Somebody not linked to a profile can be shown their personal claim link as a QR
 * (`claimLinks`, the claim-qr Stimulus controller around the component). Every action re-checks the maintainer and looks the participant up in this event.
 */
#[AsLiveComponent]
final class CompetitionCheckIn
{
    use DefaultActionTrait;

    #[LiveProp]
    public string $competitionId = '';

    #[LiveProp(writable: true)]
    public string $searchQuery = '';

    /** Only the people not here yet */
    #[LiveProp(writable: true)]
    public bool $onlyMissing = false;

    /** The person ticked last, or the pair or team, stays in the "not here yet" list - a wrong tick is undone where it happened */
    #[LiveProp]
    public null|string $tickedLast = null;

    /**
     * Unlinked people get "Not linked · Show QR" - their personal claim link on the organiser's phone
     * (docs/features/competitions-management/participant-linking.md §7.4). Off on an event with online timing, whose
     * personal links do the same (§5.6). Set by the page, not by the browser.
     */
    #[LiveProp]
    public bool $claimLinks = false;

    /** The event asks an entry fee: who has not paid is said - without one a payment can only be noted */
    #[LiveProp]
    public bool $feeDue = true;

    /** People choose their rounds (registration.md "Per round"): here and paid are of this round, whose people are listed */
    #[LiveProp]
    public null|string $roundId = null;

    /** The pair or team whose free place a name is being written for */
    #[LiveProp]
    public null|string $writingFor = null;

    #[LiveProp(writable: true)]
    public string $writtenName = '';

    /** The name could not be put there: too long, or the place is gone */
    public bool $isNameRefused = false;

    /** @var array<ManageableCompetitionParticipant> */
    public array $participants = [];

    /** @var list<WholeTeamLine> of a round where one person registers the whole pair or team, empty everywhere else */
    public array $wholeTeams = [];

    /** ... and which of the two it is */
    public null|RoundCategory $wholeTeamKind = null;

    /** @var array<string, RoundRegistrant> participant id => their place in the round */
    private array $places = [];

    /** @var array<string, RoundRegistrant> participant id => their wait for it, in its order */
    private array $waiting = [];

    /** @var list<ManageableCompetitionParticipant> of the event, without a place in the round */
    private array $others = [];

    /** @var array<string, list<string>> participant id => the names of their pairs and teams */
    public array $teamNames = [];

    public int $checkedInCount = 0;
    public int $totalCount = 0;

    public function __construct(
        private readonly GetCompetitionParticipantsForManagement $getParticipants,
        private readonly GetParticipantTeamNames $getParticipantTeamNames,
        private readonly GetRoundRegistrations $getRoundRegistrations,
        private readonly GetRegistrationRounds $getRegistrationRounds,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly CountCompetitionRegistrations $countCompetitionRegistrations,
        private readonly WholeTeamByHand $wholeTeamByHand,
        private readonly MessageBusInterface $messageBus,
        private readonly Security $security,
    ) {
    }

    /**
     * Every Live request is a request of its own - a maintainer removed meanwhile must not keep checking people in.
     */
    #[PostHydrate]
    public function denyAccessUnlessMaintainer(): void
    {
        if (!$this->security->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $this->competitionId)) {
            throw new AccessDeniedHttpException();
        }
    }

    #[PostMount]
    #[PreReRender]
    public function loadData(): void
    {
        $everybody = $this->getParticipants->all($this->competitionId);
        $this->participants = array_values(array_filter(
            $everybody,
            static fn (ManageableCompetitionParticipant $participant): bool => $participant->registrationStatus !== RegistrationStatus::Waitlisted,
        ));

        if ($this->roundId !== null) {
            $this->places = $this->waiting = [];

            foreach ($this->getRoundRegistrations->ofRound($this->competitionId, $this->roundId) as $registrant) {
                if ($registrant->isWaiting()) {
                    $this->waiting[$registrant->participantId] = $registrant;
                } else {
                    $this->places[$registrant->participantId] = $registrant;
                }
            }

            $this->participants = array_values(array_filter(
                $this->participants,
                fn (ManageableCompetitionParticipant $participant): bool => isset($this->places[$participant->participantId]),
            ));
            $this->others = array_values(array_filter(
                $everybody,
                fn (ManageableCompetitionParticipant $participant): bool => isset($this->places[$participant->participantId]) === false,
            ));
            $isOfWholeTeams = array_any($this->places, static fn (RoundRegistrant $registrant): bool => $registrant->team !== null);
            $this->wholeTeams = $isOfWholeTeams ? WholeTeamLine::of(array_values($this->places)) : [];
            $this->wholeTeamKind = $isOfWholeTeams ? $this->getRegistrationRounds->ofCompetition($this->competitionId)[strtolower($this->roundId)]->category : null;
        }

        $this->teamNames = $this->getParticipantTeamNames->ofCompetition($this->competitionId);
        $this->totalCount = count($this->participants);
        $this->checkedInCount = count(array_filter($this->participants, $this->isHere(...)));
    }

    public function isHere(ManageableCompetitionParticipant $participant): bool
    {
        return $this->roundId !== null
            ? ($this->places[$participant->participantId] ?? null)?->checkedInAt !== null
            : $participant->checkedInAt !== null;
    }

    public function isPaid(ManageableCompetitionParticipant $participant): bool
    {
        return $this->roundId !== null
            ? ($this->places[$participant->participantId] ?? null)?->isPaid() === true
            : $participant->registrationStatus === RegistrationStatus::Paid;
    }

    /**
     * @return array<ManageableCompetitionParticipant>
     */
    public function getVisibleParticipants(): array
    {
        return array_values(array_filter(
            $this->participants,
            fn (ManageableCompetitionParticipant $participant): bool => ($this->onlyMissing === false || $this->isHere($participant) === false || $this->isTickedLast($participant->participantId))
                && $this->isSearchedFor($participant),
        ));
    }

    private function isTickedLast(string $participantId): bool
    {
        return $this->tickedLast !== null && in_array($this->tickedLast, [$participantId, ($this->places[$participantId] ?? null)?->team?->teamId], true);
    }

    /**
     * The pairs and teams somebody of is on the list as it is now: searched for, or not here yet
     *
     * @return list<WholeTeamLine>
     */
    public function getVisibleTeams(): array
    {
        return array_values(array_filter($this->wholeTeams, fn (WholeTeamLine $line): bool => $this->peopleOf($line) !== []));
    }

    /**
     * @return list<ManageableCompetitionParticipant> as they are on the list as it is now
     */
    public function peopleOf(WholeTeamLine $line): array
    {
        $ids = array_map(static fn (RoundRegistrant $person): string => $person->participantId, $line->people);
        $people = array_values(array_filter($this->getVisibleParticipants(), static fn (ManageableCompetitionParticipant $participant): bool => in_array($participant->participantId, $ids, true)));
        usort($people, static fn (ManageableCompetitionParticipant $one, ManageableCompetitionParticipant $other): int => array_search($one->participantId, $ids, true) <=> array_search($other->participantId, $ids, true));

        return $people;
    }

    /** A free place is somebody to ask about, never somebody who is missing or searched for */
    public function showsFreePlaces(): bool
    {
        return $this->onlyMissing === false && trim($this->searchQuery) === '';
    }

    /**
     * Searched for at the door of a round they have no place in: where they are instead, or their number on its waitlist
     *
     * @return list<NotInRound>
     */
    public function getNotInRound(): array
    {
        if ($this->roundId === null || mb_strlen(trim($this->searchQuery)) < 2) {
            return [];
        }

        $found = array_slice(array_values(array_filter($this->others, $this->isSearchedFor(...))), 0, 5);

        if ($found === []) {
            return [];
        }

        $registrations = $this->getRoundRegistrations->ofCompetition($this->competitionId);
        $rounds = $this->getRegistrationRounds->ofCompetition($this->competitionId);

        $toGive = $this->waiting !== [] ? new RoundPlacesToGive(
            $rounds[strtolower($this->roundId)],
            $this->countCompetitionRegistrations->of($this->competitionId),
            $this->getCompetitionEvents->byId($this->competitionId)->capacity,
        ) : null;
        $first = array_first($this->waiting)->name ?? '';

        return array_map(function (ManageableCompetitionParticipant $participant) use ($registrations, $rounds, $toGive, $first): NotInRound {
            $waits = $this->waiting[$participant->participantId] ?? null;

            return new NotInRound(
                participantId: $participant->participantId,
                name: $participant->participantName,
                waitlistPosition: $waits?->waitlistPosition,
                roundNames: array_values(array_map(
                    static fn (RoundRegistrant $registrant): string => $rounds[$registrant->roundId]->name,
                    ($registrations[$participant->participantId] ?? null)?->places() ?? [],
                )),
                question: $waits !== null ? $toGive?->question($waits, $first) : null,
                wholeTeam: $waits?->team !== null ? $rounds[$waits->roundId]->category : null,
                waitsWith: $this->waitingTeamOf($participant->participantId),
            );
        }, $found);
    }

    /**
     * @return list<string> the name of the pair or team they wait with, and whom they wrote down
     */
    private function waitingTeamOf(string $participantId): array
    {
        $team = ($this->waiting[$participantId] ?? null)?->team;

        return $team !== null ? [...($team->name !== null ? [$team->name] : []), ...$team->teammates] : [];
    }

    private function isSearchedFor(ManageableCompetitionParticipant $participant): bool
    {
        $query = mb_strtolower(trim($this->searchQuery));

        return $query === '' || str_contains(mb_strtolower($participant->participantName), $query)
            || ($participant->playerName !== null && str_contains(mb_strtolower($participant->playerName), $query))
            || array_any($this->teamNames[$participant->participantId] ?? [], static fn (string $name): bool => str_contains(mb_strtolower($name), $query))
            // Written down for a pair or team that waits: on no list yet, and standing at the door
            || array_any($this->waitingTeamOf($participant->participantId), static fn (string $name): bool => str_contains(mb_strtolower($name), $query));
    }

    #[LiveAction]
    public function checkIn(#[LiveArg] string $participantId): void
    {
        // Throws for a participant of another competition
        $participant = $this->getParticipants->byId($this->competitionId, $participantId);

        $this->messageBus->dispatch($this->roundId !== null
            ? new ManageRoundRegistration($this->competitionId, $participant->participantId, RoundRegistrationAction::CheckIn, $this->roundId)
            : new CheckInParticipant(
                competitionId: $this->competitionId,
                participantId: $participant->participantId,
            ));
        $this->tickedLast = $participant->participantId;
    }

    /** Everybody known of a pair or team is here */
    #[LiveAction]
    public function checkInTeam(#[LiveArg] string $teamId): void
    {
        $line = $this->teamInRound($teamId);

        if ($line === null || $this->roundId === null) {
            return;
        }

        foreach ($line->people as $person) {
            if ($person->checkedInAt === null) {
                $this->messageBus->dispatch(new ManageRoundRegistration($this->competitionId, $person->participantId, RoundRegistrationAction::CheckIn, $this->roundId));
            }
        }

        $this->tickedLast = $line->team?->teamId;
    }

    /** "Write a name" at a free place, and its "Cancel" */
    #[LiveAction]
    public function writeFor(#[LiveArg] null|string $teamId = null): void
    {
        $this->writingFor = $teamId;
        $this->writtenName = '';
    }

    #[LiveAction]
    public function writeDown(): void
    {
        $teamId = $this->writingFor;
        $line = $teamId !== null ? $this->teamInRound($teamId) : null;
        $name = trim($this->writtenName);

        if ($name === '') {
            return;
        }

        if (
            $teamId === null || $line === null || $this->roundId === null || $line->freePlaces() === 0 || mb_strlen($name) > RegistrationQuestion::PERSON_NAME_MAX_LENGTH
            || $this->wholeTeamByHand->writeDown($this->competitionId, $this->roundId, $teamId, $name) === false
        ) {
            $this->isNameRefused = true;

            return;
        }

        $this->writeFor();
    }

    private function teamInRound(string $teamId): null|WholeTeamLine
    {
        $people = $this->roundId === null ? [] : array_filter(
            $this->getRoundRegistrations->ofRound($this->competitionId, $this->roundId),
            static fn (RoundRegistrant $registrant): bool => $registrant->isWaiting() === false && $registrant->team?->teamId === $teamId,
        );

        return WholeTeamLine::of(array_values($people))[0] ?? null;
    }

    #[LiveAction]
    public function undoCheckIn(#[LiveArg] string $participantId): void
    {
        $participant = $this->getParticipants->byId($this->competitionId, $participantId);

        $this->messageBus->dispatch($this->roundId !== null
            ? new ManageRoundRegistration($this->competitionId, $participant->participantId, RoundRegistrationAction::UndoCheckIn, $this->roundId)
            : new UndoParticipantCheckIn(
                competitionId: $this->competitionId,
                participantId: $participant->participantId,
            ));
    }

    #[LiveAction]
    public function markPaid(#[LiveArg] string $participantId): void
    {
        $participant = $this->getParticipants->byId($this->competitionId, $participantId);

        $this->messageBus->dispatch($this->roundId !== null
            ? new ManageRoundRegistration($this->competitionId, $participant->participantId, RoundRegistrationAction::MarkPaid, $this->roundId)
            : new MarkParticipantPaid(
                competitionId: $this->competitionId,
                participantId: $participant->participantId,
            ));
    }

    /** Somebody at the door who waits for this round - the organiser lets them in */
    #[LiveAction]
    public function givePlace(#[LiveArg] string $participantId): void
    {
        if ($this->roundId === null) {
            return;
        }

        $participant = $this->getParticipants->byId($this->competitionId, $participantId);

        $this->messageBus->dispatch(new ManageRoundRegistration($this->competitionId, $participant->participantId, RoundRegistrationAction::GivePlace, $this->roundId));
    }
}

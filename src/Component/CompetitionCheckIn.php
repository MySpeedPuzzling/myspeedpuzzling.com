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
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Value\RegistrationStatus;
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

    /** The person ticked last stays in the "not here yet" list - a wrong tick is undone where it happened */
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

    /** @var array<ManageableCompetitionParticipant> */
    public array $participants = [];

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
            fn (ManageableCompetitionParticipant $participant): bool => ($this->onlyMissing === false || $this->isHere($participant) === false || $participant->participantId === $this->tickedLast)
                && $this->isSearchedFor($participant),
        ));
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
            );
        }, $found);
    }

    private function isSearchedFor(ManageableCompetitionParticipant $participant): bool
    {
        $query = mb_strtolower(trim($this->searchQuery));

        return $query === '' || str_contains(mb_strtolower($participant->participantName), $query)
            || ($participant->playerName !== null && str_contains(mb_strtolower($participant->playerName), $query))
            || array_any($this->teamNames[$participant->participantId] ?? [], static fn (string $name): bool => str_contains(mb_strtolower($name), $query));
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

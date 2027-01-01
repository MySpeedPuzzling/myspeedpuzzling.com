<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Events\RegistrationPlacesChanged;
use SpeedPuzzling\Web\Value\ClaimInvitationSkip;
use SpeedPuzzling\Web\Value\ParticipantEmail;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantNames\PersonalExternalId;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationStatus;

#[Entity]
class CompetitionParticipant implements EntityWithEvents
{
    use HasEvents;

    public const int ORGANIZER_NOTE_MAX_LENGTH = 255;

    /** At most one claim invitation per person in this time (participant-linking.md R8) */
    public const string CLAIM_INVITATION_EVERY = '24 hours';

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $connectedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    public null|Player $player = null;

    /**
     * How the current link was made (docs/features/competitions-management/participant-linking.md §3.1) - written by
     * ParticipantLinks only (ParticipantLinkCoverageTest). Null = not linked, or linked before this was recorded.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, length: 20, nullable: true, enumType: ParticipantLinkMethod::class)]
    public null|ParticipantLinkMethod $connectedVia = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $remoteId = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $externalId = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $deletedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, nullable: true, enumType: RegistrationStatus::class)]
    public null|RegistrationStatus $registrationStatus = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $registeredAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $paidAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $checkedInAt = null;

    /** Private to the event's maintainers, never shown publicly */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: self::ORGANIZER_NOTE_MAX_LENGTH, nullable: true)]
    public null|string $organizerNote = null;

    /**
     * The personal link of an online competition (OnlineToken, docs/features/online-competitions/README.md §5.4): who
     * holds it competes as this participant - the token is the access right. Null until the organiser turns online
     * timing on; assignOnlineToken() again = a new link, the old one stops working.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 32, unique: true, nullable: true)]
    public null|string $onlineToken = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $onlineTokenCreatedAt = null;

    /**
     * The connected player showed that the personal link is theirs (docs/features/online-competitions/README.md §5.4):
     * they opened it signed in (ConfirmOnlineLink, from compete_connect) or made the row themselves ("I'm going",
     * JoinCompetitionHandler). Only then does the event page hand them the link ("Open my competition page") - a row
     * claimed from the organiser's list is no proof of holding its link. Every new connection clears it (connect(),
     * disconnect()); hasConfirmedOnlineLink() also checks it is not older than the connection.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $onlineLinkConfirmedAt = null;

    /**
     * The personal claim link's secret (docs/features/competitions-management/participant-linking.md D5, §3.1 -
     * OnlineToken's format): who opens `/claim/{token}` signed in is linked to this participant at once, under every claim
     * policy - the organiser handed it to one person. Made on demand for unlinked people (GenerateParticipantClaimTokens),
     * a new one in place of the old with "New link" (RegenerateParticipantClaimToken). An unlink clears it only when the
     * link being undone was made with it (R6, disconnect()) - a used link never links a second person, a printed slip of
     * somebody the organiser linked by hand keeps working.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 32, unique: true, nullable: true)]
    public null|string $claimToken = null;

    /**
     * The organiser's address for the person (participant-linking.md D15, §3.1) - private like the note: only the
     * event's organisers see it, used only for the claim invitation. Canonical (ParticipantEmail). Erased 60 days after
     * the event's last day (EraseParticipantEmails).
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: ParticipantEmail::MAX_LENGTH, nullable: true)]
    public null|string $email = null;

    /**
     * When the person ticked at the registration that they have read the organiser's privacy text (registration.md "Who
     * gets my data?") - null = they were not asked
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $privacyTickedAt = null;

    /**
     * The number the person gave when they registered (registration.md "Phone number") - personal data only the event's
     * organisers see, in the participants sheet and its export
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 32, nullable: true)]
    public null|string $phone = null;

    /**
     * Their answers to the organiser's own questions (registration.md "Own questions"). Reading it is a statement: only at an
     * event that has questions (Competition::$registrationHasOwnQuestions).
     *
     * @var Collection<int, CompetitionRegistrationAnswer>
     */
    #[OneToMany(targetEntity: CompetitionRegistrationAnswer::class, mappedBy: 'participant', cascade: ['persist'], orphanRemoval: true)]
    public Collection $ownRegistrationAnswers;

    /**
     * Which of them the person has changed since, for the organisers. Read like the answers only at an event that has questions.
     *
     * @var Collection<int, CompetitionRegistrationChange>
     */
    #[OneToMany(targetEntity: CompetitionRegistrationChange::class, mappedBy: 'participant', cascade: ['persist'], orphanRemoval: true)]
    public Collection $ownAnswerChanges;

    /** The last claim invitation sent to the person (SendParticipantClaimInvitations) */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $claimInvitedAt = null;

    /** The person's one-click "no more invitations for this event" (RefuseParticipantClaimInvitations) */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $claimInvitationsRefusedAt = null;

    /** The last e-mail about answers they still owe the organisers (SendAnswerReminders), and how many there were */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $answersRemindedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, options: ['default' => 0])]
    public int $answerReminders = 0;

    /** The person's "No more reminders from this event" (RefuseAnswerReminders) - no organiser is told whose it is */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $answerRemindersRefusedAt = null;

    /**
     * The person withdrew their consent to the online competition's evidence photos (docs/features/online-competitions/
     * media-consent-withdrawal.md): from then on no new photo of this entry is accepted (RegisterOnlineMediaHandler) and
     * the ones taken are deleted (DeleteOnlineMediaOfParticipant). Set by an admin on the person's request
     * (WithdrawOnlineMediaConsent); the first moment stays. Per entry: another event asks for the consent again.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $onlineMediaConsentWithdrawnAt = null;

    /**
     * "Make my time-lapse" (docs/features/online-competitions/venue.md §5, venue-parts.md §2 "Get ready"): the person's
     * own consent to the time-lapse pictures of camera rounds, apart from the evidence photos - when it was given; null =
     * not given (the default) or switched off again, and RegisterOnlineMediaHandler takes no `timelapse_chunk`. A
     * withdrawn media consent outranks it (hasWithdrawnOnlineMediaConsent()). Changed by ChangeOnlineTimelapseConsent.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $onlineTimelapseConsentAt = null;

    /**
     * The organisers hid the person's name from the public (docs/features/competitions-management/hidden-names.md):
     * every public page, screen and API answer says "Hidden Puzzler" - no flag, no profile, nothing to connect - while
     * the time and the place stay. The organisers' own tools keep the name. Null = shown like everybody's.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $nameHiddenAt = null;

    /**
     * An admin deleted the name for good on the person's formal request (hidden-names.md "Deleting a name"): it is known
     * nowhere any more, the organisers read what stands in its place, and nothing writes a name here again. Always
     * hidden from the public too.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $nameDeletedAt = null;

    /**
     * What an import recognises the deleted name by (DeletedNameKey - a keyed hash, the name cannot be read from it):
     * the organiser's list still has them, and that row is this one, without its name.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 64, nullable: true)]
    public null|string $deletedNameKey = null;

    /**
     * "Add my result to my profile" (docs/features/online-competitions/venue-parts.md §1): the person's own switch, on
     * the get-ready screen and in the window after Done. Null = never asked - then nothing goes to the profile by itself
     * (also everybody of rounds before the switch existed); "I'm ready" writes the value the switch shows, so "on by
     * default" is a decision the person saw. Read by AddOnlineResultToProfileHandler only for a linked, proven player.
     */
    #[Column(nullable: true)]
    public null|bool $onlineResultToProfile = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public string $name,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|string $country,
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Competition $competition,
        #[Column(type: Types::STRING, enumType: ParticipantSource::class, options: ['default' => 'imported'])]
        public ParticipantSource $source = ParticipantSource::Imported,
    ) {
        $this->ownRegistrationAnswers = new ArrayCollection();
        $this->ownAnswerChanges = new ArrayCollection();
    }

    /**
     * Call through ParticipantLinks (it logs the link - ParticipantLinkCoverageTest scans src/). The method defaults to
     * `organiser` only for tests and fixtures setting up an organiser's list (R12): every link of the application passes
     * its own, and `organiser` keeps what such a link may do today (a link made after a round started may still propose
     * a time - R3 refuses only `claim` and unrecorded links).
     */
    public function connect(Player $player, DateTimeImmutable $connectedAt, ParticipantLinkMethod $via = ParticipantLinkMethod::Organiser): void
    {
        $this->player = $player;
        $this->connectedAt = $connectedAt;
        $this->connectedVia = $via;
        // Whoever is connected now has not shown they hold the personal link yet
        $this->onlineLinkConfirmedAt = null;
    }

    /**
     * Already linked to this player - re-picking your own participant changes nothing (connect() would move
     * connectedAt to now, and a link newer than a round's start may not propose times - TimeProposalOwnership, P1F).
     */
    public function isConnectedTo(Player $player): bool
    {
        return $this->player !== null && $this->player->id->equals($player->id);
    }

    /**
     * Call through ParticipantLinks. The organiser vouches for a link the player made by picking a name: the same player,
     * linked since the same moment - only whose word it is changes.
     */
    public function confirmLink(): void
    {
        $this->connectedVia = ParticipantLinkMethod::Organiser;
    }

    /**
     * Call through ParticipantLinks. Whatever the link was made with goes with it: the claim token only when the link was
     * made with it (`claim_link`, R6) - a used claim link never links a second person; any other link leaves the token
     * as it is, so the slip the organiser printed or the link they sent keeps working for the right person.
     */
    public function disconnect(): void
    {
        if ($this->connectedVia === ParticipantLinkMethod::ClaimLink) {
            $this->claimToken = null;
        }

        $this->player = null;
        $this->connectedAt = null;
        $this->connectedVia = null;
        $this->onlineLinkConfirmedAt = null;
        // Answered by the person who is let go of, not by the name on the organiser's list
        $this->forgetRegistrationAnswers();
    }

    /** What the person answered when they registered (RegistrationQuestions) */
    public function answerRegistration(RegistrationAnswers $answers, DateTimeImmutable $at): void
    {
        $this->privacyTickedAt = $answers->privacyTicked ? $at : null;
        // Asked and left empty: a number the organiser wrote down for them stays
        $this->phone = $answers->phoneNumber() ?? $this->phone;
    }

    public function updatePhone(null|string $phone): void
    {
        if ($this->isNameDeleted() === false) {
            $this->phone = $phone;
        }
    }

    /** The same person at the same event goes on with this row (CompetitionSelfJoin): what they answered goes along */
    public function takeRegistrationAnswersOf(self $before): void
    {
        $this->privacyTickedAt ??= $before->privacyTickedAt;
        $this->phone ??= $before->phone;
        $this->takeOwnAnswersOf($before);
        // Hidden from the public stays hidden (hidden-names.md)
        $this->nameHiddenAt ??= $before->nameHiddenAt;
    }

    /** To the organiser's own questions: the ones given on this row win, the others fill the gaps - what was not known yet, too */
    public function takeOwnAnswersOf(self $before): void
    {
        $this->takeOwnAnswers($before->competition->registrationHasOwnQuestions ? $before->ownRegistrationAnswers->toArray() : []);
    }

    /**
     * @param array<CompetitionRegistrationAnswer> $answers
     * @param array<CompetitionRegistrationAnswer> $forgotten what stood on this row until now, of a person let go of just before:
     *        written over, for Doctrine inserts before it deletes and a question has one answer of a row
     */
    public function takeOwnAnswers(array $answers, array $forgotten = []): void
    {
        foreach ($answers as $answer) {
            $given = $this->findOwnAnswerTo($answer->question);

            if ($given !== null) {
                if ($given->answer()->isOpen()) {
                    $given->becomeSameAs($answer);
                }

                continue;
            }

            $row = array_find($forgotten, static fn (CompetitionRegistrationAnswer $old): bool => $old->question->id->equals($answer->question->id));
            $row?->becomeSameAs($answer);
            $this->ownRegistrationAnswers->add($row ?? $answer->copyTo($this));
        }
    }

    /**
     * An empty answer takes the one they gave back: no answer is no row
     *
     * @param array<string, Player> $players by id, whoever of the people in it was picked from the suggestions
     */
    public function answerOwnQuestion(CompetitionRegistrationQuestion $question, RegistrationOwnAnswer $answer, DateTimeImmutable $at, array $players = []): void
    {
        $given = $this->findOwnAnswerTo($question);

        // Changed in place: Doctrine inserts before it deletes, and a question has one answer of a person
        if ($answer->isEmpty()) {
            $given?->whomItNamedIsNamedNoMore();
        }

        match (true) {
            $given !== null && $answer->isEmpty() => $this->ownRegistrationAnswers->removeElement($given),
            $given !== null => $given->change($answer, $at, $players),
            $answer->isEmpty() => null,
            default => $this->ownRegistrationAnswers->add(new CompetitionRegistrationAnswer(Uuid::uuid7(), $question, $this, $answer, $at, $players)),
        };
    }

    /** They did it themselves, after their registration (CompetitionRegistrationChange) */
    public function hasChangedAnswerTo(CompetitionRegistrationQuestion $question, DateTimeImmutable $at): void
    {
        $change = $this->ownAnswerChanges->findFirst(static fn (int $key, CompetitionRegistrationChange $change): bool => $change->question->id->equals($question->id));

        if ($change !== null) {
            $change->again($at);

            return;
        }

        $this->ownAnswerChanges->add(new CompetitionRegistrationChange(Uuid::uuid7(), $this, $question, $at));
    }

    /** Empty = they gave none */
    public function ownAnswerTo(CompetitionRegistrationQuestion $question): RegistrationOwnAnswer
    {
        return $this->findOwnAnswerTo($question)?->answer() ?? new RegistrationOwnAnswer();
    }

    private function findOwnAnswerTo(CompetitionRegistrationQuestion $question): null|CompetitionRegistrationAnswer
    {
        return $this->ownRegistrationAnswers->findFirst(static fn (int $key, CompetitionRegistrationAnswer $answer): bool => $answer->question->id->equals($question->id));
    }

    /**
     * As the row was before the organiser's yes that they take back (ApprovalUndo). What the person answered at their
     * registration is moved apart from it (giveAnswersBackTo())
     */
    public function goBackTo(
        null|Player $player,
        null|DateTimeImmutable $connectedAt,
        null|ParticipantLinkMethod $connectedVia,
        null|DateTimeImmutable $onlineLinkConfirmedAt,
        null|DateTimeImmutable $privacyTickedAt,
        null|DateTimeImmutable $deletedAt,
        null|RegistrationStatus $registrationStatus,
        null|DateTimeImmutable $registeredAt,
        null|DateTimeImmutable $paidAt,
        null|DateTimeImmutable $checkedInAt,
    ): void {
        $this->player = $player;
        $this->connectedAt = $connectedAt;
        $this->connectedVia = $connectedVia;
        $this->onlineLinkConfirmedAt = $onlineLinkConfirmedAt;
        $this->privacyTickedAt = $privacyTickedAt;
        $this->deletedAt = $deletedAt;
        $this->registrationStatus = $registrationStatus;
        $this->registeredAt = $registeredAt;
        $this->paidAt = $paidAt;
        $this->checkedInAt = $checkedInAt;
    }

    /**
     * What came along from the row with the organiser's yes goes back to it, as it is by now
     *
     * @param list<string> $questionIds
     */
    public function giveAnswersBackTo(self $row, bool $phone, array $questionIds): void
    {
        if ($phone) {
            $row->phone = $this->phone;
            $this->phone = null;
        }

        $answers = $this->ownRegistrationAnswers->filter(static fn (CompetitionRegistrationAnswer $answer): bool => in_array($answer->question->id->toString(), $questionIds, true))->toArray();
        $row->takeOwnAnswers(array_values($answers));

        foreach ($answers as $answer) {
            $this->ownRegistrationAnswers->removeElement($answer);
        }

        foreach ($this->competition->registrationHasOwnQuestions ? $this->ownAnswerChanges->toArray() : [] as $change) {
            if (in_array($change->question->id->toString(), $questionIds, true)) {
                $this->ownAnswerChanges->removeElement($change);
            }
        }
    }

    public function forgetRegistrationAnswers(): void
    {
        $this->privacyTickedAt = null;
        $this->phone = null;
        $this->forgetOwnAnswers();
    }

    public function forgetOwnAnswers(): void
    {
        if ($this->competition->registrationHasOwnQuestions) {
            $this->ownRegistrationAnswers->clear();
            $this->ownAnswerChanges->clear();
        }
    }

    public function updateRemoteId(string $remoteId): void
    {
        $this->remoteId = $remoteId;
    }

    public function updateExternalId(null|string $externalId): void
    {
        $this->externalId = $externalId;
    }

    public function updateName(string $name): void
    {
        // A deleted name never comes back: not by an import of the same list, a correction or an undo
        if ($this->isNameDeleted() === false) {
            $this->name = $name;
        }
    }

    public function hideName(DateTimeImmutable $at): void
    {
        $this->nameHiddenAt ??= $at;
    }

    public function showName(): void
    {
        if ($this->isNameDeleted() === false) {
            $this->nameHiddenAt = null;
        }
    }

    public function isNameDeleted(): bool
    {
        return $this->nameDeletedAt !== null;
    }

    /**
     * The name and everything else that says who it is, for good. The place in the rounds and the results stay. An external
     * id stays as well, so the organiser's next import finds this row and not a new person - unless it says who they are.
     *
     * @param string $deletedName DeletedName::withTag()
     * @param string $deletedNameKey DeletedNameKey::of() of the name that goes
     */
    public function deleteName(string $deletedName, string $deletedNameKey, DateTimeImmutable $at): void
    {
        if ($this->externalId !== null && PersonalExternalId::saysWhoItIs($this->externalId, $this->name)) {
            $this->externalId = null;
        }

        $this->name = $deletedName;
        $this->deletedNameKey ??= $deletedNameKey;
        $this->nameHiddenAt ??= $at;
        $this->nameDeletedAt = $at;
        $this->country = null;
        $this->email = null;
        $this->organizerNote = null;
        $this->remoteId = null;
        $this->claimToken = null;
        $this->claimInvitedAt = null;
        $this->forgetRegistrationAnswers();
    }

    public function updateCountry(null|string $country): void
    {
        if ($this->isNameDeleted() === false) {
            $this->country = $country;
        }
    }

    public function softDelete(DateTimeImmutable $deletedAt): void
    {
        $this->deletedAt = $deletedAt;

        // They name nobody any more
        if ($this->competition->registrationHasOwnQuestions) {
            $this->recordThat(new RegistrationPlacesChanged($this->competition->id->toString()));
        }
    }

    public function restore(): void
    {
        $this->deletedAt = null;
        $this->whomTheyNamedMayBeTold();
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }

    /**
     * A self-joined player found on the organizer's list: from now on the row is the organizer's,
     * so leaving the event disconnects it instead of deleting it.
     */
    public function markAsImported(): void
    {
        $this->source = ParticipantSource::Imported;
    }

    /**
     * A new registration to an event with managed registration (docs/features/competitions-management/registration.md):
     * reserved, or waitlisted when the event is full. A registration made again after cancelling starts fresh - not paid,
     * not checked in, at the end of the queue - but keeps when it was paid before: the organiser's record of a payment
     * they hold is never wiped by the player (the participants sheet shows it, "Mark paid" confirms it again).
     */
    public function register(RegistrationStatus $status, DateTimeImmutable $registeredAt): void
    {
        $this->registrationStatus = $status;
        $this->registeredAt = $registeredAt;
        $this->checkedInAt = null;
        $this->whomTheyNamedMayBeTold();
    }

    /**
     * A waitlist exists only on an event that manages registration (CompetitionParticipantGoing): a waitlisted row that
     * comes back on an event that does not - joining again, the organiser's restore - holds a spot like every other
     * "I'm going".
     */
    public function leaveWaitlistOfUnmanagedEvent(): void
    {
        if ($this->registrationStatus === RegistrationStatus::Waitlisted) {
            $this->registrationStatus = RegistrationStatus::Reserved;
        }
    }

    /**
     * Rows without a status (on the list before registration was managed, imported, "I'm going" before) hold a spot -
     * they read as reserved.
     */
    public function effectiveRegistrationStatus(): RegistrationStatus
    {
        return $this->registrationStatus ?? RegistrationStatus::Reserved;
    }

    public function markPaid(DateTimeImmutable $paidAt): void
    {
        $this->registrationStatus = RegistrationStatus::Paid;
        $this->paidAt = $paidAt;
        $this->whomTheyNamedMayBeTold();
    }

    public function unmarkPaid(): void
    {
        $this->registrationStatus = RegistrationStatus::Reserved;
        $this->paidAt = null;
    }

    /**
     * What they paid per round went with the registration they cancelled (RoundRegistrations::endPayments()): when they paid
     * stays the organiser's record, as after a cancelled registration for the whole event (register())
     */
    public function rememberEarlierPayment(DateTimeImmutable $paidAt): void
    {
        $this->paidAt = $paidAt;
    }

    /**
     * The one "is going" rule (CompetitionParticipantGoing) on the entity: not removed from the event, not waiting on
     * its waitlist.
     */
    public function isGoing(): bool
    {
        return $this->isDeleted() === false && $this->registrationStatus !== RegistrationStatus::Waitlisted;
    }

    public function promoteFromWaitlist(): void
    {
        $this->registrationStatus = RegistrationStatus::Reserved;
        $this->whomTheyNamedMayBeTold();
    }

    /** They got a place: somebody they named as a teammate hears of it from now on (TellNamedTeammates) */
    public function whomTheyNamedMayBeTold(): void
    {
        if ($this->competition->registrationHasOwnQuestions && $this->isGoing()) {
            $this->recordThat(new RegistrationPlacesChanged($this->competition->id->toString()));
        }
    }

    /**
     * People choose their rounds (registration.md "Per round"): the last place given back while they still wait for
     * another round - not going any more, on the waitlist
     */
    public function waitForAPlace(DateTimeImmutable $since): void
    {
        $this->registrationStatus = RegistrationStatus::Waitlisted;
        $this->registeredAt = $since;
    }

    public function checkIn(DateTimeImmutable $checkedInAt): void
    {
        $this->checkedInAt = $checkedInAt;
    }

    public function undoCheckIn(): void
    {
        $this->checkedInAt = null;
    }

    public function updateOrganizerNote(null|string $organizerNote): void
    {
        $this->organizerNote = $organizerNote;
    }

    /**
     * A personal link for an online competition - also a new one in place of the old (GenerateOnlineTokens,
     * RegenerateOnlineToken). The caller makes the token (OnlineToken::generate()).
     */
    public function assignOnlineToken(string $token, DateTimeImmutable $at): void
    {
        $this->onlineToken = $token;
        $this->onlineTokenCreatedAt = $at;
    }

    /**
     * A personal claim link - also a new one in place of the old ("New link"): the old one stops working at once. The
     * caller makes the token (OnlineToken::generate()).
     */
    public function assignClaimToken(string $token): void
    {
        $this->claimToken = $token;
    }

    /**
     * The organiser's address for the person - canonicalised here too (ParticipantEmail), null or blank = none. The
     * callers validated it (the import's `invalid_email`, the sheet's refusal).
     */
    public function updateEmail(null|string $email): void
    {
        if ($this->isNameDeleted()) {
            return;
        }

        $email = $email === null ? '' : ParticipantEmail::canonicalize($email);
        $this->email = $email === '' ? null : $email;
    }

    public function recordClaimInvitation(DateTimeImmutable $at): void
    {
        $this->claimInvitedAt = $at;
    }

    /**
     * The person's "no more invitations for this event" - kept as the first moment they said it (one-click again
     * changes nothing)
     */
    public function refuseClaimInvitations(DateTimeImmutable $at): void
    {
        $this->claimInvitationsRefusedAt ??= $at;
    }

    // One person, one event: an organiser's button never becomes a nuisance
    public const string ANSWER_REMINDER_EVERY = '7 days';
    public const int MAX_ANSWER_REMINDERS = 3;

    public function recordAnswerReminder(DateTimeImmutable $at): void
    {
        $this->answersRemindedAt = $at;
        $this->answerReminders++;
    }

    /** The first moment they said it stays */
    public function refuseAnswerReminders(DateTimeImmutable $at): void
    {
        $this->answerRemindersRefusedAt ??= $at;
    }

    /**
     * Why the person gets no claim invitation now (participant-linking.md §5.5, R8) - null = they may get one: an address,
     * on the list, not linked to a profile, they did not say no, and the last invitation is more than
     * CLAIM_INVITATION_EVERY ago. Whether the address takes our e-mails (email_suppression) is the sender's check.
     */
    public function claimInvitationRefusal(DateTimeImmutable $now): null|ClaimInvitationSkip
    {
        return match (true) {
            $this->isDeleted() => ClaimInvitationSkip::NotOnList,
            $this->player !== null => ClaimInvitationSkip::Linked,
            $this->email === null => ClaimInvitationSkip::NoEmail,
            $this->claimInvitationsRefusedAt !== null => ClaimInvitationSkip::SaidNo,
            $this->claimInvitedAt !== null && $this->claimInvitedAt > $now->modify('-' . self::CLAIM_INVITATION_EVERY) => ClaimInvitationSkip::InvitedRecently,
            default => null,
        };
    }

    public function mayBeInvited(DateTimeImmutable $now): bool
    {
        return $this->claimInvitationRefusal($now) === null;
    }

    /**
     * The connected player showed the personal link is theirs (see $onlineLinkConfirmedAt) - call it after connect()
     */
    public function confirmOnlineLink(DateTimeImmutable $at): void
    {
        $this->onlineLinkConfirmedAt = $at;
    }

    /**
     * A host took the online venue's check-in back (TakeBackVenueCheckInHandler): the connected player no longer counts
     * as holding the personal link - the event page stops handing it to them until they confirm it again
     */
    public function forgetOnlineLinkConfirmation(): void
    {
        $this->onlineLinkConfirmedAt = null;
    }

    /**
     * No more evidence photos of this entry (see $onlineMediaConsentWithdrawnAt) - again = no change
     */
    public function withdrawOnlineMediaConsent(DateTimeImmutable $at): void
    {
        $this->onlineMediaConsentWithdrawnAt ??= $at;
    }

    public function hasWithdrawnOnlineMediaConsent(): bool
    {
        return $this->onlineMediaConsentWithdrawnAt !== null;
    }

    /**
     * The time-lapse switch on (the first moment stays while it stays on) or off (forgotten)
     */
    public function changeOnlineTimelapseConsent(bool $given, DateTimeImmutable $at): void
    {
        $this->onlineTimelapseConsentAt = $given ? ($this->onlineTimelapseConsentAt ?? $at) : null;
    }

    /**
     * Time-lapse pictures of this entry may be taken: the switch is on and the media consent was not withdrawn
     */
    public function wantsOnlineTimelapse(): bool
    {
        return $this->onlineTimelapseConsentAt !== null && $this->hasWithdrawnOnlineMediaConsent() === false;
    }

    public function changeOnlineResultToProfile(bool $on): void
    {
        $this->onlineResultToProfile = $on;
    }

    /**
     * The player connected now confirmed the personal link for this very connection - never one confirmed before it
     */
    public function hasConfirmedOnlineLink(): bool
    {
        return $this->player !== null
            && $this->connectedAt !== null
            && $this->onlineLinkConfirmedAt !== null
            && $this->onlineLinkConfirmedAt >= $this->connectedAt;
    }

    /**
     * Somebody or something besides the player says this row is the connected player: how it was linked
     * (ParticipantLinkMethod::isConfirmed()) or that they held its personal link. A name picked from the organiser's list
     * ("This is me", `claim`) and a link from before it was recorded prove nothing - such a row never hands out its
     * personal link (participant-linking.md §1.5).
     */
    public function isProvenToBeThePlayers(): bool
    {
        return $this->player !== null && ($this->connectedVia?->isConfirmed() === true || $this->hasConfirmedOnlineLink());
    }
}

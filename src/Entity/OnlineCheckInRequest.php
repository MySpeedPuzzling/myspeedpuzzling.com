<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;
use SpeedPuzzling\Web\Value\VenueCheckInVia;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * One check-in to an online venue (docs/features/online-competitions/venue.md §3): who typed what, and how it ended.
 * A check-in that needs a person (a name that is linked to an account, already used, several or only similar names,
 * "I'm playing instead of …", nobody on the list while the round takes nobody by link) waits as `pending` until a host
 * answers (AnswerVenueCheckInRequest); one that was unambiguous is recorded as `admitted` at once (CheckInToVenue). A
 * host may take a check-in back (`taken_back`, TakeBackVenueCheckIn) - the participant then needs a host the next time.
 *
 * - `typedName`: what the guest typed (a signed-in player's name for a player); `insteadOfName` what they typed for
 *   "I'm playing instead of …" - `replaces` the participant it matched, when exactly one did; once accepted, the one
 *   really replaced (null when the host let them in as a new person).
 * - `participant`: the one it matched (a request with exactly one candidate), and once in, the one it let in.
 * - `waitToken`: the secret of the form it was sent with, never in a URL: the waiting browser's (OnlineVenueCookie - the yes
 *   hands that browser the link), and what a second request of the same form is known by (VenueCheckInRepeat).
 * - `createdParticipant`: the check-in made the participant - "not on the list" in the attendance view.
 * - `teams`: the partners they named for the pair and team rounds, as typed (VenueTeam, venue-parts.md §9); `cameWith`:
 *   what came of it once they were in - the pairs/teams they got into and what the check-in itself made for that, which is
 *   exactly what a take-back undoes (VenueTeamWriter).
 * - `partnersToConfirm`: the person is in, and a host has to say who their partners are in these rounds
 *   (ConfirmVenuePartners). A question is closed by itself once they play with everybody they named.
 *
 * Changed only through admit(), accept(), decline(), takeBack() and the methods about partners.
 *
 * @phpstan-type CameWith array{
 *     round: string,
 *     team: string,
 *     made: bool,
 *     entered: bool,
 *     by: null|'form'|'host',
 *     participants: list<array{id: string, created: bool, entered: bool, by: 'form'|'host'}>,
 * }
 */
#[Entity]
#[Index(name: 'online_check_in_request_competition_status', columns: ['competition_id', 'status'])]
class OnlineCheckInRequest
{
    public const int NAME_MAX_LENGTH = 255;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: VenueCheckInStatus::class)]
    public VenueCheckInStatus $status = VenueCheckInStatus::Pending;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $decidedBy = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $decidedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $createdParticipant = false;

    /**
     * The host's yes - or the player's own "Yes, I'm …" at a door whose signed-in people pick their name - linked the
     * signed-in player to a participant linked to nobody: taking the check-in back unlinks them again
     * (TakeBackVenueCheckInHandler); a link the participant had before stays
     */
    #[Column(options: ['default' => false])]
    public bool $linkedAccount = false;

    /**
     * Per round: the pair/team they are in, whether this check-in made it, whether it entered them in the round, and the
     * people it brought along (`created` = new participants, `entered` = it entered them in the round). `by`: whose word put
     * them into it - what they typed, or a host's (null: they were in it before) - read by VenueFormPlacements
     *
     * @var list<CameWith>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, options: ['default' => '[]'])]
    public array $cameWith = [];

    /**
     * Round ids: whom they named there waits for a host's word, they themselves are in
     *
     * @var list<string>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, options: ['default' => '[]'])]
    public array $partnersToConfirm = [];

    /**
     * VenueTeam::toArray() - read through teams()
     *
     * @var list<array<string, mixed>>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, options: ['default' => '[]'])]
    public array $teams;

    /**
     * How they came through the venue's door (the attendance view) - null on check-ins from before it was recorded
     */
    #[Immutable]
    #[Column(length: 16, nullable: true, enumType: VenueCheckInVia::class)]
    public null|VenueCheckInVia $via;

    /**
     * @param list<VenueTeam> $teams
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public OnlineVenue $venue,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::NAME_MAX_LENGTH)]
        public string $typedName,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $player,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|CompetitionParticipant $participant,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
        #[Immutable]
        #[Column(length: 32, unique: true, nullable: true)]
        public null|string $waitToken = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::NAME_MAX_LENGTH, nullable: true)]
        public null|string $insteadOfName = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|CompetitionParticipant $replaces = null,
        array $teams = [],
        null|VenueCheckInVia $via = null,
    ) {
        $this->teams = array_map(static fn (VenueTeam $team): array => $team->toArray(), $teams);
        $this->via = $via;
    }

    /**
     * Whom they named for the pair and team rounds
     *
     * @return list<VenueTeam>
     */
    public function teams(): array
    {
        return VenueTeam::listFrom($this->teams);
    }

    /**
     * What came of the partners they named - written with the check-in itself (admit(), accept())
     *
     * @param list<CameWith> $cameWith
     */
    public function broughtAlong(array $cameWith): void
    {
        $this->cameWith = $cameWith;
    }

    /**
     * They are in, the host says who these rounds' partners are
     *
     * @param list<string> $roundIds
     */
    public function leavePartnersToConfirm(array $roundIds): void
    {
        $this->partnersToConfirm = array_values(array_unique($roundIds));
    }

    /**
     * Whom they named in the rounds that wait for a host's word
     *
     * @return list<VenueTeam>
     */
    public function teamsToConfirm(): array
    {
        return array_values(array_filter($this->teams(), fn (VenueTeam $team): bool => in_array($team->roundId, $this->partnersToConfirm, true)));
    }

    /**
     * The same person checked in once more and answered these rounds again: what they said before counts no more
     *
     * @param list<string> $roundIds
     */
    public function answeredAgain(array $roundIds): void
    {
        $this->partnersToConfirm = array_values(array_diff($this->partnersToConfirm, $roundIds));
        $this->playsWithNobodyYet($roundIds, false);
    }

    /**
     * The host's word about the partners: what came of it, and the rounds where they still have nobody
     *
     * @param list<string> $stillOpen
     * @param list<string> $withNobody
     * @param list<CameWith> $cameWith
     */
    public function partnersAnswered(array $stillOpen, array $withNobody, array $cameWith): void
    {
        $this->partnersToConfirm = array_values(array_unique($stillOpen));
        $this->playsWithNobodyYet($withNobody, true);

        foreach ($cameWith as $made) {
            if (array_any($this->cameWith, static fn (array $one): bool => $one['team'] === $made['team']) === false) {
                $this->cameWith = [...$this->cameWith, $made];

                continue;
            }

            // More people for the pair/team this check-in got into already: one entry, so a take-back undoes it once
            $this->cameWith = array_map(static fn (array $one): array => $one['team'] !== $made['team'] ? $one : [
                ...$one,
                'by' => $made['by'] ?? $one['by'],
                'participants' => [...$one['participants'], ...$made['participants']],
            ], $this->cameWith);
        }
    }

    /**
     * @param list<string> $roundIds
     */
    private function playsWithNobodyYet(array $roundIds, bool $later): void
    {
        $this->teams = array_map(
            static fn (VenueTeam $team): array => (in_array($team->roundId, $roundIds, true) ? $team->withLater($later) : $team)->toArray(),
            $this->teams(),
        );
    }

    /**
     * In at once - no host asked ($created: the check-in made the participant; $linkedAccount: "Yes, I'm …" linked the
     * signed-in player to that free name - a take-back unlinks them)
     */
    public function admit(CompetitionParticipant $participant, DateTimeImmutable $at, bool $created = false, bool $linkedAccount = false): void
    {
        $this->status = VenueCheckInStatus::Admitted;
        $this->participant = $participant;
        $this->decidedAt = $at;
        $this->createdParticipant = $created;
        $this->linkedAccount = $linkedAccount;
    }

    public function accept(
        CompetitionParticipant $participant,
        null|Player $by,
        DateTimeImmutable $at,
        bool $created = false,
        null|CompetitionParticipant $replaced = null,
        bool $linkedAccount = false,
    ): void {
        $this->status = VenueCheckInStatus::Accepted;
        $this->linkedAccount = $linkedAccount;
        $this->participant = $participant;
        $this->decidedBy = $by;
        $this->decidedAt = $at;
        $this->createdParticipant = $created;
        // Once answered: who was really replaced - nobody when the host let a would-be substitute in as a new person
        $this->replaces = $replaced;
    }

    public function decline(null|Player $by, DateTimeImmutable $at): void
    {
        $this->status = VenueCheckInStatus::Declined;
        $this->decidedBy = $by;
        $this->decidedAt = $at;
    }

    public function takeBack(null|Player $by, DateTimeImmutable $at): void
    {
        $this->status = VenueCheckInStatus::TakenBack;
        $this->partnersToConfirm = [];
        $this->decidedBy = $by;
        $this->decidedAt = $at;
    }

    /**
     * The person stopped waiting - the hosts' queue drops it, a name it matched is not counted as used
     */
    public function withdraw(DateTimeImmutable $at): void
    {
        $this->status = VenueCheckInStatus::Withdrawn;
        $this->decidedAt = $at;
    }

    /**
     * The account is being deleted (DeletePlayerHandler, before anything lets go of it): its name goes from the check-ins
     * made with it and from those of a row it made itself - typed, or named as the person somebody plays for. A check-in
     * still waiting is withdrawn: there is nobody left to let in.
     */
    public function eraseNamesOfDeletedAccount(Player $player, DateTimeImmutable $at): void
    {
        $theirs = $this->player !== null && $this->player->id->equals($player->id);

        if ($theirs || self::madeBy($this->participant, $player)) {
            $this->typedName = '';
        }

        if ($this->insteadOfName !== null && self::madeBy($this->replaces, $player)) {
            $this->insteadOfName = '';
        }

        // A co-puzzler picked as a partner: the name came from their profile
        $this->teams = array_map(static function (VenueTeam $team) use ($player): array {
            $kept = $team->toArray();

            foreach ($kept['members'] as $index => $member) {
                if ($member['player'] === $player->id->toString()) {
                    $kept['members'][$index] = ['name' => '', 'player' => null];
                }
            }

            return $kept;
        }, $this->teams());
        // Nobody is left to be confirmed where that was the only name
        $named = array_map(
            static fn (VenueTeam $team): string => $team->roundId,
            array_filter($this->teams(), static fn (VenueTeam $team): bool => array_any($team->members, static fn (OnlineJoinMember $member): bool => $member->name !== '')),
        );
        $this->partnersToConfirm = array_values(array_intersect($this->partnersToConfirm, $named));

        if ($theirs) {
            $this->player = null;
            // The people they named are nobody's business any more; what came of it (ids) stays for a take-back
            $this->teams = [];
            $this->partnersToConfirm = [];

            if ($this->isPending()) {
                $this->withdraw($at);
            }
        }
    }

    /**
     * A person's name was deleted for good (hidden-names.md "Deleting a name"): it goes from what was typed at the door
     *
     * @param \Closure(string): string $withoutName the text with the name replaced
     * @param null|string $theirs what stands in the place of the name - of a check-in that is theirs, whatever they typed
     */
    public function deleteName(\Closure $withoutName, null|string $theirs): void
    {
        $this->typedName = $theirs ?? $withoutName($this->typedName);
        $this->insteadOfName = $this->insteadOfName !== null ? $withoutName($this->insteadOfName) : null;
        $this->teams = array_map(static function (VenueTeam $team) use ($withoutName): array {
            $kept = $team->toArray();
            $kept['name'] = $kept['name'] !== null ? $withoutName($kept['name']) : null;
            $kept['members'] = array_map(static fn (array $member): array => [...$member, 'name' => $withoutName($member['name'])], $kept['members']);

            return $kept;
        }, $this->teams());
    }

    private static function madeBy(null|CompetitionParticipant $participant, Player $player): bool
    {
        return $participant !== null && $participant->source === ParticipantSource::SelfJoined && $participant->isConnectedTo($player);
    }

    public function isPending(): bool
    {
        return $this->status === VenueCheckInStatus::Pending;
    }

    /**
     * "I'm playing instead of …"
     */
    public function isSubstitution(): bool
    {
        return $this->insteadOfName !== null;
    }
}

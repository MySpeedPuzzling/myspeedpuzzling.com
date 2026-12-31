<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One change of a participants sheet change set, as SheetChangesParser read it (every id a lower-case UUID). Field-level
 * and three-way: `from` is the value the page saw, `to` the value it wants - the server applies it only while the
 * value still is `from` (docs/features/competitions-management/participants-spreadsheet.md §6).
 *
 * A person's place in a round is one value (`place`): `out` (not in the round), `in` (in it without a pair/team) or
 * `team:<teamId>` (in that pair/team) - so "in the round?", "which team" and a move are one change with one `from`.
 *
 * An entry's division (`division`) is the division id or '' for none (NO_DIVISION) - of the participant's entry in a
 * solo round, of the pair/team in a pair/team round.
 */
readonly final class SheetChange
{
    public const string OUT = 'out';
    public const string IN = 'in';
    public const string TEAM_PREFIX = 'team:';
    public const string NO_DIVISION = '';

    private function __construct(
        public SheetChangeOp $op,
        // newParticipant / newTeam: the new row's id - the page's own, so the same change sent twice creates nothing twice
        public null|string $id = null,
        public null|string $participantId = null,
        public null|string $roundId = null,
        public null|string $teamId = null,
        public null|SheetChangeField $field = null,
        public null|string|int $from = null,
        public null|string|int $to = null,
        // newParticipant / newTeam
        public null|string $name = null,
        public null|string $country = null,
        public null|string $externalId = null,
        // declineLinkRequest: the request (ParticipantLinkRequest)
        public null|string $requestId = null,
        // player → null: the organiser says the linked player is not this person - a refused pair (participant-linking.md
        // D11), not a plain unlink
        public bool $notThem = false,
        // answer: one of the organiser's own registration questions
        public null|string $questionId = null,
        // teamWish: whom somebody asked for (CompetitionTeamWish) - never the name, a receipt keeps the change
        public null|string $wishId = null,
        // deleteTeam that takes a new pair/team back: only while it still has the `name` it was made with and nobody else in it
        public bool $asMade = false,
        // ... and only while it has no table: many made at once have none, one typed or pasted may come with its number
        public bool $noTable = false,
    ) {
    }

    public static function newParticipant(string $id, string $name, null|string $country, null|string $externalId): self
    {
        return new self(SheetChangeOp::NewParticipant, id: $id, name: $name, country: $country, externalId: $externalId);
    }

    public static function field(string $participantId, SheetChangeField $field, null|string $from, null|string $to): self
    {
        return new self(SheetChangeOp::Field, participantId: $participantId, field: $field, from: $from, to: $to);
    }

    public static function player(string $participantId, null|string $from, null|string $to, bool $notThem = false): self
    {
        return new self(SheetChangeOp::Player, participantId: $participantId, from: $from, to: $to, notThem: $notThem && $to === null);
    }

    /**
     * `from` is the request's status the page saw - `pending`
     */
    public static function declineLinkRequest(string $requestId, null|string $from): self
    {
        return new self(SheetChangeOp::DeclineLinkRequest, from: $from, to: 'declined', requestId: $requestId);
    }

    public static function place(string $participantId, string $roundId, string $from, string $to): self
    {
        return new self(SheetChangeOp::Place, participantId: $participantId, roundId: $roundId, from: $from, to: $to);
    }

    public static function newTeam(string $id, string $roundId, null|string $name): self
    {
        return new self(SheetChangeOp::NewTeam, id: $id, roundId: $roundId, name: $name);
    }

    public static function renameTeam(string $teamId, null|string $from, null|string $to): self
    {
        return new self(SheetChangeOp::RenameTeam, teamId: $teamId, from: $from, to: $to);
    }

    public static function deleteTeam(string $teamId): self
    {
        return new self(SheetChangeOp::DeleteTeam, teamId: $teamId);
    }

    /** The undo of a new pair/team, after its people have left it in the same group */
    public static function takeBackNewTeam(string $teamId, null|string $name, bool $noTable = false): self
    {
        return new self(SheetChangeOp::DeleteTeam, teamId: $teamId, name: $name, asMade: true, noTable: $noTable);
    }

    public static function remove(string $participantId): self
    {
        return new self(SheetChangeOp::Remove, participantId: $participantId);
    }

    public static function restore(string $participantId): self
    {
        return new self(SheetChangeOp::Restore, participantId: $participantId);
    }

    public static function teamSize(string $roundId, null|int $from, null|int $to): self
    {
        return new self(SheetChangeOp::TeamSize, roundId: $roundId, from: $from, to: $to);
    }

    /**
     * A solo entry by `$participantId`, a pair/team by `$teamId` (exactly one of them); `from` / `to` a division id or
     * NO_DIVISION.
     */
    public static function division(string $roundId, null|string $participantId, null|string $teamId, string $from, string $to): self
    {
        return new self(SheetChangeOp::Division, participantId: $participantId, roundId: $roundId, teamId: $teamId, from: $from, to: $to);
    }

    /**
     * `from` / `to` as SheetAnswerValue writes them
     */
    public static function answer(string $participantId, string $questionId, null|string $from, null|string $to): self
    {
        return new self(SheetChangeOp::Answer, participantId: $participantId, from: $from, to: $to, questionId: $questionId);
    }

    /**
     * @param null|string $participantId who is put in for it, with a yes
     */
    public static function teamWish(string $wishId, null|string $from, null|string $to, null|string $participantId): self
    {
        return new self(SheetChangeOp::TeamWish, participantId: $participantId, from: $from, to: $to, wishId: $wishId);
    }

    /**
     * The change in the wire format SheetChangesParser reads (ids canonical, values as parsed) - the change trail of a
     * change set's receipt (ParticipantSheetChangeReceipt::$changes); parsed again, it is this change.
     *
     * @return array<string, null|string|int|bool>
     */
    public function toArray(): array
    {
        return match ($this->op) {
            SheetChangeOp::NewParticipant => ['op' => $this->op->value, 'id' => $this->id, 'name' => $this->name, 'country' => $this->country, 'externalId' => $this->externalId],
            SheetChangeOp::Field => ['op' => $this->op->value, 'participant' => $this->participantId, 'field' => $this->field?->value, 'from' => $this->from, 'to' => $this->to],
            SheetChangeOp::Player => $this->notThem
                ? ['op' => $this->op->value, 'participant' => $this->participantId, 'from' => $this->from, 'to' => $this->to, 'notThem' => true]
                : ['op' => $this->op->value, 'participant' => $this->participantId, 'from' => $this->from, 'to' => $this->to],
            SheetChangeOp::Place => ['op' => $this->op->value, 'participant' => $this->participantId, 'round' => $this->roundId, 'from' => $this->from, 'to' => $this->to],
            SheetChangeOp::NewTeam => ['op' => $this->op->value, 'id' => $this->id, 'round' => $this->roundId, 'name' => $this->name],
            SheetChangeOp::RenameTeam => ['op' => $this->op->value, 'team' => $this->teamId, 'from' => $this->from, 'to' => $this->to],
            SheetChangeOp::DeleteTeam => ['op' => $this->op->value, 'team' => $this->teamId, ...($this->asMade ? ['asMade' => true, 'name' => $this->name] : []), ...($this->noTable ? ['noTable' => true] : [])],
            SheetChangeOp::Remove, SheetChangeOp::Restore => ['op' => $this->op->value, 'participant' => $this->participantId],
            SheetChangeOp::TeamSize => ['op' => $this->op->value, 'round' => $this->roundId, 'from' => $this->from, 'to' => $this->to],
            SheetChangeOp::DeclineLinkRequest => ['op' => $this->op->value, 'request' => $this->requestId, 'from' => $this->from],
            SheetChangeOp::Division => $this->teamId !== null
                ? ['op' => $this->op->value, 'round' => $this->roundId, 'team' => $this->teamId, 'from' => $this->from, 'to' => $this->to]
                : ['op' => $this->op->value, 'round' => $this->roundId, 'participant' => $this->participantId, 'from' => $this->from, 'to' => $this->to],
            SheetChangeOp::TeamWish => ['op' => $this->op->value, 'wish' => $this->wishId, 'participant' => $this->participantId, 'from' => $this->from, 'to' => $this->to],
            SheetChangeOp::Answer => ['op' => $this->op->value, 'participant' => $this->participantId, 'question' => $this->questionId, 'from' => $this->from, 'to' => $this->to],
        };
    }

    /**
     * As a receipt keeps it for 90 days: that a phone number or an answer changed, never the value (registration.md "Phone
     * number", "Own questions" - it goes at once when the registration is cancelled)
     */
    public function forReceipt(): self
    {
        return match (true) {
            $this->isPersonal() === false => $this,
            $this->field !== null => self::field((string) $this->participantId, $this->field, null, null),
            default => self::answer((string) $this->participantId, (string) $this->questionId, null, null),
        };
    }

    /** What the person gave at the registration: no receipt keeps it */
    public function isPersonal(): bool
    {
        return $this->field === SheetChangeField::Phone || $this->op === SheetChangeOp::Answer;
    }

    public static function teamPlace(string $teamId): string
    {
        return self::TEAM_PREFIX . $teamId;
    }

    /**
     * The pair/team a place names, null for `out` / `in`.
     */
    public static function teamOfPlace(string $place): null|string
    {
        return str_starts_with($place, self::TEAM_PREFIX) ? substr($place, strlen(self::TEAM_PREFIX)) : null;
    }
}

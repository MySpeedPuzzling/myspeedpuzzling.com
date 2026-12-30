<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\SheetChangeStatus;

/**
 * The server's answer to one change of a participants sheet group (ApplyParticipantSheetChanges). `reason` is a code -
 * `participants_sheet_server.reason.<reason>`, translated by the controller with `parameters` (%name%, %round%, … - a
 * null parameter is a pair/team without a name) - and `current` the value the server holds for the changed cell: the
 * `to` of an applied or unchanged change, what is there instead for a conflict, refusal or skipped change (`field`
 * string|null, `player` id|null, `place` out/in/team:<id>, `renameTeam` name|null, `teamSize` int|null, `answer` SheetAnswerValue; null for the
 * other ops). `cause` tells apart what refused a change when one code has several causes - it picks the organiser's text
 * (`participants_sheet_server.reason.<reason>_<cause>`), the code stays: `own_time` (has_result_in_round/_event - the
 * linked player's own time, which nobody but the player can take away), `emptied` / `waitlisted_only` (team_has_result -
 * a group would leave the pair/team with nobody / with people on the waitlist only), `pairs` (not_a_team_round - a team
 * size for a pair round); null = the code's own text.
 */
readonly final class SheetChangeOutcome
{
    /** The reasons of link requests (SheetPlanRun, participant-linking.md §5.3) - their texts are under participant_linking */
    public const array LINKING_REASONS = ['request_not_found', 'claimant_registration_paid'];

    /** The refusals of accepted link suggestions (participant-linking.md §5.3, R7) - texts under participant_link_suggestions */
    public const array SUGGESTION_REASONS = ['merge_by_hand'];

    /** The E-mail column's refusal (participant-linking.md §7.1, package L4b) - its text lives with the invitations */
    public const array INVITATION_REASONS = ['invalid_email'];

    /** The reasons of entry divisions (SheetPlanRun, shared-puzzles-and-divisions.md §3.3) - their texts are under entry_divisions */
    public const array DIVISION_REASONS = ['not_in_round', 'unknown_division', 'division_of_team', 'division_not_entered'];

    /**
     * The refusals of the change `answer` (registration.md "Own questions"): the question was deleted, is not about this person
     * (or nobody can answer it any more), or takes no "not known yet" now. `answer_…` = what the question says of the answer
     * itself (RegistrationQuestionRefusal), in the words of the person's own page.
     */
    public const array QUESTION_REASONS = ['question_not_found', 'question_not_asked', 'question_changed'];
    private const string ANSWER_REASON = 'answer_';

    /** The refusals of a yes or no to somebody asked for on a free place (registration.md "Own questions") */
    public const array WISH_REASONS = ['wish_not_found', 'wish_nobody_added', 'wish_team_full'];

    /**
     * @param array<string, null|string|int> $parameters
     */
    public function __construct(
        public int $index,
        public SheetChangeStatus $status,
        public null|string $reason = null,
        public null|string|int $current = null,
        public array $parameters = [],
        public null|string $cause = null,
    ) {
    }

    /** What happened, without the value it happened to */
    public function withoutValue(): self
    {
        return new self($this->index, $this->status, $this->reason, null, array_map(static fn (): string => '…', $this->parameters), $this->cause);
    }

    /**
     * What a change set receipt keeps (ParticipantSheetChangeReceipt::$outcomes) - codes and parameters, never
     * translated texts, so a replay is answered in the language it asks in.
     *
     * @return array{index: int, status: string, reason: null|string, current: null|string|int, parameters: array<string, null|string|int>, cause: null|string}
     */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'status' => $this->status->value,
            'reason' => $this->reason,
            'current' => $this->current,
            'parameters' => $this->parameters,
            'cause' => $this->cause,
        ];
    }

    /**
     * The translation key of the organiser's text - null for a change that went through.
     */
    public function messageKey(): null|string
    {
        if ($this->reason === null) {
            return null;
        }

        // Participant linking's refusals keep their texts with the feature (participant-linking.md §5.3)
        if (in_array($this->reason, self::LINKING_REASONS, true)) {
            return 'participant_linking.sheet.reason.' . $this->reason;
        }

        if (in_array($this->reason, self::SUGGESTION_REASONS, true)) {
            return 'participant_link_suggestions.sheet.reason.' . $this->reason;
        }

        if (in_array($this->reason, self::INVITATION_REASONS, true)) {
            return 'participant_claim_invitation.sheet.reason.' . $this->reason;
        }

        if ($this->reason === 'invalid_phone') {
            return 'registration_phone.sheet.reason_invalid';
        }

        if (in_array($this->reason, self::QUESTION_REASONS, true)) {
            return 'registration_question.sheet.reason.' . $this->reason;
        }

        if (in_array($this->reason, self::WISH_REASONS, true)) {
            return 'registration_teammate.sheet.reason.' . $this->reason;
        }

        if (str_starts_with($this->reason, self::ANSWER_REASON)) {
            return 'registration_question.refusal.' . substr($this->reason, strlen(self::ANSWER_REASON));
        }

        if (in_array($this->reason, self::DIVISION_REASONS, true)) {
            return 'entry_divisions.sheet.reason.' . $this->reason;
        }

        return 'participants_sheet_server.reason.' . $this->reason . ($this->cause !== null ? '_' . $this->cause : '');
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $index = $data['index'] ?? 0;
        $status = $data['status'] ?? null;
        $reason = $data['reason'] ?? null;
        $current = $data['current'] ?? null;
        $cause = $data['cause'] ?? null;

        return new self(
            index: is_int($index) ? $index : 0,
            status: is_string($status) ? (SheetChangeStatus::tryFrom($status) ?? SheetChangeStatus::Refused) : SheetChangeStatus::Refused,
            reason: is_string($reason) ? $reason : null,
            current: is_string($current) || is_int($current) ? $current : null,
            parameters: self::parameters($data['parameters'] ?? []),
            cause: is_string($cause) ? $cause : null,
        );
    }

    /**
     * @return array<string, null|string|int>
     */
    public static function parameters(mixed $parameters): array
    {
        $clean = [];

        if (!is_array($parameters)) {
            return $clean;
        }

        foreach ($parameters as $name => $value) {
            if (is_string($name) && ($value === null || is_string($value) || is_int($value))) {
                $clean[$name] = $value;
            }
        }

        return $clean;
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantsSheet\Undo;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundRegistration;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\EventIsOnline;
use SpeedPuzzling\Web\Query\GetApprovalRows;
use SpeedPuzzling\Web\Repository\CompetitionDivisionRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRegistrationRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRegistrationRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Repository\CompetitionTimeProposalRepository;
use SpeedPuzzling\Web\Repository\ParticipantLinkRequestRepository;
use SpeedPuzzling\Web\Repository\ParticipantSheetChangeReceiptRepository;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ApprovalRows;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Services\ParticipantsSheet\Plan\SheetApproval;
use SpeedPuzzling\Web\Value\LinkRequestStatus;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use SpeedPuzzling\Web\Value\SheetChangeOp;

/**
 * The organiser takes back their yes to a link request (docs/features/competitions-management/participants-spreadsheet.md
 * §6 "Undo of an approval"). The yes lets go of the player's other rows, gives rounds back and takes places along, so the
 * change turned round would leave most of it. The receipt of the change set keeps what it wrote; the undo names that step
 * and brings back exactly that - or nothing, when any of it was changed meanwhile, a payment noted or a result entered.
 *
 * Both under the event's lock, and both only as the one group of a change set: what other groups wrote is never taken for
 * the approval's. Bells that went out stay, and so does the log of links, which tells the undo as a step of its own.
 */
readonly final class ApprovalUndo
{
    // A change here since then stops the undo also where the approval wrote nothing
    private const array ALWAYS_AS_LEFT = ['player_id', 'deleted_at', 'registration_status', 'paid_at'];

    public function __construct(
        private GetApprovalRows $getApprovalRows,
        private ParticipantSheetChangeReceiptRepository $receiptRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionRoundRegistrationRepository $registrationRepository,
        private CompetitionRoundRepository $roundRepository,
        private CompetitionTeamRepository $teamRepository,
        private CompetitionDivisionRepository $divisionRepository,
        private CompetitionTimeProposalRepository $timeProposalRepository,
        private ParticipantLinkRequestRepository $requestRepository,
        private ParticipantLinks $participantLinks,
        private EntityManagerInterface $entityManager,
        private CompetitionTeamRegistrationRepository $teamRegistrationRepository,
    ) {
    }

    /**
     * Before the approval is written. An online event is as it was (docs/TODO.md): null
     */
    public function noteBefore(Competition $competition, SheetApproval $approval): null|ApprovalBefore
    {
        if (EventIsOnline::of($competition)) {
            return null;
        }

        $rows = $this->participantRepository->findByIds($approval->participantIds());
        $name = $rows[$approval->participantId] ?? null;

        if ($name === null) {
            return null;
        }

        $phoneFrom = null;
        $answered = $this->answeredQuestions($name);
        $answersFrom = [];

        foreach ($approval->releasedIds as $rowId) {
            $row = $rows[$rowId] ?? null;

            if ($row === null) {
                continue;
            }

            if ($name->phone === null && $row->phone !== null) {
                $phoneFrom ??= $rowId;
            }

            $theirs = array_values(array_diff($this->answeredQuestions($row), $answered));

            if ($theirs !== []) {
                $answersFrom[$rowId] = $theirs;
                $answered = [...$answered, ...$theirs];
            }
        }

        return new ApprovalBefore($approval, $this->read($competition, $approval), $phoneFrom, $answersFrom);
    }

    /**
     * After it was written and flushed: what the receipt keeps
     *
     * @return array<string, mixed>
     */
    public function keep(Competition $competition, ApprovalBefore $before): array
    {
        return $before->forReceipt($this->read($competition, $before->approval));
    }

    public function takeBack(Competition $competition, SheetChangeGroup $group, null|Player $by, DateTimeImmutable $now): ApprovalUndoOutcome
    {
        $change = $group->changes[0];

        if ($group->undoes === null || count($group->changes) !== 1 || $change->op !== SheetChangeOp::Player || !is_string($change->from)) {
            return ApprovalUndoOutcome::NotAnApproval;
        }

        $receipt = $this->receiptRepository->find($group->undoes->changesetId);

        // Another event's is as good as none: nothing of it is read
        if ($receipt === null || $receipt->competition->id->equals($competition->id) === false) {
            return ApprovalUndoOutcome::NothingKept;
        }

        $step = array_find($receipt->changes, static fn (array $kept): bool => $kept['id'] === $group->undoes->groupId);

        if ($step === null || array_key_exists('approval', $step) === false) {
            return ApprovalUndoOutcome::NothingKept;
        }

        $kept = $step['approval'] !== null ? KeptApproval::fromReceipt($step['approval']) : null;

        if ($kept === null || $this->isTheUndoOf($kept, $change) === false) {
            return ApprovalUndoOutcome::NotAnApproval;
        }

        $current = $this->read($competition, $kept->approval);

        // Taken back already, by this page or another one: the plan finds nothing to change
        if (($current->people[$kept->approval->participantId]['player_id'] ?? null) === $change->to) {
            return ApprovalUndoOutcome::NotAnApproval;
        }

        if (($change->to !== null && $this->entityManager->find(Player::class, $change->to) === null) || $this->isAsLeft($kept, $current) === false) {
            return ApprovalUndoOutcome::ChangedMeanwhile;
        }

        $this->restore($competition, $kept, $current, $by, $now);

        return ApprovalUndoOutcome::TakenBack;
    }

    private function isTheUndoOf(KeptApproval $kept, SheetChange $change): bool
    {
        return $change->participantId === $kept->approval->participantId
            && $change->from === $kept->approval->playerId
            && $change->to === ($kept->before->people[$kept->approval->participantId]['player_id'] ?? null);
    }

    private function isAsLeft(KeptApproval $kept, ApprovalRows $current): bool
    {
        foreach ($kept->before->people as $id => $before) {
            $columns = [...(ApprovalRows::written([$id => $before], [$id => $kept->after->people[$id] ?? []])[$id] ?? []), ...self::ALWAYS_AS_LEFT];

            if (isset($current->people[$id]) === false || self::isSame($current->people[$id], $kept->after->people[$id] ?? [], $columns) === false) {
                return false;
            }
        }

        // Rounds and payments: every one of these rows, also one that is new since
        if (array_keys($current->registrations) !== array_keys($kept->after->registrations)) {
            return false;
        }

        foreach ($kept->after->registrations as $id => $after) {
            if (self::isSame($current->registrations[$id], $after, array_keys($after)) === false) {
                return false;
            }
        }

        // Pairs and teams registered as a whole: the same ones, and none that ended with the approval - it is not made again
        if (array_keys($current->teams) !== array_keys($kept->after->teams) || array_diff_key($kept->before->teams, $kept->after->teams) !== []) {
            return false;
        }

        foreach ($kept->after->teams as $id => $after) {
            if (self::isSame($current->teams[$id], $after, array_keys($after)) === false) {
                return false;
            }
        }

        $places = array_column(array_map(static fn (array $entry): array => ['at' => $entry['participant_id'] . '|' . $entry['round_id']], $current->entries), 'at', 'at');
        $again = [];

        foreach (ApprovalRows::written($kept->before->entries, $kept->after->entries) as $id => $columns) {
            $before = $kept->before->entries[$id] ?? null;
            $after = $kept->after->entries[$id] ?? null;

            if ($before === null) {
                // The approval makes no places
                return false;
            }

            if ($after !== null) {
                if (isset($current->entries[$id]) === false || self::isSame($current->entries[$id], $after, [...$columns, 'round_id', 'team_id', 'is_recorded']) === false) {
                    return false;
                }
            } else {
                $again[(string) $before['round_id']] = ($again[(string) $before['round_id']] ?? 0) + 1;

                if ($this->canBeMadeAgain($before) === false) {
                    return false;
                }
            }

            if (($after === null || $after['participant_id'] !== $before['participant_id']) && isset($places[$before['participant_id'] . '|' . $before['round_id']])) {
                return false;
            }
        }

        return $this->isThereRoom($kept, $current, $again);
    }

    /**
     * @param array<string, null|string|int|bool> $entry
     */
    private function canBeMadeAgain(array $entry): bool
    {
        return ($entry['team_id'] === null || $this->teamRepository->find((string) $entry['team_id']) !== null)
            && ($entry['division_id'] === null || $this->divisionRepository->find((string) $entry['division_id']) !== null);
    }

    /**
     * A spot that got free and is somebody else's by now is not taken from them. One the organiser had given beyond the
     * number is given again
     *
     * @param array<string, int> $again round id => the places to make again
     */
    private function isThereRoom(KeptApproval $kept, ApprovalRows $current, array $again): bool
    {
        foreach ($kept->before->spots as $id => $before) {
            $now = $current->spots[$id] ?? null;

            if ($now === null) {
                // The round is deleted, or the event asks for registrations another way by now
                if (isset($again[$id]) || $before['taken'] !== ($kept->after->spots[$id]['taken'] ?? null)) {
                    return false;
                }

                continue;
            }

            $freed = (int) $before['taken'] - (int) ($kept->after->spots[$id]['taken'] ?? 0);

            if ($freed > 0 && $now['capacity'] !== null && (int) $now['taken'] + $freed > max((int) $now['capacity'], (int) $before['taken'])) {
                return false;
            }
        }

        return true;
    }

    private function restore(Competition $competition, KeptApproval $kept, ApprovalRows $current, null|Player $by, DateTimeImmutable $now): void
    {
        $people = $this->participantRepository->findByIds($kept->approval->participantIds());
        $name = $people[$kept->approval->participantId];
        $player = $name->player;
        assert($player !== null);

        // The number and the answers first: they belong to whoever is let go of
        foreach ($kept->approval->releasedIds as $rowId) {
            $name->giveAnswersBackTo($people[$rowId], $kept->phoneFrom === $rowId, $kept->answersFrom[$rowId] ?? []);
        }

        $this->restoreEntries($kept, $people, $name);
        $this->restoreRegistrations($kept, $people);
        $this->restoreTeams($kept);

        foreach (ApprovalRows::written($kept->before->people, $kept->after->people) as $id => $columns) {
            $row = [...$current->people[$id], ...array_intersect_key($kept->before->people[$id], array_flip($columns))];
            $was = $people[$id]->player;
            $is = match ($row['player_id']) {
                null => null,
                $player->id->toString() => $player,
                default => $this->entityManager->find(Player::class, $row['player_id']),
            };
            $via = is_string($row['connected_via']) ? ParticipantLinkMethod::from($row['connected_via']) : null;

            $people[$id]->goBackTo(
                player: $is,
                connectedAt: $is !== null ? self::moment($row['connected_at']) : null,
                connectedVia: $is !== null ? $via : null,
                onlineLinkConfirmedAt: self::moment($row['online_link_confirmed_at']),
                privacyTickedAt: self::moment($row['privacy_ticked_at']),
                deletedAt: self::moment($row['deleted_at']),
                registrationStatus: is_string($row['registration_status']) ? RegistrationStatus::from($row['registration_status']) : null,
                registeredAt: self::moment($row['registered_at']),
                paidAt: self::moment($row['paid_at']),
                checkedInAt: self::moment($row['checked_in_at']),
            );
            $this->participantLinks->wentBack($people[$id], $was, $by, $now);
        }

        $this->restoreRequests($competition, $kept, $current);
    }

    /**
     * @param array<string, CompetitionParticipant> $people
     */
    private function restoreEntries(KeptApproval $kept, array $people, CompetitionParticipant $name): void
    {
        foreach (array_keys(ApprovalRows::written($kept->before->entries, $kept->after->entries)) as $id) {
            $before = $kept->before->entries[$id];
            $division = $before['division_id'] !== null ? $this->divisionRepository->find((string) $before['division_id']) : null;
            $person = $people[(string) $before['participant_id']];

            if (isset($kept->after->entries[$id]) === false) {
                $entry = new CompetitionParticipantRound(
                    id: Uuid::fromString($id),
                    participant: $person,
                    round: $this->roundRepository->get((string) $before['round_id']),
                    team: $before['team_id'] !== null ? $this->teamRepository->get((string) $before['team_id']) : null,
                );
                $entry->changeDivision($division);
                $entry->assignTableNumber(is_int($before['table_number']) ? $before['table_number'] : null);
                $this->participantRoundRepository->save($entry);

                continue;
            }

            $entry = $this->participantRoundRepository->get($id);

            if ($before['division_id'] !== $kept->after->entries[$id]['division_id']) {
                $entry->changeDivision($division);
            }

            if ($entry->participant === $person) {
                continue;
            }

            $entry->handOverTo($person);

            // The time that waits for the judge, also one sent since
            foreach ($this->timeProposalRepository->ofEntriesSentBy($name, [$entry->team !== null ? RoundEntryRef::team($entry->team->id->toString()) : $entry->entryRef()]) as $proposal) {
                $proposal->senderGoesOnAs($person);
            }
        }
    }

    /**
     * @param array<string, CompetitionParticipant> $people
     */
    private function restoreRegistrations(KeptApproval $kept, array $people): void
    {
        $there = [];

        foreach ($this->registrationRepository->ofParticipants(array_values($people)) as $registrations) {
            foreach ($registrations as $registration) {
                $there[$registration->id->toString()] = $registration;
            }
        }

        foreach (array_keys(ApprovalRows::written($kept->before->registrations, $kept->after->registrations)) as $id) {
            $before = $kept->before->registrations[$id] ?? null;

            if ($before === null) {
                $this->registrationRepository->delete($there[$id]);

                continue;
            }

            $registration = $there[$id] ?? null;

            if ($registration === null) {
                $registration = new CompetitionRoundRegistration(
                    Uuid::fromString($id),
                    $people[(string) $before['participant_id']],
                    $before['round_id'] !== null ? $this->roundRepository->get((string) $before['round_id']) : null,
                );
                $this->registrationRepository->save($registration);
            }

            $registration->goBackTo(
                registeredAt: self::moment($before['registered_at']),
                waitingSince: self::moment($before['waiting_since']),
                paidAt: self::moment($before['paid_at']),
                checkedInAt: self::moment($before['checked_in_at']),
                division: $before['division_id'] !== null ? $this->divisionRepository->find((string) $before['division_id']) : null,
            );
        }
    }

    /**
     * Who looks after a pair or team registered as a whole, and that it is paid
     */
    private function restoreTeams(KeptApproval $kept): void
    {
        foreach (array_keys(ApprovalRows::written($kept->before->teams, $kept->after->teams)) as $id) {
            $before = $kept->before->teams[$id] ?? null;

            if ($before !== null) {
                $this->teamRegistrationRepository->find($id)?->goBackTo(
                    captain: is_string($before['captain_id']) ? $this->participantRepository->get($before['captain_id']) : null,
                    paidAt: self::moment($before['paid_at']),
                );
            }
        }
    }

    /**
     * The request waits for the organiser again, and so do the ones that ended with it - not of somebody who asked for
     * another name since
     */
    private function restoreRequests(Competition $competition, KeptApproval $kept, ApprovalRows $current): void
    {
        $ended = [];

        foreach (array_keys(ApprovalRows::written($kept->before->requests, $kept->after->requests)) as $id) {
            if (
                ($kept->before->requests[$id]['status'] ?? null) === LinkRequestStatus::Pending->value
                && ($current->requests[$id]['status'] ?? null) === ($kept->after->requests[$id]['status'] ?? null)
            ) {
                $ended[] = $id;
            }
        }

        foreach ($this->requestRepository->byIds($ended) as $request) {
            if ($this->requestRepository->pendingOfPlayer($competition->id->toString(), $request->player->id->toString()) === []) {
                $request->waitAgain();
            }
        }
    }

    private function read(Competition $competition, SheetApproval $approval): ApprovalRows
    {
        return $this->getApprovalRows->of($competition->id->toString(), $approval->participantIds(), $approval->playerId);
    }

    /**
     * @return list<string>
     */
    private function answeredQuestions(CompetitionParticipant $participant): array
    {
        if ($participant->competition->registrationHasOwnQuestions === false) {
            return [];
        }

        $questionIds = [];

        foreach ($participant->ownRegistrationAnswers as $answer) {
            if ($answer->answer()->isEmpty() === false) {
                $questionIds[] = $answer->question->id->toString();
            }
        }

        return $questionIds;
    }

    /**
     * @param array<string, null|string|int|bool> $one
     * @param array<string, null|string|int|bool> $other
     * @param list<string> $columns
     */
    private static function isSame(array $one, array $other, array $columns): bool
    {
        return array_all($columns, static fn (string $column): bool => ($one[$column] ?? null) === ($other[$column] ?? null));
    }

    private static function moment(null|string|int|bool $value): null|DateTimeImmutable
    {
        return is_string($value) ? new DateTimeImmutable($value) : null;
    }
}

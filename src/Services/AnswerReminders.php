<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Results\AnswerRemindersOfEvent;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Results\PersonWithMissingAnswers;
use SpeedPuzzling\Web\Results\RegistrantInRounds;
use SpeedPuzzling\Web\Results\RegistrationAnswersOfEvent;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * Who still owes an event answers to its own questions, and who of them the organisers' "Ask by e-mail" may write to
 * (docs/features/competitions-management/registration.md "Asking by e-mail"). The one place that decides it: for the window of the
 * participants sheet, for the button under the event's lock, and once more when an e-mail's turn comes in the queue.
 */
readonly final class AnswerReminders
{
    public function __construct(
        private Connection $database,
        private RegistrationAnswersForOrganisers $registrationAnswers,
        private GetRoundRegistrations $getRoundRegistrations,
        private ClockInterface $clock,
    ) {
    }

    /** While people can open their page and answer there */
    public function areOpenAt(Competition $competition): bool
    {
        return $competition->registrationManaged
            && $competition->asksOwnRegistrationQuestions()
            && $competition->isPubliclyVisible()
            && $competition->takesChangedRegistrationAnswers($this->clock->now());
    }

    /**
     * @param null|RegistrationAnswersOfEvent $answers when they are read already
     *
     * @return null|AnswerRemindersOfEvent null = nobody can be asked: AnswerReminders::areOpenAt()
     */
    public function atEvent(Competition $competition, null|RegistrationAnswersOfEvent $answers = null): null|AnswerRemindersOfEvent
    {
        return $this->areOpenAt($competition) ? $this->read($competition->id->toString(), answers: $answers) : null;
    }

    /** As the event is now: null = nothing is missing from them any more, or they may not be written to */
    public function ofPerson(Competition $competition, string $participantId): null|PersonWithMissingAnswers
    {
        $person = $this->areOpenAt($competition) ? $this->read($competition->id->toString(), $participantId)->people[$participantId] ?? null : null;

        return $person?->mayBeWrittenTo() === true ? $person : null;
    }

    private function read(string $competitionId, null|string $onlyId = null, null|RegistrationAnswersOfEvent $answers = null): AnswerRemindersOfEvent
    {
        $answers ??= $this->registrationAnswers->atEvent($competitionId, $onlyId);
        $inTeams = $this->registrationAnswers->inTeams($competitionId, $answers);
        $rounds = match (true) {
            $answers->choosesRounds === false => null,
            $onlyId !== null => [$onlyId => $this->getRoundRegistrations->ofParticipant($competitionId, $onlyId)],
            default => $this->getRoundRegistrations->ofCompetition($competitionId),
        };
        $rows = $this->rows($competitionId);
        $history = self::historyOf($rows);
        $people = [];
        $askedAt = [];
        $somebodyLeftSomeEmpty = false;

        foreach ($rows as $row) {
            if ($row['is_removed'] || ($onlyId !== null && $row['id'] !== $onlyId)) {
                continue;
            }

            $before = $history[self::keyOf($row)];

            if ($before['askedAt'] !== null) {
                $askedAt[$row['id']] = $before['askedAt'];
            }

            $open = $answers->openOf(
                new RegistrantInRounds(
                    $row['id'],
                    $row['registration_status'] === RegistrationStatus::Waitlisted->value,
                    $rounds !== null ? $rounds[$row['id']] ?? new PersonsRounds() : null,
                    $row['registered_at'] !== null ? new DateTimeImmutable($row['registered_at']) : null,
                ),
                $inTeams[$row['id']] ?? [],
                canBeAsked: $row['address'] !== null,
            );
            $somebodyLeftSomeEmpty = $somebodyLeftSomeEmpty || $open->hasLeftSomeEmpty;

            if ($open->questions !== []) {
                $people[$row['id']] = new PersonWithMissingAnswers(
                    participantId: $row['id'],
                    name: $row['name'],
                    address: $row['address'],
                    locale: $row['locale'] ?? 'en',
                    questions: $open->questions,
                    mayStillSayNotKnownYet: $open->mayStillSayNotKnownYet,
                    askedAt: $before['askedAt'],
                    timesAsked: $before['times'],
                    // One family, one address: the "no" of one of them is the address's
                    wantsNone: $before['wantsNone'] || ($row['address'] !== null && array_any($rows, static fn (array $one): bool => $one['wants_none'] && $one['address'] === $row['address'])),
                );
            }
        }

        return new AnswerRemindersOfEvent($people, $askedAt, $somebodyLeftSomeEmpty, $this->clock->now());
    }

    /**
     * No address = nobody writes to them. An account's counts once it is confirmed, also after it was changed: until then it may be a
     * stranger's.
     *
     * Everybody at the event, and who was asked or said no before their row was removed
     *
     * @return list<array{id: string, name: string, player_id: null|string, registration_status: null|string, registered_at: null|string, is_removed: bool, answers_reminded_at: null|string, answer_reminders: int, wants_none: bool, address: null|string, locale: null|string}>
     */
    private function rows(string $competitionId): array
    {
        /** @var list<array{id: string, name: string, player_id: null|string, registration_status: null|string, registered_at: null|string, is_removed: bool, answers_reminded_at: null|string, answer_reminders: int, wants_none: bool, address: null|string, locale: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cp.id, cp.name, cp.player_id, cp.registration_status, cp.registered_at,
    cp.deleted_at IS NOT NULL AS is_removed,
    cp.answers_reminded_at, cp.answer_reminders,
    cp.answer_reminders_refused_at IS NOT NULL AS wants_none,
    LOWER(CASE WHEN cp.player_id IS NULL THEN guest.email WHEN ua.email_verified_at IS NOT NULL THEN ua.email END) AS address,
    CASE WHEN cp.player_id IS NOT NULL THEN p.locale ELSE guest.locale END AS locale
FROM competition_participant cp
LEFT JOIN player p ON p.id = cp.player_id
LEFT JOIN user_account ua ON ua.user_id = p.user_id
LEFT JOIN guest_registration guest ON guest.participant_id = cp.id
WHERE cp.competition_id = :competitionId
    AND (cp.deleted_at IS NULL OR cp.answers_reminded_at IS NOT NULL OR cp.answer_reminders_refused_at IS NOT NULL)
ORDER BY cp.name, cp.id
SQL,
            ['competitionId' => $competitionId],
        );

        return $rows;
    }

    /**
     * @param list<array{name: string, player_id: null|string, answers_reminded_at: null|string, answer_reminders: int, wants_none: bool, ...}> $rows
     *
     * @return array<string, array{askedAt: null|DateTimeImmutable, times: int, wantsNone: bool}>
     */
    private static function historyOf(array $rows): array
    {
        $history = [];

        foreach ($rows as $row) {
            $key = self::keyOf($row);
            $before = $history[$key] ?? ['askedAt' => null, 'times' => 0, 'wantsNone' => false];
            $askedAt = $row['answers_reminded_at'] !== null ? new DateTimeImmutable($row['answers_reminded_at']) : null;
            $history[$key] = [
                'askedAt' => max($before['askedAt'], $askedAt),
                'times' => $before['times'] + $row['answer_reminders'],
                'wantsNone' => $before['wantsNone'] || $row['wants_none'],
            ];
        }

        return $history;
    }

    /**
     * The same person on another row. Without an account by the name: a registration that was given back leaves no address, and one
     * e-mail too few is better than one too many.
     *
     * @param array{name: string, player_id: null|string, ...} $row
     */
    private static function keyOf(array $row): string
    {
        return $row['player_id'] ?? 'name:' . mb_strtolower($row['name']);
    }
}

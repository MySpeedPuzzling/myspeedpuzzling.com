<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetChangedAnswer;
use SpeedPuzzling\Web\Results\ParticipantsSheet\ParticipantsSheetChangedAnswers;
use SpeedPuzzling\Web\Value\RegistrationLookTimes;

/**
 * Which answers to an organiser's own questions people have changed since this organiser last looked (registration.md "Own questions").
 * For the event's organisers only, and only at an event with questions: two statements.
 */
readonly final class GetChangedRegistrationAnswers
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function forOrganiser(string $competitionId, string $playerId): ParticipantsSheetChangedAnswers
    {
        /** @var false|array{shown_since: string, looked_at: string} $look */
        $look = $this->database->fetchAssociative(
            'SELECT shown_since, looked_at FROM competition_registration_look WHERE competition_id = :competitionId AND player_id = :playerId',
            ['competitionId' => $competitionId, 'playerId' => $playerId],
        );

        if ($look === false) {
            return new ParticipantsSheetChangedAnswers(hasStart: false);
        }

        $since = new RegistrationLookTimes(new DateTimeImmutable($look['shown_since']), new DateTimeImmutable($look['looked_at']))->shownAt($this->clock->now());

        // In the very second of the look, too: rather twice than never
        /** @var list<array{participant_id: string, question_id: string, changed_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT changed.participant_id, changed.question_id, changed.changed_at
FROM competition_registration_question question
INNER JOIN competition_registration_change changed ON changed.question_id = question.id
INNER JOIN competition_participant participant ON participant.id = changed.participant_id
WHERE question.competition_id = :competitionId
    AND question.put_aside_at IS NULL
    AND changed.changed_at >= :since
    AND participant.deleted_at IS NULL
ORDER BY changed.changed_at DESC, participant.name, question.position, changed.id
SQL,
            ['competitionId' => $competitionId, 'since' => $since->format('Y-m-d H:i:s')],
        );

        return new ParticipantsSheetChangedAnswers(hasStart: true, list: array_map(
            static fn (array $row): ParticipantsSheetChangedAnswer => new ParticipantsSheetChangedAnswer(
                $row['participant_id'],
                $row['question_id'],
                new DateTimeImmutable($row['changed_at'])->format(DateTimeInterface::ATOM),
            ),
            $rows,
        ));
    }
}

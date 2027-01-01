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
 * And which names in
 * the pairs and teams registered as a whole. For the event's organisers only, and only at an event with either: three statements.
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

        $changed = array_map(
            static fn (array $row): ParticipantsSheetChangedAnswer => new ParticipantsSheetChangedAnswer(
                $row['participant_id'],
                $row['question_id'],
                new DateTimeImmutable($row['changed_at'])->format(DateTimeInterface::ATOM),
            ),
            $rows,
        );
        $renamed = $this->renamed($competitionId, $since);

        if ($renamed !== []) {
            $changed = [...$renamed, ...$changed];
            usort($changed, static fn (ParticipantsSheetChangedAnswer $one, ParticipantsSheetChangedAnswer $other): int => $other->at <=> $one->at);
        }

        return new ParticipantsSheetChangedAnswers(hasStart: true, list: $changed);
    }

    /**
     * The names people of a pair or team registered as a whole have changed: its own, and of somebody the captain wrote down
     *
     * @return list<ParticipantsSheetChangedAnswer>
     */
    private function renamed(string $competitionId, DateTimeImmutable $since): array
    {
        /** @var list<array{participant_id: null|string, team_id: null|string, renamed_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT NULL AS participant_id, registration.team_id, registration.renamed_at
FROM competition_round round
INNER JOIN competition_team_registration registration ON registration.round_id = round.id
WHERE round.competition_id = :competitionId
    AND round.registers_whole_teams
    AND registration.team_id IS NOT NULL
    AND registration.renamed_at >= :since
UNION ALL
SELECT place.participant_id, NULL, place.renamed_at
FROM competition_round round
INNER JOIN competition_team_registration registration ON registration.round_id = round.id
INNER JOIN competition_team_place place ON place.registration_id = registration.id
INNER JOIN competition_participant participant ON participant.id = place.participant_id
WHERE round.competition_id = :competitionId
    AND round.registers_whole_teams
    AND place.renamed_at >= :since
    AND participant.deleted_at IS NULL
ORDER BY renamed_at DESC
SQL,
            ['competitionId' => $competitionId, 'since' => $since->format('Y-m-d H:i:s')],
        );

        return array_map(static fn (array $row): ParticipantsSheetChangedAnswer => new ParticipantsSheetChangedAnswer(
            personId: $row['participant_id'],
            questionId: null,
            at: new DateTimeImmutable($row['renamed_at'])->format(DateTimeInterface::ATOM),
            teamId: $row['team_id'],
        ), $rows);
    }
}

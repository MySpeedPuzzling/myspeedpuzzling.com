<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\PersonsRegistrationQuestions;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Results\RegistrationQuestionAsked;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RegistrationNamedPerson;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswer;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOption;
use SpeedPuzzling\Web\Value\RegistrationQuestionPreset;
use SpeedPuzzling\Web\Value\RegistrationQuestionRound;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The organiser's own questions for the pages people register on (docs/features/competitions-management/registration.md "Own
 * questions"): one statement, a second one for the answers of somebody registered - and none at an event without questions.
 * The questions are the very values CompetitionRegistrationQuestion::question() makes (GetRegistrationQuestionsTest).
 */
readonly final class GetRegistrationQuestions
{
    public function __construct(
        private Connection $database,
        private GetPersonsTeams $getPersonsTeams,
    ) {
    }

    /** Null = the event asks nothing of its own */
    public function forSomebodyNew(CompetitionEvent $event): null|PersonsRegistrationQuestions
    {
        return $event->asksOwnRegistrationQuestions()
            ? new PersonsRegistrationQuestions($this->ofCompetition($event->id), $event->registrationByRound)
            : null;
    }

    /**
     * For the person themselves only: it holds what they answered
     *
     * @param PersonsRounds $rounds what they have, where people choose their rounds
     */
    public function forParticipant(CompetitionEvent $event, string $participantId, PersonsRounds $rounds = new PersonsRounds()): null|PersonsRegistrationQuestions
    {
        if ($event->asksOwnRegistrationQuestions() === false) {
            return null;
        }

        $questions = $this->ofCompetition($event->id);
        $asksPairsAndTeams = array_any($questions, static fn (RegistrationQuestionAsked $asked): bool => $asked->question->kind === RegistrationQuestionKind::PairOrTeam && $asked->question->isAside === false);

        return new PersonsRegistrationQuestions(
            $questions,
            $event->registrationByRound,
            $this->answersOf($participantId),
            array_keys($rounds->rounds),
            isFirstTime: $event->registrationByRound && $rounds->rounds === [],
            teams: $asksPairsAndTeams ? $this->getPersonsTeams->ofParticipant($event->id, $participantId) : [],
        );
    }

    /**
     * @return array<string, RegistrationQuestionAsked> by id, in the organiser's order, those put aside too
     */
    public function ofCompetition(string $competitionId): array
    {
        /** @var list<array{id: string, kind: string, preset: null|string, label: null|string, help: null|string, is_required: bool, may_stay_open: bool, options: string, max_people: null|int, max_number: null|int, asks_team_name: bool, asks_people: bool, only_chosen_rounds: bool, is_aside: bool, created_at: string, rounds: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT q.id, q.kind, q.preset, q.label, q.help, q.is_required, q.may_stay_open, q.options, q.max_people, q.max_number, q.asks_team_name, q.asks_people,
    q.only_chosen_rounds, q.put_aside_at IS NOT NULL AS is_aside, q.created_at,
    (
        SELECT COALESCE(json_agg(json_build_object('id', cr.id, 'name', cr.name, 'generated_name', cr.generated_name, 'category', cr.category, 'team_size', cr.team_size, 'whole_teams', cr.registers_whole_teams) ORDER BY cr.starts_at, cr.id), '[]')
        FROM competition_registration_question_round qr
        INNER JOIN competition_round cr ON cr.id = qr.round_id
        WHERE qr.question_id = q.id
    ) AS rounds
FROM competition_registration_question q
WHERE q.competition_id = :competitionId
ORDER BY q.position, q.id
SQL,
            ['competitionId' => $competitionId],
        );

        $questions = [];

        foreach ($rows as $row) {
            $questions[$row['id']] = self::asked($row);
        }

        return $questions;
    }

    /**
     * @return array<string, RegistrationQuestionRound> by id, by their start
     */
    public function pairAndTeamRounds(string $competitionId): array
    {
        return $this->roundsWhere("cr.category <> 'solo'", $competitionId);
    }

    /**
     * Without those a "Pair or team" question is about, also one that is no longer asked: it can be asked again
     *
     * @return array<string, RegistrationQuestionRound> by id, by their start
     */
    public function pairAndTeamRoundsNotAsked(string $competitionId): array
    {
        return $this->roundsWhere(
            <<<SQL
cr.category <> 'solo' AND NOT cr.registers_whole_teams AND NOT EXISTS (
    SELECT 1
    FROM competition_registration_question_round qr
    INNER JOIN competition_registration_question q ON q.id = qr.question_id
    WHERE qr.round_id = cr.id AND q.kind = 'pair_or_team'
)
SQL,
            $competitionId,
        );
    }

    /**
     * @return array<string, RegistrationQuestionRound>
     */
    private function roundsWhere(string $condition, string $competitionId): array
    {
        /** @var string $rounds */
        $rounds = $this->database->fetchOne(
            <<<SQL
SELECT COALESCE(json_agg(json_build_object('id', cr.id, 'name', cr.name, 'generated_name', cr.generated_name, 'category', cr.category, 'team_size', cr.team_size, 'whole_teams', cr.registers_whole_teams) ORDER BY cr.starts_at, cr.id), '[]')
FROM competition_round cr
WHERE cr.competition_id = :competitionId AND {$condition}
SQL,
            ['competitionId' => $competitionId],
        );

        return array_column(self::rounds($rounds), null, 'id');
    }

    private function answersOf(string $participantId): RegistrationOwnAnswers
    {
        return $this->answers('a.participant_id = :participantId', ['participantId' => $participantId])[strtolower($participantId)] ?? new RegistrationOwnAnswers();
    }

    /**
     * For the event's organisers only (RegistrationAnswersForOrganisers)
     *
     * @return array<string, RegistrationOwnAnswers> participant id => theirs, whoever answered something
     */
    public function answersAt(string $competitionId, null|string $participantId = null): array
    {
        return $this->answers(
            'a.question_id IN (SELECT q.id FROM competition_registration_question q WHERE q.competition_id = :competitionId)' . ($participantId !== null ? ' AND a.participant_id = :participantId' : ''),
            ['competitionId' => $competitionId, ...($participantId !== null ? ['participantId' => $participantId] : [])],
        );
    }

    /**
     * Options somebody chose, without whom: they are never deleted, only put aside
     *
     * @return array<string, int> option id => people registered now who chose it, 0 = only somebody who cancelled
     */
    public function peopleByChosenOption(string $questionId): array
    {
        /** @var array<string, int> $people */
        $people = $this->database->fetchAllKeyValue(
            <<<SQL
SELECT chosen.id, COUNT(*) FILTER (WHERE p.deleted_at IS NULL)
FROM competition_registration_answer a
INNER JOIN competition_participant p ON p.id = a.participant_id
CROSS JOIN LATERAL jsonb_array_elements_text(a.option_ids) AS chosen(id)
WHERE a.question_id = :questionId
GROUP BY chosen.id
SQL,
            ['questionId' => $questionId],
        );

        return $people;
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<string, RegistrationOwnAnswers> by participant id
     */
    private function answers(string $condition, array $parameters): array
    {
        /** @var list<array{participant_id: string, question_id: string, text: null|string, option_ids: string, people: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT a.participant_id, a.question_id, a.text, a.option_ids,
    (SELECT COALESCE(json_agg(np.name ORDER BY np.position), '[]') FROM competition_registration_named_puzzler np WHERE np.answer_id = a.id) AS people
FROM competition_registration_answer a
WHERE {$condition}
SQL,
            $parameters,
        );

        $answers = [];

        foreach ($rows as $row) {
            /** @var list<string> $optionIds */
            $optionIds = json_decode($row['option_ids'], true, flags: JSON_THROW_ON_ERROR);
            /** @var list<string> $people */
            $people = json_decode($row['people'], true, flags: JSON_THROW_ON_ERROR);
            // Only the names: no page and no organiser is told which account somebody was picked from
            $answer = new RegistrationOwnAnswer($row['text'] ?? '', $optionIds, RegistrationNamedPerson::typed(...$people));
            // As CompetitionRegistrationAnswer::answer()
            $answers[$row['participant_id']][$row['question_id']] = $answer->isOpen() ? new RegistrationOwnAnswer(isNotKnownYet: true) : $answer;
        }

        return array_map(static fn (array $theirs): RegistrationOwnAnswers => new RegistrationOwnAnswers($theirs), $answers);
    }

    /**
     * @param array{id: string, kind: string, preset: null|string, label: null|string, help: null|string, is_required: bool, may_stay_open: bool, options: string, max_people: null|int, max_number: null|int, asks_team_name: bool, asks_people: bool, only_chosen_rounds: bool, is_aside: bool, created_at: string, rounds: string} $row
     */
    private static function asked(array $row): RegistrationQuestionAsked
    {
        /** @var list<array{id: string, label: string, aside?: bool}> $options */
        $options = json_decode($row['options'], true, flags: JSON_THROW_ON_ERROR);
        $kind = RegistrationQuestionKind::from($row['kind']);
        $chosen = self::rounds($row['rounds']);
        $rounds = RegistrationQuestion::roundsThatCount($kind, $chosen);

        return new RegistrationQuestionAsked(new RegistrationQuestion(
            id: $row['id'],
            kind: $kind,
            label: $row['label'],
            help: $row['help'],
            isRequired: $row['is_required'],
            options: array_map(RegistrationQuestionOption::fromStored(...), $options),
            maxPeople: $kind === RegistrationQuestionKind::PairOrTeam ? RegistrationQuestion::partnersIn($rounds) : $row['max_people'] ?? 0,
            asksTeamName: $row['asks_team_name'],
            asksPeople: $row['asks_people'],
            onlyChosenRounds: $row['only_chosen_rounds'],
            roundIds: array_map(static fn (RegistrationQuestionRound $round): string => $round->id, $rounds),
            isAside: $row['is_aside'],
            preset: $row['preset'] !== null ? RegistrationQuestionPreset::from($row['preset']) : null,
            mayStayOpen: $row['may_stay_open'],
            maxNumber: $row['max_number'],
        ), $rounds, new DateTimeImmutable($row['created_at']), $rounds === [] && array_any($chosen, static fn (RegistrationQuestionRound $round): bool => $round->registersWholeTeams));
    }

    /**
     * @return list<RegistrationQuestionRound>
     */
    private static function rounds(string $json): array
    {
        /** @var list<array{id: string, name: string, generated_name: null|array<mixed>, category: string, team_size: null|int, whole_teams: bool}> $rounds */
        $rounds = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return array_map(static function (array $round): RegistrationQuestionRound {
            $category = RoundCategory::from($round['category']);

            return new RegistrationQuestionRound(
                $round['id'],
                $round['name'],
                GeneratedRoundName::fromStored($round['generated_name']),
                $category,
                $category->expectedTeamSize($round['team_size']),
                $round['whole_teams'],
            );
        }, $rounds);
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Doctrine\DBAL\Connection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Query\GetCompetitionParticipantsForManagement;
use SpeedPuzzling\Web\Query\GetCompetitionRoundsForManagement;
use SpeedPuzzling\Web\Query\GetRegistrationPhones;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\ManageableCompetitionParticipant;
use SpeedPuzzling\Web\Results\PersonsRounds;
use SpeedPuzzling\Web\Results\RoundRegistrant;
use SpeedPuzzling\Web\Value\RegistrationAnswerState;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The export is meant to be edited and imported back: imported unchanged it changes nothing.
 * So it carries the participant's id and one team column per pair/team round - a team belongs
 * to one round, a single team_name would land in every pair/team round of the row.
 */
readonly final class CompetitionParticipantExporter
{
    /**
     * The columns of the downloadable template - an event-less sheet for new participants. A player is named by their
     * #code (what organisers collect at registration - participant-linking.md §7.3); the import reads ids and profile
     * links in the same column.
     */
    private const array TEMPLATE_HEADERS = ['name', 'country', 'external_id', 'email', 'msp_code', 'status', 'round_names', 'team_name'];

    /**
     * The export's: `msp_player_id` is the round-trip key, `msp_code` is there to read (and to name a player on a row
     * added by hand - the import reads it where the id is empty). Written for public profiles only: the file leaves the
     * site, like a printed name tag. `email` is the organiser's own address of the person (participant-linking.md §7.3) -
     * the export is the organiser's file.
     */
    private const array EXPORT_HEADERS = ['name', 'country', 'external_id', 'email', 'msp_player_id', 'msp_code', 'status', 'round_names', 'team_name'];

    /**
     * Only in the export of an event that manages registration, after every other column
     * (docs/features/competitions-management/registration.md): what the organiser sees in the participants sheet.
     * The import knows them and reads nothing from them - registrations change on the site, never through a file.
     */
    public const array REGISTRATION_HEADERS = ['registration_status', 'paid_at', 'checked_in_at'];

    /**
     * "registered team: <round>", only for a round where one person registers the whole pair or team: who looks after it, its
     * free places, and who is written down while it waits - never read back
     */
    public const string WHOLE_TEAM_COLUMN_PREFIX = 'registered team:';

    /** Last, only where the registration asks for a phone number or somebody has one (registration.md "Phone number") - never read back */
    public const string PHONE_HEADER = 'phone';

    /** "yes" for whom the public does not see (hidden-names.md) - only where somebody is hidden, never read back */
    public const string HIDDEN_HEADER = 'hidden_from_public';

    /**
     * "question: T-shirt size": the organiser's own questions, the very last - never read back. The word before the label keeps
     * a question called "Phone" or "Team name: Pairs" from being one of the columns above.
     */
    public const string QUESTION_COLUMN_PREFIX = 'question:';

    /** What a cell can say beside the answer. An empty one: the question is not about this person */
    public const string NOT_KNOWN_YET = '(not known yet)';
    public const string NOT_ANSWERED = '(not answered yet)';
    /** Asked whom they want in their pair or team, and in one by now: its name stands in the round's column */
    public const string IN_TEAM = '(in a pair or team)';

    /** A column "division: <round>" holds the entry's division in that round (ColumnMapping reads it back) */
    public const string DIVISION_COLUMN_PREFIX = 'division:';

    public function __construct(
        private GetCompetitionParticipantsForManagement $getParticipants,
        private GetCompetitionRoundsForManagement $getRounds,
        private Connection $database,
        private CompetitionRepository $competitionRepository,
        private CompetitionRoundRepository $roundRepository,
        private GetRoundRegistrations $getRoundRegistrations,
        private GetRegistrationPhones $getRegistrationPhones,
        private RegistrationAnswersForOrganisers $registrationAnswers,
    ) {
    }

    public function export(string $competitionId): string
    {
        $participants = $this->getParticipants->all($competitionId, includeDeleted: false);
        $rounds = $this->getRounds->ofCompetition($competitionId);

        $roundNameMap = [];
        /** @var array<string, string> $teamRounds roundId => round name, pair/team rounds only */
        $teamRounds = [];
        foreach ($rounds as $round) {
            $roundNameMap[$round->id] = $round->name;

            if ($round->category !== RoundCategory::Solo) {
                $teamRounds[$round->id] = $round->name;
            }
        }

        $teamNames = $this->fetchTeamNames($competitionId);
        $publicCodes = $this->fetchPublicCodes($competitionId);

        // Rounds that use divisions (shared-puzzles-and-divisions.md §3.4) - a "division: <round>" column each, read
        // back by the import; an event without divisions exports what it always did
        $divisionRoundIds = $this->fetchDivisionRounds($competitionId);
        /** @var array<string, string> $divisionRounds roundId => round name */
        $divisionRounds = [];
        foreach ($rounds as $round) {
            if (isset($divisionRoundIds[$round->id])) {
                $divisionRounds[$round->id] = $round->name;
            }
        }
        $divisionNames = $divisionRounds !== [] ? $this->fetchDivisionNames($competitionId) : [];

        $headers = self::EXPORT_HEADERS;
        foreach ($teamRounds as $roundName) {
            $headers[] = CompetitionParticipantImporter::TEAM_COLUMN_PREFIX . ' ' . $roundName;
        }
        foreach ($divisionRounds as $roundName) {
            $headers[] = self::DIVISION_COLUMN_PREFIX . ' ' . $roundName;
        }
        $headers[] = 'participant_id';

        $competition = $this->competitionRepository->get($competitionId);
        $registrationTimezone = $competition->registrationManaged
            ? RoundTimezone::resolve($competition->registrationTimezone, $competition->locationCountryCode, $competition->series?->locationCountryCode)
            : null;

        // People choose their rounds: paid = every place of theirs is
        $peoplesRounds = $competition->takesRegistrationsByRound() ? $this->getRoundRegistrations->ofCompetition($competitionId) : null;

        if ($registrationTimezone !== null) {
            $headers = [...$headers, ...self::REGISTRATION_HEADERS];
        }

        $wholeTeamRoundIds = $peoplesRounds !== null ? array_map(
            static fn (CompetitionRound $round): string => $round->id->toString(),
            $this->roundRepository->registeringWholeTeams($competition),
        ) : [];
        $wholeTeamRounds = array_intersect_key($teamRounds, array_flip($wholeTeamRoundIds));

        foreach ($wholeTeamRounds as $roundName) {
            $headers[] = self::WHOLE_TEAM_COLUMN_PREFIX . ' ' . $roundName;
        }

        $phones = $this->getRegistrationPhones->areShownAt($competitionId) ? $this->getRegistrationPhones->ofCompetition($competitionId) : null;

        if ($phones !== null) {
            $headers[] = self::PHONE_HEADER;
        }

        $somebodyHidden = array_any($participants, static fn (ManageableCompetitionParticipant $participant): bool => $participant->isNameHidden);

        if ($somebodyHidden) {
            $headers[] = self::HIDDEN_HEADER;
        }

        $answers = $competition->registrationHasOwnQuestions ? $this->registrationAnswers->atEvent($competitionId) : null;

        $inTeams = $answers !== null ? $this->registrationAnswers->inTeams($competitionId, $answers) : [];

        foreach ($answers->questions ?? [] as $question) {
            $headers[] = self::QUESTION_COLUMN_PREFIX . ' ' . $question->label;
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $col = 1;
        foreach ($headers as $header) {
            // A question may start with = - as text, whatever it says
            $sheet->setCellValueExplicit([$col, 1], $header, DataType::TYPE_STRING);
            $col++;
        }

        $row = 2;
        foreach ($participants as $participant) {
            $assignedRoundNames = [];
            foreach ($participant->roundIds as $roundId) {
                if (isset($roundNameMap[$roundId])) {
                    $assignedRoundNames[] = $roundNameMap[$roundId];
                }
            }

            $values = [
                $participant->participantName,
                $participant->participantCountry?->name,
                $participant->externalId,
                $participant->email,
                $participant->playerId,
                isset($publicCodes[$participant->participantId]) ? '#' . strtoupper($publicCodes[$participant->participantId]) : null,
                'active',
                implode(', ', $assignedRoundNames),
                null, // team_name: one team for every pair/team round of the row - never written, the per-round columns are
            ];

            foreach (array_keys($teamRounds) as $roundId) {
                $values[] = $teamNames[$participant->participantId][$roundId] ?? null;
            }

            foreach (array_keys($divisionRounds) as $roundId) {
                $values[] = $divisionNames[$participant->participantId][$roundId] ?? null;
            }

            $values[] = $participant->participantId;

            if ($registrationTimezone !== null) {
                // Rows without a status hold a spot - reserved, as in the participants sheet
                $status = $participant->registrationStatus ?? RegistrationStatus::Reserved;
                $paidAt = $participant->paidAt;

                if ($peoplesRounds !== null) {
                    $theirs = $peoplesRounds[$participant->participantId] ?? new PersonsRounds();
                    $status = $theirs->statusAtTheEvent($status);
                    $paidAt = $status === RegistrationStatus::Paid ? $theirs->lastPaidAt() : $paidAt;
                }

                $values[] = $status->value;
                $values[] = $paidAt !== null ? RoundTimezone::toLocal($paidAt, $registrationTimezone)->format('Y-m-d H:i') : null;
                $values[] = $participant->checkedInAt !== null ? RoundTimezone::toLocal($participant->checkedInAt, $registrationTimezone)->format('Y-m-d H:i') : null;
            }

            foreach (array_keys($wholeTeamRounds) as $roundId) {
                $values[] = self::wholeTeam(($peoplesRounds[$participant->participantId] ?? null)->rounds[$roundId] ?? null);
            }

            if ($phones !== null) {
                $values[] = $phones[$participant->participantId] ?? null;
            }

            if ($somebodyHidden) {
                $values[] = $participant->isNameHidden ? 'yes' : null;
            }

            $theirAnswers = $answers?->of($participant->participantId, array_keys($peoplesRounds[$participant->participantId]->rounds ?? [])) ?? [];

            foreach ($answers->questions ?? [] as $question) {
                $answer = $theirAnswers[$question->id] ?? null;
                $values[] = match (true) {
                    $answer === null => null,
                    isset($inTeams[$participant->participantId][$question->id]) => self::IN_TEAM,
                    $answer->state === RegistrationAnswerState::Answered => $answer->text,
                    $answer->state === RegistrationAnswerState::NotKnownYet => self::NOT_KNOWN_YET,
                    default => self::NOT_ANSWERED,
                };
            }

            $col = 1;
            foreach ($values as $value) {
                $sheet->setCellValueExplicit([$col, $row], $value, DataType::TYPE_STRING);
                $col++;
            }

            $row++;
        }

        return $this->writeToString($spreadsheet);
    }

    /** In the row of whoever looks after it */
    private static function wholeTeam(null|RoundRegistrant $place): null|string
    {
        $team = $place?->team;

        if ($place === null || $team === null || $team->isLedBy($place->participantId) === false) {
            return null;
        }

        if ($place->isWaiting()) {
            return $team->teammates !== [] ? 'waits with ' . implode(', ', $team->teammates) : 'waits';
        }

        $free = max(0, $team->places - $team->people);

        return 'looks after it' . ($free > 0 ? sprintf(', %d of %d places free', $free, $team->places) : '');
    }

    public function downloadTemplate(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $col = 1;
        foreach (self::TEMPLATE_HEADERS as $header) {
            $sheet->setCellValue([$col, 1], $header);
            $col++;
        }

        return $this->writeToString($spreadsheet);
    }

    /**
     * @return array<string, array<string, string>> participant_id => [round_id => team name]
     */
    private function fetchTeamNames(string $competitionId): array
    {
        $query = <<<SQL
SELECT cp.id AS participant_id, cpr.round_id, ct.name AS team_name
FROM competition_participant cp
INNER JOIN competition_participant_round cpr ON cpr.participant_id = cp.id
INNER JOIN competition_team ct ON ct.id = cpr.team_id
WHERE cp.competition_id = :competitionId
    AND cp.deleted_at IS NULL
    AND ct.name IS NOT NULL
SQL;

        $rows = $this->database
            ->executeQuery($query, ['competitionId' => $competitionId])
            ->fetchAllAssociative();

        $result = [];
        foreach ($rows as $row) {
            /** @var array{participant_id: string, round_id: string, team_name: string} $row */
            $result[$row['participant_id']][$row['round_id']] = $row['team_name'];
        }

        return $result;
    }

    /**
     * @return array<string, true> round ids of the event's rounds that use divisions
     */
    private function fetchDivisionRounds(string $competitionId): array
    {
        /** @var list<string> $roundIds */
        $roundIds = $this->database->fetchFirstColumn(
            <<<SQL
SELECT DISTINCT crd.round_id
FROM competition_round_division crd
INNER JOIN competition_round cr ON cr.id = crd.round_id
WHERE cr.competition_id = :competitionId
SQL,
            ['competitionId' => $competitionId],
        );

        return array_fill_keys($roundIds, true);
    }

    /**
     * @return array<string, array<string, string>> participant_id => [round_id => division name] - a solo entry's own, a
     *         pair's/team's for its members
     */
    private function fetchDivisionNames(string $competitionId): array
    {
        $query = <<<SQL
SELECT cp.id AS participant_id, cpr.round_id, d.name AS division_name
FROM competition_participant cp
INNER JOIN competition_participant_round cpr ON cpr.participant_id = cp.id
LEFT JOIN competition_team ct ON ct.id = cpr.team_id
INNER JOIN competition_division d ON d.id = COALESCE(ct.division_id, cpr.division_id)
WHERE cp.competition_id = :competitionId
    AND cp.deleted_at IS NULL
SQL;

        $result = [];
        foreach ($this->database->fetchAllAssociative($query, ['competitionId' => $competitionId]) as $row) {
            /** @var array{participant_id: string, round_id: string, division_name: string} $row */
            $result[$row['participant_id']][$row['round_id']] = $row['division_name'];
        }

        return $result;
    }

    /**
     * @return array<string, string> participant_id => the linked player's code, public profiles only
     */
    private function fetchPublicCodes(string $competitionId): array
    {
        $query = <<<SQL
SELECT cp.id AS participant_id, p.code
FROM competition_participant cp
INNER JOIN player p ON p.id = cp.player_id
WHERE cp.competition_id = :competitionId
    AND cp.deleted_at IS NULL
    AND p.is_private = false
SQL;

        $result = [];
        foreach ($this->database->fetchAllAssociative($query, ['competitionId' => $competitionId]) as $row) {
            /** @var array{participant_id: string, code: string} $row */
            $result[$row['participant_id']] = $row['code'];
        }

        return $result;
    }

    private function writeToString(Spreadsheet $spreadsheet): string
    {
        $writer = new Xlsx($spreadsheet);
        $tempFile = tempnam(sys_get_temp_dir(), 'export_');

        assert(is_string($tempFile));

        $writer->save($tempFile);

        $content = file_get_contents($tempFile);
        unlink($tempFile);

        return $content !== false ? $content : '';
    }
}

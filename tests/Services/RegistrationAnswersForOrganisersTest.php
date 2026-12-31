<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use Doctrine\DBAL\Connection;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\PutRegistrationQuestionAside;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Query\GetParticipantsSheetVersion;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Services\CompetitionParticipantExporter;
use SpeedPuzzling\Web\Services\CompetitionParticipantImporter;
use SpeedPuzzling\Web\Services\RegistrationAnswersForOrganisers;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture as Cup;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\ColumnMapping;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft as Draft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind as Kind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOptionDraft as Option;
use SpeedPuzzling\Web\Value\RegistrationQuestionPreset as Preset;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What the organisers read of the answers to their own questions: the participants sheet's state and the export
 * (docs/features/competitions-management/registration.md "Own questions"). Answered, "I don't know yet" and nothing at all are
 * three things, and "not asked" is a fourth.
 */
final class RegistrationAnswersForOrganisersTest extends KernelTestCase
{
    private const string EVENT = Cup::COMPETITION_RESULTS_CUP;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->event(['registration_managed' => 'true', 'date_from' => '2026-10-14', 'date_to' => null]);
    }

    public function testAnEventWithoutQuestionsKeepsItsStateItsVersionAndItsExport(): void
    {
        $state = $this->state();
        self::assertStringNotContainsString('"questions"', $state);
        self::assertStringNotContainsString('"answers"', $state);
        $version = $this->version();
        $rows = $this->exported();

        $question = $this->ask(Kind::ShortText, new Draft('Where from?'));
        self::assertNotSame($version, $asked = $this->version());
        $this->answer($question, Cup::PARTICIPANT_IVAN, 'Lakeside');
        self::assertNotSame($asked, $answered = $this->version());
        $this->database->executeStatement("UPDATE competition_registration_answer SET text = 'Riverside'");
        self::assertNotSame($answered, $this->version());

        $this->database->executeStatement('DELETE FROM competition_registration_question');
        $this->event(['registration_has_own_questions' => 'false']);
        self::assertSame($version, $this->version());
        self::assertSame($state, $this->state());
        self::assertSame($rows, $this->exported());

        // An online event's table keeps its ways of before until after 28 February 2027
        self::assertStringNotContainsString('"asBefore"', $state);
        $this->event(['is_online' => 'true']);
        self::assertStringContainsString('"asBefore":true', $this->state());
    }

    public function testTheThreeStatesAreToldApart(): void
    {
        $from = $this->ask(Kind::ShortText, new Draft('=Where from?', isRequired: true));
        $this->answer($from, Cup::PARTICIPANT_IVAN, '=1+1');
        $this->answer($from, Cup::PARTICIPANT_DAN, null);

        self::assertSame([['id' => $from, 'label' => '=Where from?', 'edit' => 'text', 'max' => 150, 'notKnownYet' => true]], $this->questions());
        self::assertSame([$from => ['state' => 'answered', 'text' => '=1+1']], $this->answers(Cup::PARTICIPANT_IVAN));
        self::assertSame([$from => ['state' => 'not_known_yet']], $this->answers(Cup::PARTICIPANT_DAN));
        self::assertSame([$from => ['state' => 'not_answered']], $this->answers(Cup::PARTICIPANT_EVA));
        // The person alone, as a registration action answers them
        self::assertSame(
            json_encode([$from => ['state' => 'not_known_yet']]),
            json_encode(self::getContainer()->get(GetParticipantsSheetState::class)->person(self::EVENT, Cup::PARTICIPANT_DAN, null)->jsonSerialize()['answers'] ?? null),
        );

        // Their own page knows two: whoever does not know yet still has it to fill in
        self::assertFalse(self::getContainer()->get(GetRegistrationQuestions::class)->answersAt(self::EVENT)[Cup::PARTICIPANT_IVAN]->to($from)->isOpen());
        self::assertTrue(self::getContainer()->get(GetRegistrationQuestions::class)->answersAt(self::EVENT)[Cup::PARTICIPANT_DAN]->to($from)->isOpen());

        // Text, never a formula - the question neither
        self::assertSame([
            'question: =Where from?' => '=1+1',
        ], $this->exportedAnswers(Cup::PARTICIPANT_IVAN));
        self::assertSame(['question: =Where from?' => '(not known yet)'], $this->exportedAnswers(Cup::PARTICIPANT_DAN));
        self::assertSame(['question: =Where from?' => '(not answered yet)'], $this->exportedAnswers(Cup::PARTICIPANT_EVA));
    }

    public function testEveryKindReadsAsItWasMeantAndNamesNobodysAccount(): void
    {
        $size = $this->ask(Kind::OneOfList, new Draft(options: [new Option('S'), new Option('M')]), Preset::ShirtSize);
        $dinner = $this->ask(Kind::YesNo, new Draft('Dinner?'));
        $along = $this->ask(Kind::People, new Draft('Who comes along?', maxPeople: 2));
        $options = $this->database->fetchOne("SELECT options->1->>'id' FROM competition_registration_question WHERE id = ?", [$size]);
        $this->answer($size, Cup::PARTICIPANT_IVAN, null, json_encode([$options], JSON_THROW_ON_ERROR));
        $this->answer($dinner, Cup::PARTICIPANT_IVAN, 'no');
        $people = $this->answer($along, Cup::PARTICIPANT_IVAN, null);

        foreach (['Robin Hill', 'Kim Lake'] as $position => $name) {
            $this->database->insert('competition_registration_named_puzzler', ['id' => Uuid::uuid7()->toString(), 'answer_id' => $people, 'position' => $position, 'name' => $name, 'player_id' => $position === 0 ? PlayerFixture::PLAYER_WITH_FAVORITES : null]);
        }

        self::assertSame(['T-shirt size', 'Dinner?', 'Who comes along?'], array_column($this->questions(), 'label'));
        // Whom they named only they can change
        self::assertSame([$along], array_column(array_filter($this->questions(), static fn (array $question): bool => isset($question['theirs'])), 'id'));
        self::assertSame(['M', 'No', 'Robin Hill, Kim Lake'], array_column($this->answers(Cup::PARTICIPANT_IVAN), 'text'));
        // Whose account a name belongs to the organiser may not be allowed to know: the page does not carry it
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_FAVORITES, $this->state());

        // Put aside: what was answered stays, nobody is waited for
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PutRegistrationQuestionAside(self::EVENT, $dinner));
        self::assertTrue($this->questions()[1]['aside'] ?? null);
        self::assertSame('No', $this->answers(Cup::PARTICIPANT_IVAN)[$dinner]['text'] ?? null);
        self::assertArrayNotHasKey($dinner, $this->answers(Cup::PARTICIPANT_EVA));
        self::assertArrayHasKey($size, $this->answers(Cup::PARTICIPANT_EVA));
    }

    /** What "Put together" starts from: the row of whoever was picked, and only the name where the account may not be known */
    public function testWhomSomebodyWantsInTheirPairIsARowOfTheEventOrOnlyAName(): void
    {
        $pair = $this->ask(Kind::PairOrTeam, new Draft(asksTeamName: true, asksPeople: true, roundIds: [Cup::ROUND_PAIRS]));
        self::assertSame([Cup::ROUND_PAIRS], $this->questions()[0]['teamRounds'] ?? null);
        $answer = $this->answer($pair, Cup::PARTICIPANT_IVAN, 'Edge Pieces');
        $this->database->executeStatement('UPDATE competition_participant SET player_id = NULL WHERE competition_id = ? AND player_id = ?', [self::EVENT, PlayerFixture::PLAYER_WITH_FAVORITES]);
        $this->database->executeStatement('UPDATE competition_participant SET player_id = ? WHERE id = ?', [PlayerFixture::PLAYER_WITH_FAVORITES, Cup::PARTICIPANT_DAN]);
        $this->database->insert('competition_registration_named_puzzler', ['id' => Uuid::uuid7()->toString(), 'answer_id' => $answer, 'position' => 0, 'name' => 'Robin Hill', 'player_id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        $wants = fn (): mixed => $this->answers(Cup::PARTICIPANT_IVAN)[$pair]['wants'] ?? null;
        $onlyTheName = ['name' => 'Edge Pieces', 'people' => [['name' => 'Robin Hill']]];

        $said = ['picked' => $wants()];
        $version = $this->version();

        // Whose account it is stays unsaid
        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = ?', [PlayerFixture::PLAYER_WITH_FAVORITES]);
        $said['private'] = $wants();
        $this->database->executeStatement('UPDATE player SET is_private = false WHERE id = ?', [PlayerFixture::PLAYER_WITH_FAVORITES]);

        $this->database->executeStatement("UPDATE competition_participant SET deleted_at = '2026-10-10 10:00:00' WHERE id = ?", [Cup::PARTICIPANT_DAN]);
        $said['cancelled'] = $wants();
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = NULL WHERE id = ?', [Cup::PARTICIPANT_DAN]);

        // "This is not me": an open sheet hears of it
        $this->database->executeStatement('UPDATE competition_registration_named_puzzler SET player_id = NULL');
        $said['not me'] = $wants();

        self::assertSame([
            'picked' => ['name' => 'Edge Pieces', 'people' => [['name' => 'Robin Hill', 'id' => Cup::PARTICIPANT_DAN]]],
            'private' => $onlyTheName,
            'cancelled' => $onlyTheName,
            'not me' => $onlyTheName,
        ], $said);
        self::assertNotSame($version, $this->version());
    }

    /** As on "Your registration": whoever is in none of its rounds was not asked */
    public function testAQuestionForSomeRoundsIsAboutThePeopleInThem(): void
    {
        $this->event(['registration_by_round' => 'true']);
        $everybody = $this->ask(Kind::ShortText, new Draft('Where from?'));
        $pairs = $this->ask(Kind::ShortText, new Draft('Which table?', onlyChosenRounds: true, roundIds: [Cup::ROUND_PAIRS]));
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = ?', [Cup::PARTICIPANT_IVAN]);
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = ? AND round_id = ?', [Cup::PARTICIPANT_DAN, Cup::ROUND_PAIRS]);

        self::assertSame([$everybody, $pairs], array_keys($this->answers(Cup::PARTICIPANT_ANNA)));
        self::assertSame([$everybody], array_keys($this->answers(Cup::PARTICIPANT_DAN)));
        self::assertSame([], $this->answers(Cup::PARTICIPANT_IVAN), 'The questions come with the first round');
        self::assertSame(['question: Where from?' => '(not answered yet)', 'question: Which table?' => null], $this->exportedAnswers(Cup::PARTICIPANT_DAN));

        // "Your pair" would speak to the person: the organiser reads what they want
        $pair = $this->ask(Kind::PairOrTeam, new Draft(asksTeamName: true, asksPeople: true, roundIds: [Cup::ROUND_PAIRS]));
        $label = fn (): mixed => array_column($this->questions(), 'label', 'id')[$pair];
        self::assertSame('“Pairs”: wants to puzzle with', $label());
        $this->database->executeStatement('UPDATE competition_registration_question SET asks_people = false WHERE id = ?', [$pair]);
        self::assertSame('“Pairs”: pair or team', $label());
    }

    /** 60 days after the event the answers are deleted: then a missing one says nothing any more */
    public function testNobodyIsWaitedForOnceTheAnswersAreDeleted(): void
    {
        $from = $this->ask(Kind::ShortText, new Draft('Where from?'));
        $this->event(['date_from' => '2026-08-20']);
        self::assertSame([$from], array_keys($this->answers(Cup::PARTICIPANT_EVA)));
        $this->event(['date_from' => '2026-08-01']);
        self::assertSame([], $this->answers(Cup::PARTICIPANT_EVA));
    }

    /** Whoever orders shirts sees how many of each, how many are still missing, and who may not come at all apart from them */
    public function testTheCountsUnderAQuestion(): void
    {
        $size = $this->ask(Kind::OneOfList, new Draft('Size', isRequired: true, options: [new Option('S'), new Option('M'), new Option('L')]));
        $boxes = $this->ask(Kind::Number, new Draft('Boxes', maxNumber: 4));
        $dinner = $this->ask(Kind::YesNo, new Draft('Dinner?'));
        $aside = $this->ask(Kind::ShortText, new Draft('No longer asked'));
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PutRegistrationQuestionAside(self::EVENT, $aside));
        /** @var list<string> $options */
        $options = $this->database->fetchFirstColumn("SELECT one->>'id' FROM competition_registration_question, jsonb_array_elements(options::jsonb) one WHERE competition_registration_question.id = ?", [$size]);
        $this->database->executeStatement("UPDATE competition_registration_question SET options = jsonb_set(options::jsonb, '{2,aside}', 'true') WHERE id = ?", [$size]);
        $chosen = static fn (string $id): string => json_encode([$id], JSON_THROW_ON_ERROR);
        $people = $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ? AND deleted_at IS NULL', [self::EVENT]);
        self::assertIsInt($people);

        $this->answer($size, Cup::PARTICIPANT_IVAN, null, $chosen($options[1]));
        $this->answer($size, Cup::PARTICIPANT_DAN, null);
        $this->answer($size, Cup::PARTICIPANT_ANNA, null, $chosen($options[2]));
        $this->answer($size, Cup::PARTICIPANT_EVA, null, $chosen($options[0]));
        $this->answer($boxes, Cup::PARTICIPANT_IVAN, '7');
        $this->answer($boxes, Cup::PARTICIPANT_DAN, '2');
        $this->answer($dinner, Cup::PARTICIPANT_IVAN, 'no');
        $this->database->update('competition_participant', ['registration_status' => 'waitlisted'], ['id' => Cup::PARTICIPANT_ANNA]);
        $this->database->update('competition_participant', ['deleted_at' => '2026-10-01 10:00:00'], ['id' => Cup::PARTICIPANT_EVA]);

        $numbers = self::getContainer()->get(RegistrationAnswersForOrganisers::class)->numbersAt(self::EVENT);
        self::assertSame([$size, $boxes, $dinner], array_keys($numbers));
        $going = $numbers[$size]->going;
        self::assertSame([$people - 2, 1, 1, $people - 4], [$going->people, $going->answered, $going->notKnownYet, $going->notAnswered]);
        self::assertSame([$options[0] => 0, $options[1] => 1], $going->byOption, 'S that nobody wants is a line too, L that is no longer offered only with somebody');
        self::assertSame([1, [$options[0] => 0, $options[1] => 0, $options[2] => 1]], [$numbers[$size]->waiting->people, $numbers[$size]->waiting->byOption]);
        self::assertSame([2, 9, 1], [$numbers[$boxes]->going->answered, $numbers[$boxes]->going->sum, $numbers[$boxes]->going->aboveTheLimit]);
        self::assertSame([['yes' => 0, 'no' => 1], $people - 3], [$numbers[$dinner]->going->byOption, $numbers[$dinner]->going->notAnswered], 'No answer is not "No"');

        // Two months after the event nobody is waited for
        $this->event(['date_from' => '2026-08-01']);
        self::assertSame(0, self::getContainer()->get(RegistrationAnswersForOrganisers::class)->numbersAt(self::EVENT)[$dinner]->going->notAnswered);
    }

    /** Where people choose their rounds a question is about those in its round: a place, or only a wait for one */
    public function testTheCountsOfAQuestionForOneRound(): void
    {
        $this->event(['registration_by_round' => 'true']);
        $pairs = $this->ask(Kind::YesNo, new Draft('Bring a table?', onlyChosenRounds: true, roundIds: [Cup::ROUND_PAIRS]));
        $inIt = $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant_round place INNER JOIN competition_participant person ON person.id = place.participant_id WHERE place.round_id = ? AND person.deleted_at IS NULL', [Cup::ROUND_PAIRS]);
        self::assertIsInt($inIt);
        $numbers = self::getContainer()->get(RegistrationAnswersForOrganisers::class)->numbersAt(self::EVENT)[$pairs];
        self::assertSame([$inIt, 0], [$numbers->going->people, $numbers->waiting->people]);
    }

    /** The organisers put them together: nobody waits for whom they want any more */
    public function testWhoeverIsInAPairIsNotAskedForOneAnyMore(): void
    {
        $pair = $this->ask(Kind::PairOrTeam, new Draft(asksTeamName: true, asksPeople: true, roundIds: [Cup::ROUND_PAIRS]));
        $this->answer($pair, Cup::PARTICIPANT_IVAN, 'Edge Pieces');
        $team = Uuid::uuid7()->toString();
        $this->database->insert('competition_team', ['id' => $team, 'round_id' => Cup::ROUND_PAIRS, 'name' => 'Corners']);
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE round_id = ?', [Cup::ROUND_PAIRS]);

        foreach ([[Cup::PARTICIPANT_IVAN, $team], [Cup::PARTICIPANT_ANNA, $team], [Cup::PARTICIPANT_DAN, null]] as [$participant, $theirTeam]) {
            $this->database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $participant, 'round_id' => Cup::ROUND_PAIRS, 'team_id' => $theirTeam]);
        }

        $counts = self::getContainer()->get(RegistrationAnswersForOrganisers::class)->numbersAt(self::EVENT)[$pair]->going;
        self::assertSame([2, 0, $counts->people - 2], [$counts->inTeam, $counts->answered, $counts->notAnswered]);

        $cells = array_map(fn (string $participant): null|string => array_last($this->exportedAnswers($participant)), [Cup::PARTICIPANT_IVAN, Cup::PARTICIPANT_ANNA, Cup::PARTICIPANT_DAN]);
        self::assertSame(['(in a pair or team)', '(in a pair or team)', '(not answered yet)'], $cells);
    }

    public function testTheImportReadsNothingFromTheAnswers(): void
    {
        // Called like columns the import knows
        foreach (['Name', 'Player 1 name', 'Pairs team', 'Division'] as $label) {
            $this->answer($this->ask(Kind::ShortText, new Draft($label)), Cup::PARTICIPANT_IVAN, 'Lakeside');
        }

        $headers = $this->exported()[0];
        $mapping = ColumnMapping::detect(array_map(strval(...), $headers), []);
        self::assertSame([], array_values(array_filter(array_keys($mapping->fields), static fn (int $index): bool => str_starts_with((string) $headers[$index], 'question:'))));

        $file = $this->file();
        $this->database->executeStatement("UPDATE competition_registration_answer SET text = 'Riverside'");
        $result = self::getContainer()->get(CompetitionParticipantImporter::class)->import(self::EVENT, $file);
        unlink($file);

        self::assertCount(0, $result->warnings);
        self::assertCount(0, $result->errors);
        self::assertSame([0, 0, 0], [$result->added, $result->updated, $result->softDeleted]);
        self::assertSame(['Riverside'], $this->database->fetchFirstColumn('SELECT DISTINCT text FROM competition_registration_answer'));
    }

    private function ask(Kind $kind, Draft $draft, null|Preset $preset = null): string
    {
        $id = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddRegistrationQuestion(self::EVENT, $id, $kind, $draft, $preset));

        return $id->toString();
    }

    private function answer(string $questionId, string $participantId, null|string $text, string $optionIds = '[]'): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->insert('competition_registration_answer', ['id' => $id, 'question_id' => $questionId, 'participant_id' => $participantId, 'text' => $text, 'option_ids' => $optionIds, 'answered_at' => '2026-10-01 10:00:00']);

        return $id;
    }

    /**
     * @param array<string, null|string> $columns
     */
    private function event(array $columns): void
    {
        $this->database->update('competition', $columns, ['id' => self::EVENT]);
    }

    private function version(): string
    {
        return self::getContainer()->get(GetParticipantsSheetVersion::class)->ofCompetition(self::EVENT);
    }

    /** What the page and its state endpoint carry, without the moment and the token of the subscription */
    private function state(): string
    {
        $state = self::getContainer()->get(GetParticipantsSheetState::class)->forCompetition(self::EVENT, null)->jsonSerialize();
        unset($state['serverNow'], $state['mercure']);

        return json_encode($state, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<array{id: string, label: string, aside?: true, edit?: string, max?: int, notKnownYet?: true, theirs?: true, teamRounds?: list<string>}>
     */
    private function questions(): array
    {
        /** @var array{competition: array{questions?: list<array{id: string, label: string, aside?: true, edit?: string, max?: int, notKnownYet?: true, theirs?: true, teamRounds?: list<string>}>}} $state */
        $state = json_decode($this->state(), true, flags: JSON_THROW_ON_ERROR);

        return $state['competition']['questions'] ?? [];
    }

    /**
     * @return array<string, array{state: string, text?: string, wants?: array{name?: string, people: list<array{name: string, id?: string}>}}>
     */
    private function answers(string $participantId): array
    {
        /** @var array{people: list<array{id: string, answers: array<string, array{state: string, text?: string, wants?: array{name?: string, people: list<array{name: string, id?: string}>}}>}>} $state */
        $state = json_decode($this->state(), true, flags: JSON_THROW_ON_ERROR);

        return array_column($state['people'], 'answers', 'id')[$participantId];
    }

    private function file(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'test_export_');
        self::assertIsString($file);
        file_put_contents($file, self::getContainer()->get(CompetitionParticipantExporter::class)->export(self::EVENT));

        return $file;
    }

    /**
     * @return non-empty-list<list<null|string>>
     */
    private function exported(): array
    {
        $file = $this->file();
        /** @var non-empty-list<list<null|string>> $rows */
        $rows = IOFactory::load($file)->getActiveSheet()->toArray();
        unlink($file);

        return $rows;
    }

    /**
     * @return array<string, null|string> the columns after every other one
     */
    private function exportedAnswers(string $participantId): array
    {
        $rows = $this->exported();
        $row = array_find($rows, static fn (array $row): bool => in_array($participantId, $row, true));
        self::assertNotNull($row);
        $first = array_find_key($rows[0], static fn (null|string $header): bool => str_starts_with((string) $header, 'question:'));
        self::assertNotNull($first);

        return array_combine(array_map(strval(...), array_slice($rows[0], $first)), array_slice($row, $first));
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\ParticipantsSheet;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\PutRegistrationQuestionAside;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture as Cup;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft as Draft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind as Kind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOptionDraft as Option;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The organiser corrects in the participants sheet what somebody answered to one of their own questions
 * (docs/features/competitions-management/registration.md "Own questions"): the sheet's change `answer`.
 */
final class CorrectRegistrationAnswersTest extends KernelTestCase
{
    use SheetChangeSets;

    private const string EVENT = Cup::COMPETITION_RESULTS_CUP;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->event(['registration_managed' => 'true', 'date_from' => '2026-10-14', 'date_to' => null]);
    }

    public function testEveryKindIsWrittenAsThePersonWouldWriteIt(): void
    {
        $from = $this->ask(Kind::ShortText, new Draft('Where from?', isRequired: true));
        $diet = $this->ask(Kind::LongText, new Draft('Diet'));
        $guests = $this->ask(Kind::Number, new Draft('Guests', mayStayOpen: false));
        $dinner = $this->ask(Kind::YesNo, new Draft('Dinner?'));
        $size = $this->ask(Kind::OneOfList, new Draft('Size', isRequired: true, options: [new Option('S'), new Option('M')]));
        $days = $this->ask(Kind::SeveralOfList, new Draft('Days', options: [new Option('Friday'), new Option('Saturday'), new Option('Sunday')]));
        [, $m] = $this->options($size);
        [$friday, , $sunday] = $this->options($days);

        $applied = $this->applySheetChanges([
            self::sheetGroup(self::answer($from, null, '=  Lake   side ')),
            self::sheetGroup(self::answer($diet, null, "=No nuts\r\nno fish")),
            self::sheetGroup(self::answer($guests, null, '=02')),
            self::sheetGroup(self::answer($dinner, null, '=no')),
            self::sheetGroup(self::answer($size, null, '=' . $m)),
            self::sheetGroup(self::answer($days, null, '=' . $sunday . ',' . $friday)),
        ]);

        self::assertSame(array_fill(0, 6, 'applied'), self::groupStatuses($applied));
        self::assertSame('=Lake side', $applied->groups[0]->changes[0]->current);
        self::assertSame(['Lake side', "No nuts\nno fish", '2', 'No', 'M', 'Friday, Sunday'], array_column($this->answers(), 'text'));
        // What the page needs to correct them: said only where the words do not say it
        self::assertSame([null, null, null, '=no', '=' . $m, '=' . $friday . ',' . $sunday], array_map(static fn (array $answer): null|string => $answer['value'] ?? null, array_values($this->answers())));

        // "Not known yet" is set and taken away; an organiser may leave open what the person has to answer
        $again = $this->applySheetChanges([
            self::sheetGroup(self::answer($from, '=Lake side', null)),
            self::sheetGroup(self::answer($size, '=' . $m, '?')),
            self::sheetGroup(self::answer($guests, '=2', '?')),
        ]);
        self::assertSame(['applied', 'applied', 'refused'], self::groupStatuses($again));
        self::assertSame(['refused:question_changed'], self::changeStatuses($again, 2));
        self::assertSame(['not_answered', 'not_known_yet'], [$this->answers()[$from]['state'], $this->answers()[$size]['state']]);
        self::assertSame(['applied'], self::groupStatuses($this->applySheetChanges([self::sheetGroup(self::answer($size, '?', null))])));
        self::assertSame('not_answered', $this->answers()[$size]['state']);
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM competition_registration_change'), 'What an organiser corrects is news to nobody ("Changed since you last looked")');
    }

    public function testSomebodyElsesChangeMeanwhileIsAConflict(): void
    {
        $from = $this->ask(Kind::ShortText, new Draft('Where from?'));
        $this->applySheetChanges([self::sheetGroup(self::answer($from, null, '=Lakeside'))]);

        $applied = $this->applySheetChanges([
            self::sheetGroup(self::answer($from, null, '=Riverside')),
            self::sheetGroup(self::answer($from, null, '=Lakeside')),
            // The rest of a group goes with its conflict
            self::sheetGroup(self::answer($from, '?', null), self::fieldChange(Cup::PARTICIPANT_IVAN, 'note', null, 'Late')),
        ]);

        self::assertSame(['conflict', 'unchanged', 'conflict'], self::groupStatuses($applied));
        self::assertSame(['conflict:changed_meanwhile'], self::changeStatuses($applied));
        self::assertSame('=Lakeside', $applied->groups[0]->changes[0]->current);
        self::assertSame('Lakeside', $this->answers()[$from]['text'] ?? null);
        self::assertNull(self::participantRow($this->database, Cup::PARTICIPANT_IVAN)['organizer_note']);

        // Taken back: what was there before
        self::assertSame(['applied'], self::groupStatuses($this->applySheetChanges([self::sheetGroup(self::answer($from, '=Lakeside', null))])));
        self::assertSame('not_answered', $this->answers()[$from]['state']);
    }

    public function testWhatTheQuestionDoesNotTakeIsRefused(): void
    {
        $from = $this->ask(Kind::ShortText, new Draft('Where from?'));
        $guests = $this->ask(Kind::Number, new Draft('Guests'));
        $size = $this->ask(Kind::OneOfList, new Draft('Size', options: [new Option('S'), new Option('M'), new Option('L')]));
        $along = $this->ask(Kind::People, new Draft('Who comes along?', maxPeople: 2));
        [$s, $m, $l] = $this->options($size);
        $this->database->executeStatement("UPDATE competition_registration_question SET options = jsonb_set(options::jsonb, '{2,aside}', 'true') WHERE id = ?", [$size]);

        $applied = $this->applySheetChanges([
            self::sheetGroup(self::answer($from, null, '=' . str_repeat('x', 151))),
            self::sheetGroup(self::answer($guests, null, '=two')),
            self::sheetGroup(self::answer($size, null, '=' . $l)),
            self::sheetGroup(self::answer($size, null, '=' . $s . ',' . $m)),
            self::sheetGroup(self::answer($size, null, 'S')),
            self::sheetGroup(self::answer($along, null, '=Robin')),
            self::sheetGroup(self::answer(Uuid::uuid7()->toString(), null, '=x')),
        ]);

        self::assertSame(
            ['answer_text_too_long', 'answer_number_invalid', 'answer_choose_again', 'answer_choose_again', 'answer_text_invalid', 'question_not_asked', 'question_not_found'],
            array_map(static fn ($group): null|string => $group->changes[0]->reason, $applied->groups),
        );
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM competition_registration_answer'));
    }

    public function testOnlyWhoeverIsAskedHasAnAnswer(): void
    {
        $this->event(['registration_by_round' => 'true']);
        $pairs = $this->ask(Kind::ShortText, new Draft('Which table?', onlyChosenRounds: true, roundIds: [Cup::ROUND_PAIRS]));
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = ?', [Cup::PARTICIPANT_EVA]);
        $eva = static fn (null|string $from, null|string $to): array => self::answer($pairs, $from, $to, Cup::PARTICIPANT_EVA);

        $applied = $this->applySheetChanges([
            self::sheetGroup($eva(null, '=Window')),
            // Put into the round by the same change set: asked from then on
            self::sheetGroup(self::placeChange(Cup::PARTICIPANT_EVA, Cup::ROUND_PAIRS, 'out', 'in'), $eva(null, '=Window')),
        ]);
        self::assertSame(['refused:question_not_asked'], self::changeStatuses($applied));
        self::assertSame(['applied', 'applied'], self::changeStatuses($applied, 1));
        self::assertSame('Window', $this->answers(Cup::PARTICIPANT_EVA)[$pairs]['text'] ?? null);

        // Put aside: the answers are only read
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PutRegistrationQuestionAside(self::EVENT, $pairs));
        $aside = $this->applySheetChanges([
            self::sheetGroup($eva('=Window', '=Door')),
        ]);
        self::assertSame(['refused:question_not_asked'], self::changeStatuses($aside));

        // Removed from the event, or the answers no longer kept
        $this->database->executeStatement("UPDATE competition_participant SET deleted_at = '2026-10-01' WHERE id = ?", [Cup::PARTICIPANT_EVA]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame(['refused:participant_removed'], self::changeStatuses($this->applySheetChanges([self::sheetGroup($eva('=Door', null))])));
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = NULL WHERE id = ?', [Cup::PARTICIPANT_EVA]);
        $this->event(['date_from' => '2026-07-01']);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame(['refused:question_not_asked'], self::changeStatuses($this->applySheetChanges([self::sheetGroup($eva('=Door', null))])));
    }

    /** The answer goes at once when the registration is cancelled: 90 days of receipts must not know it */
    public function testNoReceiptKeepsAnAnswer(): void
    {
        $from = $this->ask(Kind::ShortText, new Draft('Where from?'));
        $changesetId = Uuid::uuid7()->toString();
        $groups = [
            self::sheetGroup(self::answer($from, null, '=Lakeside')),
            self::sheetGroup(self::answer($from, '=Hillside', '=Riverside')),
        ];
        self::assertSame(['applied', 'conflict'], self::groupStatuses($this->applySheetChanges($groups, changesetId: $changesetId)));

        $receipt = json_encode($this->database->fetchAssociative('SELECT outcomes, changes FROM participant_sheet_change_receipt WHERE id = :id', ['id' => $changesetId]), JSON_THROW_ON_ERROR);
        self::assertStringContainsString($from, $receipt);
        self::assertStringNotContainsString('side', $receipt);

        $again = $this->applySheetChanges($groups, changesetId: $changesetId);
        self::assertTrue($again->replayed);
        self::assertNull($again->groups[0]->changes[0]->current);
        self::assertSame('Lakeside', $this->answers()[$from]['text'] ?? null);
    }

    public function testADryRunWritesNothingAndManyPeopleReadAsMuchAsOne(): void
    {
        $from = $this->ask(Kind::ShortText, new Draft('Where from?'));
        self::assertSame(['applied'], self::groupStatuses($this->applySheetChanges([self::sheetGroup(self::answer($from, null, '=Lakeside'))], dryRun: true)));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM competition_registration_answer'));

        /** @var list<string> $people */
        $people = $this->database->fetchFirstColumn('SELECT id FROM competition_participant WHERE competition_id = ? AND deleted_at IS NULL ORDER BY id LIMIT 9', [self::EVENT]);
        self::assertCount(9, $people);
        self::assertSame($this->reads($from, array_slice($people, 0, 1)), $this->reads($from, array_slice($people, 1)));
        self::assertSame(9, $this->database->fetchOne('SELECT COUNT(*) FROM competition_registration_answer'));
    }

    /**
     * @param list<string> $people
     */
    private function reads(string $questionId, array $people): int
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        /** @var DebugDataHolder $debugData */
        $debugData = self::getContainer()->get('doctrine.debug_data_holder');
        $debugData->reset();
        $applied = $this->applySheetChanges(array_map(static fn (string $id): array => self::sheetGroup(self::answer($questionId, null, '=Lakeside', $id)), $people));
        self::assertSame(['applied'], array_values(array_unique(self::groupStatuses($applied))));
        $reads = 0;

        foreach ($debugData->getData() as $queries) {
            foreach (is_array($queries) ? $queries : [] as $query) {
                $reads += is_array($query) && is_string($query['sql'] ?? null) && preg_match('/^\s*(SELECT|WITH)\b/i', $query['sql']) === 1 ? 1 : 0;
            }
        }

        return $reads;
    }

    /**
     * @return array<string, mixed>
     */
    private static function answer(string $questionId, null|string $from, null|string $to, string $participantId = Cup::PARTICIPANT_IVAN): array
    {
        return ['op' => 'answer', 'participant' => $participantId, 'question' => $questionId, 'from' => $from, 'to' => $to];
    }

    private function ask(Kind $kind, Draft $draft): string
    {
        $id = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddRegistrationQuestion(self::EVENT, $id, $kind, $draft));

        return $id->toString();
    }

    /**
     * @return list<string>
     */
    private function options(string $questionId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn("SELECT option->>'id' FROM competition_registration_question, jsonb_array_elements(options::jsonb) WITH ORDINALITY AS list(option, number) WHERE id = ? ORDER BY number", [$questionId]);

        return $ids;
    }

    /**
     * @param array<string, null|string> $columns
     */
    private function event(array $columns): void
    {
        $this->database->update('competition', $columns, ['id' => self::EVENT]);
    }

    /**
     * @return array<string, array{state: string, text?: string, value?: string}>
     */
    private function answers(string $participantId = Cup::PARTICIPANT_IVAN): array
    {
        $state = self::getContainer()->get(GetParticipantsSheetState::class)->forCompetition(self::EVENT, null)->jsonSerialize();
        /** @var array{people: list<array{id: string, answers: array<string, array{state: string, text?: string, value?: string}>}>} $state */
        $state = json_decode(json_encode($state, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return array_column($state['people'], 'answers', 'id')[$participantId];
    }
}

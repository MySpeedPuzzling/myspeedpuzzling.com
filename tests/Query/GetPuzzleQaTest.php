<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Results\PuzzleQa\PuzzleQaEntryView;
use SpeedPuzzling\Web\Results\PuzzleQa\PuzzleQaGuestEntry;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The Q&A read model (docs/features/home-feed/phase-5-puzzle-qa.md "What a viewer sees", "As built: the guest view") for
 * every kind of viewer, through the session like a request (HiddenPlayers and PrivateProfileAccess read the signed-in
 * viewer, never the id argument): the counts equal the list, the lists' order, rule 2 (deleted gone), rule 3 (an author
 * the viewer blocks left out), rule 4 (an answer whose author the ASKER blocks shown to its author only), a private
 * author not revealed masked with no id, name or code, the guest's anonymous view, a closed puzzle empty.
 *
 * PUZZLE_1000_02 (solved by PLAYER_REGULAR, PLAYER_PRIVATE, PLAYER_WITH_STRIPE; fixtures: PLAYER_REGULAR blocks
 * PLAYER_PRIVATE, PLAYER_PRIVATE lets PLAYER_WITH_FAVORITES see her), seeded here - PLAYER_ADMIN blocks
 * PLAYER_WITH_FAVORITES:
 * - TIP_PUBLIC    by PLAYER_WITH_STRIPE, 2 Helpful marks
 * - TIP_PRIVATE   by PLAYER_PRIVATE, the newest tip
 * - TIP_REGULAR   by PLAYER_REGULAR, older
 * - TIP_CS        by PLAYER_ADMIN in Czech, 3 Helpful marks
 * - TIP_DELETED   by PLAYER_WITH_FAVORITES, deleted by its author
 * - Q_ANSWERED    by PLAYER_ADMIN, with A_PUBLIC (PLAYER_WITH_STRIPE, 5 minutes ago) and A_SHADOWED (PLAYER_WITH_FAVORITES)
 * - Q_UNANSWERED  by PLAYER_WITH_STRIPE, 10 minutes ago
 * - Q_PRIVATE     by PLAYER_PRIVATE, with A_TO_PRIVATE (PLAYER_WITH_STRIPE, 90 minutes ago)
 * - Q_OLD         by PLAYER_WITH_FAVORITES, unanswered, 40 days old (the list keeps it, the section does not)
 */
final class GetPuzzleQaTest extends KernelTestCase
{
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_02;

    private GetPuzzleQa $query;
    private Connection $database;

    /** @var array<string, string> name => entry id */
    private array $ids = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(GetPuzzleQa::class);
        $this->database = self::getContainer()->get(Connection::class);

        $this->database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_ADMIN, 'blocked' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );

        $this->ids['TIP_PUBLIC'] = $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'Public tip', 300);
        $this->ids['TIP_PRIVATE'] = $this->seed('tip', PlayerFixture::PLAYER_PRIVATE, 'Private tip', 20);
        $this->ids['TIP_REGULAR'] = $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'Regular tip', 400);
        $this->ids['TIP_CS'] = $this->seed('tip', PlayerFixture::PLAYER_ADMIN, 'Česká rada', 100, language: 'cs');
        $this->ids['TIP_DELETED'] = $this->seed('tip', PlayerFixture::PLAYER_WITH_FAVORITES, 'Deleted tip', 30, deleted: true);
        $this->ids['Q_ANSWERED'] = $this->seed('question', PlayerFixture::PLAYER_ADMIN, 'Answered question?', 60);
        $this->ids['A_PUBLIC'] = $this->seed('answer', PlayerFixture::PLAYER_WITH_STRIPE, 'Public answer', 5, questionId: $this->ids['Q_ANSWERED']);
        $this->ids['A_SHADOWED'] = $this->seed('answer', PlayerFixture::PLAYER_WITH_FAVORITES, 'Shadowed answer', 3, questionId: $this->ids['Q_ANSWERED']);
        $this->ids['Q_UNANSWERED'] = $this->seed('question', PlayerFixture::PLAYER_WITH_STRIPE, 'Unanswered question?', 10);
        $this->ids['Q_PRIVATE'] = $this->seed('question', PlayerFixture::PLAYER_PRIVATE, 'Private question?', 120);
        $this->ids['A_TO_PRIVATE'] = $this->seed('answer', PlayerFixture::PLAYER_WITH_STRIPE, 'Answer to the private question', 90, questionId: $this->ids['Q_PRIVATE']);
        $this->ids['Q_OLD'] = $this->seed('question', PlayerFixture::PLAYER_WITH_FAVORITES, 'Old question?', 40 * 24 * 60);

        $this->helpful('TIP_PUBLIC', PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN);
        $this->helpful('TIP_CS', PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);
    }

    /**
     * viewer => [tips in order, questions in order (the list), the section's questions, answers counted on Q_ANSWERED]
     *
     * @return iterable<string, array{string, list<string>, list<string>, list<string>, int}>
     */
    public static function provideViewers(): iterable
    {
        // A stranger: the private player masked, nothing hidden; language first, then Helpful, then newest
        yield 'stranger' => [
            PlayerFixture::PLAYER_WITH_STRIPE,
            ['TIP_PUBLIC', 'TIP_PRIVATE', 'TIP_REGULAR', 'TIP_CS'],
            // Their own unanswered question first, then the newest activity
            ['Q_UNANSWERED', 'Q_ANSWERED', 'Q_PRIVATE', 'Q_OLD'],
            ['Q_UNANSWERED', 'Q_ANSWERED', 'Q_PRIVATE'],
            1,
        ];

        // Blocks PLAYER_PRIVATE: her tip and her question are left out (rule 3); their own tip first
        yield 'blocker' => [
            PlayerFixture::PLAYER_REGULAR,
            ['TIP_REGULAR', 'TIP_PUBLIC', 'TIP_CS'],
            ['Q_ANSWERED', 'Q_UNANSWERED', 'Q_OLD'],
            ['Q_ANSWERED', 'Q_UNANSWERED'],
            1,
        ];

        // The asker, who blocks the shadowed answer's author: the answer is not counted for them (rule 4); their own
        // tip first even in another language
        yield 'asker' => [
            PlayerFixture::PLAYER_ADMIN,
            ['TIP_CS', 'TIP_PUBLIC', 'TIP_PRIVATE', 'TIP_REGULAR'],
            ['Q_ANSWERED', 'Q_UNANSWERED', 'Q_PRIVATE'],
            ['Q_ANSWERED', 'Q_UNANSWERED', 'Q_PRIVATE'],
            1,
        ];

        // The shadowed author sees their own answer counted, and their own old question in the section (theirs, unanswered)
        yield 'shadowed author' => [
            PlayerFixture::PLAYER_WITH_FAVORITES,
            ['TIP_PUBLIC', 'TIP_PRIVATE', 'TIP_REGULAR', 'TIP_CS'],
            ['Q_OLD', 'Q_ANSWERED', 'Q_UNANSWERED', 'Q_PRIVATE'],
            ['Q_OLD', 'Q_ANSWERED', 'Q_UNANSWERED'],
            2,
        ];
    }

    /**
     * @param list<string> $tips
     * @param list<string> $questions
     * @param list<string> $sectionQuestions
     */
    #[DataProvider('provideViewers')]
    public function testEveryViewerGetsTheirListsTheirCountsAndTheSameRulesInTheSection(string $viewerId, array $tips, array $questions, array $sectionQuestions, int $answersCounted): void
    {
        TestingViewer::signIn(self::getContainer(), $viewerId);

        $tipList = $this->query->list(self::PUZZLE, PuzzleQaKind::Tip, $viewerId, 'en', 0);
        $questionList = $this->query->list(self::PUZZLE, PuzzleQaKind::Question, $viewerId, 'en', 0);
        self::assertSame($tips, $this->names($tipList));
        self::assertSame($questions, $this->names($questionList));

        $section = $this->query->sectionOf(self::PUZZLE, $viewerId, 'en');
        // The counts are counts of what the list shows
        self::assertSame(count($tipList), $section->tipsCount);
        self::assertSame(count($questionList), $section->questionsCount);
        // The section's top 3 in the list's order; unanswered questions older than 30 days only for their asker
        self::assertSame(array_slice($tips, 0, 3), $this->names($section->tips));
        self::assertSame($sectionQuestions, $this->names($section->questions));

        $answered = $this->entry($questionList, 'Q_ANSWERED');
        self::assertSame($answersCounted, $answered->answerCount);

        // Own tip, Helpful counts and the viewer's own marks
        self::assertSame(in_array($viewerId, [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN], true), $section->ownTipId !== null);
        self::assertSame(2, $this->entry($tipList, 'TIP_PUBLIC')->helpfulCount);
        self::assertSame(in_array($viewerId, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN], true), $this->entry($tipList, 'TIP_PUBLIC')->markedByViewer);
    }

    public function testAPrivateAuthorIsMaskedWithNothingThatIdentifiesHerAndRevealedToTheAllowList(): void
    {
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_WITH_STRIPE);
        $tips = $this->query->list(self::PUZZLE, PuzzleQaKind::Tip, PlayerFixture::PLAYER_WITH_STRIPE, 'en', 0);
        $questions = $this->query->list(self::PUZZLE, PuzzleQaKind::Question, PlayerFixture::PLAYER_WITH_STRIPE, 'en', 0);

        foreach ([$this->entry($tips, 'TIP_PRIVATE'), $this->entry($questions, 'Q_PRIVATE')] as $masked) {
            self::assertTrue($masked->isMasked);
            self::assertNull($masked->authorId);
            self::assertNull($masked->authorName);
            self::assertNull($masked->authorCode);
            self::assertNull($masked->authorAvatar);
            self::assertNull($masked->authorCountry);
        }
        $this->assertNothingIdentifiesThePrivatePlayer([$tips, $questions, $this->query->sectionOf(self::PUZZLE, PlayerFixture::PLAYER_WITH_STRIPE, 'en')]);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $this->entry($tips, 'TIP_PUBLIC')->authorId);

        // PLAYER_WITH_FAVORITES is on her allow list
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_WITH_FAVORITES);
        $tip = $this->entry($this->query->list(self::PUZZLE, PuzzleQaKind::Tip, PlayerFixture::PLAYER_WITH_FAVORITES, 'en', 0), 'TIP_PRIVATE');
        self::assertFalse($tip->isMasked);
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $tip->authorId);

        // She sees herself
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_PRIVATE);
        $own = $this->entry($this->query->list(self::PUZZLE, PuzzleQaKind::Tip, PlayerFixture::PLAYER_PRIVATE, 'en', 0), 'TIP_PRIVATE');
        self::assertTrue($own->isOwn);
        self::assertFalse($own->isMasked);
    }

    public function testTheQuestionPageAppliesTheShadowRuleForTheAskerAndAThirdViewer(): void
    {
        $answersFor = function (string $viewerId): array {
            TestingViewer::signIn(self::getContainer(), $viewerId);
            $page = $this->query->question($this->ids['Q_ANSWERED'], $viewerId);
            self::assertNotNull($page);

            return $this->names($page->answers);
        };

        // The asker blocks the shadowed author; a third viewer does not, yet the answer is shown to its author only
        self::assertSame(['A_PUBLIC'], $answersFor(PlayerFixture::PLAYER_ADMIN));
        self::assertSame(['A_PUBLIC'], $answersFor(PlayerFixture::PLAYER_REGULAR));
        self::assertContains('A_SHADOWED', $answersFor(PlayerFixture::PLAYER_WITH_FAVORITES));

        // An answer, a tip or an unknown id is no question
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        self::assertNull($this->query->question($this->ids['A_PUBLIC'], PlayerFixture::PLAYER_REGULAR));
        self::assertNull($this->query->question($this->ids['TIP_PUBLIC'], PlayerFixture::PLAYER_REGULAR));
        self::assertNull($this->query->question(Uuid::uuid7()->toString(), PlayerFixture::PLAYER_REGULAR));

        // "Solved it" on an answer by a solver
        $page = $this->query->question($this->ids['Q_ANSWERED'], PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($page);
        self::assertTrue($this->entry($page->answers, 'A_PUBLIC')->solvedIt);
    }

    public function testAGuestReadsOnlyPublicTipsAndAnsweredQuestionsWithoutAnyAuthor(): void
    {
        TestingViewer::signOut(self::getContainer());

        $tips = $this->query->guestList(self::PUZZLE, PuzzleQaKind::Tip, 'en', 0);
        $questions = $this->query->guestList(self::PUZZLE, PuzzleQaKind::Question, 'en', 0);
        // The private player's tip and question are left out (never masked), the deleted tip, the unanswered questions;
        // her question's public answer does not make it a guest's
        self::assertSame(['TIP_PUBLIC', 'TIP_REGULAR', 'TIP_CS'], $this->names($tips));
        self::assertSame(['Q_ANSWERED'], $this->names($questions));
        // Only the public answer is counted - the shadowed one is nobody's for a guest
        self::assertSame(1, $this->guestEntry($questions, 'Q_ANSWERED')->answerCount);

        $section = $this->query->sectionOf(self::PUZZLE, null, 'en');
        self::assertTrue($section->isGuest);
        self::assertSame(3, $section->tipsCount);
        self::assertSame(1, $section->questionsCount);
        self::assertSame(['TIP_PUBLIC', 'TIP_REGULAR', 'TIP_CS'], $this->names($section->guestTips));
        self::assertSame([], $section->tips, 'a guest gets no signed-in entry views');

        $page = $this->query->guestQuestion($this->ids['Q_ANSWERED']);
        self::assertNotNull($page);
        self::assertSame(['A_PUBLIC'], $this->names($page->answers));
        self::assertNull($this->query->guestQuestion($this->ids['Q_UNANSWERED']), 'an unanswered question is no guest page');
        self::assertNull($this->query->guestQuestion($this->ids['Q_PRIVATE']), 'nor a private player\'s');

        // Nothing in the guest's view names or identifies anybody
        $dump = print_r([$tips, $questions, $section, $page], true);
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES] as $playerId) {
            self::assertStringNotContainsString($playerId, $dump);
        }
        self::assertStringNotContainsString('Private tip', $dump);
    }

    public function testTheQaPageChecksAnswerOpenAndSolvedInTheSectionsStatement(): void
    {
        // A solver and a player who did not solve it
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_REGULAR);
        $solver = $this->query->sectionOf(self::PUZZLE, PlayerFixture::PLAYER_REGULAR, 'en', withPageChecks: true);
        self::assertTrue($solver->puzzleOpen);
        self::assertTrue($solver->viewerSolved);
        // Asked for nothing: the puzzle page's section answers neither
        self::assertNull($this->query->sectionOf(self::PUZZLE, PlayerFixture::PLAYER_REGULAR, 'en')->viewerSolved);

        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertFalse($this->query->sectionOf(self::PUZZLE, PlayerFixture::PLAYER_WITH_FAVORITES, 'en', withPageChecks: true)->viewerSolved);

        TestingViewer::signOut(self::getContainer());
        $guest = $this->query->sectionOf(self::PUZZLE, null, 'en', withPageChecks: true);
        self::assertTrue($guest->puzzleOpen);
        self::assertNull($guest->viewerSolved);

        // An unknown puzzle is closed
        self::assertFalse($this->query->sectionOf(Uuid::uuid7()->toString(), null, 'en', withPageChecks: true)->puzzleOpen);
    }

    public function testASecretPuzzleShowsNothingToAnybodyAndIsClosed(): void
    {
        // Secret: hide_until ahead and a round that hides it everywhere (the gate test's shape)
        $this->database->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '5 days' WHERE id = :id", ['id' => self::PUZZLE]);
        $this->database->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, unboxed, hide_until_round_starts, reveal_mode, hides_everywhere) VALUES (:id, :round, :puzzle, false, true, 'manual', true)",
            ['id' => Uuid::uuid7()->toString(), 'round' => CompetitionRoundFixture::ROUND_CZECH_FINAL, 'puzzle' => self::PUZZLE],
        );

        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_WITH_STRIPE);
        $section = $this->query->sectionOf(self::PUZZLE, PlayerFixture::PLAYER_WITH_STRIPE, 'en', withPageChecks: true);
        self::assertFalse($section->puzzleOpen);
        self::assertSame([0, 0, [], []], [$section->tipsCount, $section->questionsCount, $section->tips, $section->questions]);
        self::assertSame([], $this->query->list(self::PUZZLE, PuzzleQaKind::Tip, PlayerFixture::PLAYER_WITH_STRIPE, 'en', 0));
        self::assertNull($this->query->question($this->ids['Q_ANSWERED'], PlayerFixture::PLAYER_WITH_STRIPE));

        TestingViewer::signOut(self::getContainer());
        $guest = $this->query->sectionOf(self::PUZZLE, null, 'en', withPageChecks: true);
        self::assertFalse($guest->puzzleOpen);
        self::assertSame(0, $guest->tipsCount);
        self::assertSame([], $this->query->guestList(self::PUZZLE, PuzzleQaKind::Tip, 'en', 0));
        self::assertNull($this->query->guestQuestion($this->ids['Q_ANSWERED']));
    }

    /**
     * @param list<PuzzleQaEntryView>|list<PuzzleQaGuestEntry> $entries
     * @return list<string>
     */
    private function names(array $entries): array
    {
        $names = array_flip($this->ids);

        return array_map(static fn (PuzzleQaEntryView|PuzzleQaGuestEntry $entry): string => $names[$entry->id] ?? $entry->id, $entries);
    }

    /**
     * @param list<PuzzleQaEntryView> $entries
     */
    private function entry(array $entries, string $name): PuzzleQaEntryView
    {
        foreach ($entries as $entry) {
            if ($entry->id === $this->ids[$name]) {
                return $entry;
            }
        }

        self::fail("{$name} is not in the list");
    }

    /**
     * @param list<PuzzleQaGuestEntry> $entries
     */
    private function guestEntry(array $entries, string $name): PuzzleQaGuestEntry
    {
        foreach ($entries as $entry) {
            if ($entry->id === $this->ids[$name]) {
                return $entry;
            }
        }

        self::fail("{$name} is not in the list");
    }

    private function assertNothingIdentifiesThePrivatePlayer(mixed $views): void
    {
        $code = $this->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        self::assertIsString($code);
        $dump = print_r($views, true);

        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $dump);
        self::assertStringNotContainsStringIgnoringCase('#' . $code, $dump);
        self::assertStringNotContainsString("[authorCode] => {$code}", $dump);
        self::assertStringNotContainsString('Jane Smith', $dump);
    }

    private function helpful(string $name, string ...$playerIds): void
    {
        foreach ($playerIds as $playerId) {
            $this->database->executeStatement(
                'INSERT INTO puzzle_qa_helpful (entry_id, player_id, created_at) VALUES (:entry, :player, ' . TestClock::SQL_NOW . ')',
                ['entry' => $this->ids[$name], 'player' => $playerId],
            );
        }
    }

    private function seed(string $kind, string $playerId, string $text, int $minutesAgo, null|string $questionId = null, string $language = 'en', bool $deleted = false): string
    {
        return self::asText($this->database->fetchOne(
            'INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at, routed_at, deleted_at, deleted_by) VALUES (gen_uuid_v7(), :kind, :puzzle, :player, :question, :language, :text, '
            . TestClock::SQL_NOW . ' - make_interval(mins => CAST(:minutes AS INT)), '
            . "CASE WHEN :kind = 'question' THEN " . TestClock::SQL_NOW . ' END, '
            . 'CASE WHEN CAST(:deleted AS BOOLEAN) THEN ' . TestClock::SQL_NOW . " END, CASE WHEN CAST(:deleted AS BOOLEAN) THEN 'author' END) RETURNING id::text",
            ['kind' => $kind, 'puzzle' => self::PUZZLE, 'player' => $playerId, 'question' => $questionId, 'language' => $language, 'text' => $text, 'minutes' => $minutesAgo, 'deleted' => $deleted ? 'true' : 'false'],
        ));
    }

    private static function asText(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}

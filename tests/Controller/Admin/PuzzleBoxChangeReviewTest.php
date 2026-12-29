<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\DeclinePuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Message\DeletePuzzleBox;
use SpeedPuzzling\Web\Message\EditPuzzleBox;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Message\SplitPuzzleBox;
use SpeedPuzzling\Web\Message\SubmitPuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Message\WithdrawPuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetPuzzleBoxChanges;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\ScriptHarnessProcess;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A suggested change of a box at the moderators' (docs/features/multi-box/README.md "part 8"): the list, the form with the
 * suggestion in it, the answers, and what the player hears. The box is A and B unless a test says otherwise.
 */
final class PuzzleBoxChangeReviewTest extends WebTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const string D = PuzzleFixture::PUZZLE_500_04;

    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string MODERATOR = PlayerFixture::PLAYER_WITH_FAVORITES;

    private KernelBrowser $browser;
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus->dispatch(new GrantModeratorRole(self::MODERATOR));
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
        $this->database->executeStatement('DELETE FROM notification WHERE player_id = :player', ['player' => self::PLAYER]);
    }

    public function testTheListHasTheChangesAboveTheCards(): void
    {
        $this->messageBus->dispatch(new SuggestPuzzleBox(self::PLAYER, [self::C, self::D]));
        $id = $this->suggest($this->box(), name: 'Happy Days 6');

        $page = $this->asModerator('/admin/puzzle-boxes');

        $rows = $page->filter('.list-group-item');
        self::assertCount(2, $rows);
        self::assertSame($this->url($id), $rows->eq(0)->attr('href'));
        self::assertStringContainsString('Happy Days', $rows->eq(0)->text());
        self::assertStringContainsString('Change of a box • Suggested by ' . PlayerFixture::PLAYER_REGULAR_NAME, $rows->eq(0)->text());

        // While a puzzle of it is secret it is neither listed nor counted nor opened
        $this->hide(self::A);
        self::assertCount(0, $this->asModerator('/admin/puzzle-boxes')->filter('[data-testid="box-change"]'));
        self::assertSame(0, self::getContainer()->get(GetPuzzleBoxChanges::class)->countPending());
        $this->asModerator($this->url($id), 404);
    }

    public function testTheFormIsFilledInAndMarksWhatWasSuggested(): void
    {
        $boxId = $this->box();
        $id = $this->suggest($boxId, name: 'Happy Days 6', others: [new PuzzleName('Glückliche Tage', 'de')], puzzlesCount: 3, toAdd: [new PuzzleBoxPlace(self::C, 'Day 3')], toRemove: [self::A]);
        $other = $this->suggest($boxId, puzzlesCount: 7, playerId: PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $this->asModerator($this->url($id));

        self::assertSame('Happy Days 6', $page->filter('input[name="names[name]"]')->attr('value'));
        self::assertSame('main others', $page->filter('[data-names]')->attr('data-proposes'));
        $count = $page->filter('[data-label="Puzzles inside"]');
        self::assertSame(['2', '3'], [$count->attr('data-current'), $count->attr('data-proposed')]);
        self::assertSame('3', $count->filter('input')->attr('value'));
        self::assertSame($this->url($other), $count->filter('a')->attr('href'), 'what the others say about the same thing');

        $tile = static fn (string $puzzleId): Crawler => $page->filter('[data-tile][data-puzzle-id="' . $puzzleId . '"]');
        self::assertNull($tile(self::A)->filter('input[name="puzzles[]"]')->attr('checked'));
        self::assertSame(['Removed', 'null'], [$tile(self::A)->attr('data-proposed-words'), $tile(self::A)->attr('data-proposed')]);
        self::assertNotNull($tile(self::B)->filter('input[name="puzzles[]"]')->attr('checked'));
        self::assertNull($tile(self::B)->attr('data-proposed'));
        self::assertNotNull($tile(self::C)->filter('input[name="puzzles[]"]')->attr('checked'));
        self::assertSame(['Added', 'null', '{"label":"Day 3","whole":false}'], [$tile(self::C)->attr('data-proposed-words'), $tile(self::C)->attr('data-current'), $tile(self::C)->attr('data-proposed')]);
        self::assertStringContainsString('7 puzzles inside', $page->filter('[data-testid="other-pending-proposals"]')->text());
        self::assertCount(0, $page->filter('[data-testid="box-was-split"]'));
    }

    /**
     * The page as it is, with its script (puzzle_record_controller.js): the marks, and the button that is off while nothing of
     * the suggestion goes in
     */
    public function testTheScriptSaysWhatSavingDoes(): void
    {
        $id = $this->suggest($this->box(), name: 'Happy Days 6', puzzlesCount: 5, toAdd: [new PuzzleBoxPlace(self::C)], toRemove: [self::A]);
        $names = $this->database->fetchAllKeyValue('SELECT id, name FROM puzzle');
        self::assertIsString($names[self::A]);
        self::assertIsString($names[self::C]);
        [$in, $out, $new] = ['- ' . $names[self::A], '+ ' . $names[self::C], '[name="names[name]"]'];

        $steps = ScriptHarnessProcess::run(__DIR__ . '/../../puzzle-record-harness.mjs', [
            'html' => $this->asModerator($this->url($id))->filter('form[data-controller~="puzzle-record"]')->outerHtml(),
            'steps' => [
                ['type' => [$new, 'Happy Days']],
                ['type' => ['#box-count', '2']],
                ['press' => [self::C, 'use-current']],
                ['press' => [self::A, 'use-current']],
                ['type' => ['#box-eans', '4005556174904']],
                ['type' => ['#box-count', '6']],
                ['press' => [self::A, 'use-proposed']],
            ],
        ]);

        self::assertSame([
            ['save' => true, 'changes' => ['Names Proposed', 'Puzzles inside Proposed', $in . ' Proposed', $out . ' Proposed'], 'kept' => null, 'tiles' => ['Removed', '', 'Added'], 'group' => 'Proposed'],
            ['save' => true, 'changes' => ['Puzzles inside Proposed', $in . ' Proposed', $out . ' Proposed'], 'kept' => 'Names', 'tiles' => ['Removed', '', 'Added'], 'group' => 'Proposed'],
            ['save' => true, 'changes' => [$in . ' Proposed', $out . ' Proposed'], 'kept' => 'Names, Puzzles inside', 'tiles' => ['Removed', '', 'Added'], 'group' => 'Proposed'],
            ['save' => true, 'changes' => [$in . ' Proposed'], 'kept' => 'Names, Puzzles inside, ' . $out, 'tiles' => ['Removed', '', 'Stays out'], 'group' => 'Proposed'],
            ['save' => false, 'changes' => 'Nothing of the suggestion goes in. Decline it and say why.', 'kept' => null, 'tiles' => ['Stays in', '', 'Stays out'], 'group' => 'Keeping current'],
            ['save' => false, 'changes' => 'Nothing of the suggestion goes in. Decline it and say why.', 'kept' => null, 'tiles' => ['Stays in', '', 'Stays out'], 'group' => 'Keeping current'],
            // Another number than the suggested one counts
            ['save' => true, 'changes' => ['Puzzles inside Your edit', 'Barcodes on the box Your edit'], 'kept' => 'Names, ' . $in . ', ' . $out, 'tiles' => ['Stays in', '', 'Stays out'], 'group' => 'Keeping current'],
            ['save' => true, 'changes' => ['Puzzles inside Your edit', $in . ' Proposed', 'Barcodes on the box Your edit'], 'kept' => 'Names, ' . $out, 'tiles' => ['Removed', '', 'Stays out'], 'group' => 'Proposed'],
        ], $steps);
    }

    /**
     * The language of the main name, or another name alone, is something of the suggestion too
     */
    public function testTheScriptKnowsAnotherNameAlone(): void
    {
        $id = $this->suggest($this->box(), name: 'Happy Days', others: [new PuzzleName('Glückliche Tage', 'de')]);

        $steps = ScriptHarnessProcess::run(__DIR__ . '/../../puzzle-record-harness.mjs', [
            'html' => $this->asModerator($this->url($id))->filter('form[data-controller~="puzzle-record"]')->outerHtml(),
            'steps' => [['type' => ['[data-names-editor-target="row"] [data-role="name"]', '']], ['type' => ['[name="names[name]"]', 'Happy Days 6']]],
        ]);

        self::assertIsArray($steps);
        // The main name was not suggested: changing it is an own edit and no part of the suggestion
        self::assertSame([true, false, false], array_column($steps, 'save'));
    }

    public function testInABigBoxTheChangedPuzzlesComeFirstAndTheBoxKeepsItsOrder(): void
    {
        /** @var list<string> $puzzleIds */
        $puzzleIds = $this->database->fetchFirstColumn('SELECT id FROM puzzle ORDER BY id LIMIT 10');
        $boxId = PuzzleBoxSeeding::box($this->messageBus, array_slice($puzzleIds, 0, 9));
        $inBox = fn (): array => $this->database->fetchFirstColumn('SELECT puzzle_id FROM puzzle_box_item WHERE puzzle_box_id = :box ORDER BY position', ['box' => $boxId]);
        $before = $inBox();
        $last = $before[8];
        self::assertIsString($last);
        $id = $this->suggest($boxId, toAdd: [new PuzzleBoxPlace($puzzleIds[9])], toRemove: [$last]);

        $page = $this->asModerator($this->url($id));
        self::assertEqualsCanonicalizing([$last, $puzzleIds[9]], array_slice($page->filter('[data-tile]')->extract(['data-puzzle-id']), 0, 2));

        $this->save($page);
        self::assertResponseRedirects('/admin/puzzle-boxes');
        self::assertSame([...array_slice($before, 0, 8), $puzzleIds[9]], $inBox());
    }

    public function testSavedWithChangesThePlayerReadsWhatWentIn(): void
    {
        $id = $this->suggest($boxId = $this->box(), name: 'Happy Days 6', puzzlesCount: 5, toAdd: [new PuzzleBoxPlace(self::C)]);

        $this->save($this->asModerator($this->url($id)), ['puzzles_count' => '6'], leaveOut: self::C);

        self::assertResponseRedirects('/admin/puzzle-boxes');
        self::assertSame(['name' => 'Happy Days 6', 'puzzles_count' => 6], $this->database->fetchAssociative('SELECT name, puzzles_count FROM puzzle_box'));
        $row = $this->bellRow();
        self::assertStringContainsString('Your suggestion for a box was approved with changes', $row->text());
        self::assertStringContainsString('What went in: the name “Happy Days 6”, 6 puzzles inside.', $row->text());
        self::assertSame('/en/box/' . $boxId, $row->filter('a')->attr('href'));
        self::assertSame('Your suggestion for a box was approved with changes - Happy Days 6', $this->pushBody());

        $decided = $this->asModerator($this->url($id));
        self::assertCount(0, $decided->filter('[data-controller~="puzzle-record"], #declineModal'));
        self::assertStringContainsString('Approved with changes', $decided->text());
        self::assertStringContainsString('6 puzzles inside', $decided->filter('[data-role="went-in"]')->text());
        self::assertStringStartsWith('Reviewed by ' . PlayerFixture::PLAYER_WITH_FAVORITES_NAME . ' • ', $decided->filter('[data-role="reviewed"]')->text());
        self::assertCount(1, $decided->filter('a[href="/admin/puzzle-boxes/box/' . $boxId . '"]'), 'a mistake is repaired from here');
    }

    /**
     * The button is off in the browser - the server refuses it too
     */
    public function testNothingOfTheSuggestionLeftIsNotSaved(): void
    {
        $id = $this->suggest($this->box(), puzzlesCount: 5);

        $refused = $this->save($this->asModerator($this->url($id)), ['puzzles_count' => '2', 'eans' => '4005556174904']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Nothing of the suggestion goes in. Decline it and say why.', $refused->filter('[data-testid="box-change-error"]')->text());
        self::assertSame('2', $refused->filter('#box-count')->attr('value'), 'what was typed stays');
        self::assertSame('4005556174904', $refused->filter('#box-eans')->attr('value'));
        self::assertSame('pending', $this->statusOf($id));
        self::assertSame([], $this->notifications());
    }

    public function testDeclinedThePlayerReadsWhy(): void
    {
        $id = $this->suggest($this->box(), puzzlesCount: 5);
        $form = $this->asModerator($this->url($id))->filter('#declineModal form')->form();

        $this->browser->submit($form, ['reason' => ' ']);
        self::assertResponseRedirects($this->url($id));
        self::assertSame('pending', $this->statusOf($id));

        $this->browser->submit($form, ['reason' => 'The box says <b>4</b> puzzles']);
        self::assertResponseRedirects('/admin/puzzle-boxes');
        $row = $this->bellRow();
        self::assertStringContainsString('Your suggestion for a box was declined', $row->text());
        self::assertStringContainsString('The box says <b>4</b> puzzles', $row->text());
        self::assertSame('Your suggestion for a box was declined - Happy Days', $this->pushBody());
        $declined = $this->asModerator($this->url($id));
        self::assertStringContainsString('The box says <b>4</b> puzzles', $declined->filter('[data-testid="reason"]')->text());
        self::assertStringStartsWith('Reviewed by ' . PlayerFixture::PLAYER_WITH_FAVORITES_NAME . ' • ', $declined->filter('[data-role="reviewed"]')->text());

        // A second moderator had it open
        $this->browser->submit($form, ['reason' => 'No']);
        self::assertStringContainsString('Your answer was not saved.', $this->browser->followRedirect()->text());
        self::assertCount(1, $this->notifications());
    }

    public function testWithTheTeamOnlyAnAdminDecides(): void
    {
        $id = $this->suggest($this->box(), puzzlesCount: 5);
        $page = $this->asModerator($this->url($id));
        $decline = $page->filter('#declineModal form')->form();
        $this->browser->submit($page->filter('form[action$="/not-sure"]')->form(), ['note' => 'Is it a new edition?']);
        self::assertResponseRedirects($this->url($id));

        $page = $this->browser->followRedirect();
        self::assertStringContainsString('Is it a new edition?', $page->filter('[data-role="with-the-team"]')->text());
        self::assertCount(1, $page->filter('fieldset[disabled][data-role="locked-review"]'));
        self::assertStringNotContainsString('Tap a picture', $page->text(), 'nothing is said about what cannot be done');
        self::assertCount(0, $page->filter('#declineModal, [data-role="not-sure"], [data-puzzle-record-target="save"]'));
        self::assertCount(1, $this->asModerator('/admin/puzzle-boxes')->filter('[data-testid="box-change"] [data-role="with-the-team-badge"]'));
        self::assertCount(1, $this->asModerator('/admin/escalations')->filter('a[href="' . $this->url($id) . '"]'));

        $this->browser->submit($decline, ['reason' => 'No']);
        self::assertStringContainsString('only an admin decides it now', $this->browser->followRedirect()->text());
        self::assertSame('pending', $this->statusOf($id));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->save($this->browser->request('GET', $this->url($id)));
        self::assertSame('approved', $this->statusOf($id));
    }

    public function testTheOthersSeeWhoHasItOpenAndWhoDecidedIt(): void
    {
        $id = $this->suggest($this->box(), puzzlesCount: 5);
        $wrapper = $this->asModerator($this->url($id))->filter('[data-controller="moderation-presence"]');
        $beat = fn (): Crawler => $this->browser->request('POST', (string) $wrapper->attr('data-moderation-presence-url-value'), ['_token' => $wrapper->attr('data-moderation-presence-token-value')]);
        $beat();
        self::assertResponseIsSuccessful();

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::assertCount(1, $this->browser->request('GET', $this->url($id))->filter('[data-role="others-here"]'));
        self::assertCount(1, $this->browser->request('GET', '/admin/puzzle-boxes')->filter('[data-testid="box-change"] [data-role="presence-badge"]'));

        $this->messageBus->dispatch(new DeclinePuzzleBoxChangeRequest($id, PlayerFixture::PLAYER_ADMIN, 'No'));
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        self::assertCount(1, $beat()->filter('[data-role="decided-meanwhile"]'));
    }

    public function testASplitSaysWhichPartTheSuggestionIsAbout(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B, self::C, self::D]);
        $id = $this->suggest($boxId, name: 'Happy Days 6');
        $this->database->executeStatement("UPDATE puzzle_box_change_request SET submitted_at = submitted_at - INTERVAL '1 day'");
        $this->messageBus->dispatch(new SplitPuzzleBox($boxId, Uuid::uuid7(), PlayerFixture::PLAYER_ADMIN, 'Rainy Days', [self::C, self::D]));

        self::assertStringContainsString('The suggestion is about the part that kept this page.', $this->asModerator($this->url($id))->filter('[data-testid="box-was-split"]')->text());
    }

    /**
     * Closed by itself: a line in the bell, no buzzing phone. Taken back or answered by oneself: nothing at all
     */
    public function testWhatClosesByItselfIsAQuietLine(): void
    {
        $boxId = $this->box();
        $this->suggest($boxId, name: 'Happy Days 6');
        $this->messageBus->dispatch(new EditPuzzleBox($boxId, PlayerFixture::PLAYER_ADMIN, 'Happy Days 6', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B)], 2, []));
        self::assertStringContainsString('this box has it already', $this->bellRow()->text());
        self::assertNull($this->pushBody());

        $this->database->executeStatement('DELETE FROM notification WHERE player_id = :player', ['player' => self::PLAYER]);
        $id = $this->suggest($boxId, puzzlesCount: 5);
        $this->messageBus->dispatch(new WithdrawPuzzleBoxChangeRequest($id, self::PLAYER));
        self::assertSame([], $this->notifications());

        $id = $this->suggest($boxId, puzzlesCount: 6);
        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, PlayerFixture::PLAYER_ADMIN));
        $row = $this->bellRow();
        self::assertStringContainsString('this box is not listed any more', $row->text());
        self::assertCount(0, $row->filter('a'), 'there is no page to open');
        self::assertStringContainsString('the box was undone', $this->asModerator($this->url($id))->filter('[data-testid="outdated"]')->text());

        $own = $this->suggest($this->box(), puzzlesCount: 5, playerId: self::MODERATOR);
        $this->save($this->asModerator($this->url($own)));
        self::assertSame('approved', $this->statusOf($own));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM notification WHERE target_box_change_request_id = :id', ['id' => $own]));
    }

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(__DIR__ . '/../../puzzle-record-harness.mjs');
        parent::tearDownAfterClass();
    }

    private function box(): string
    {
        return PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
    }

    /**
     * @param list<PuzzleName> $others
     * @param list<PuzzleBoxPlace> $toAdd
     * @param list<string> $toRemove
     */
    private function suggest(string $boxId, null|string $name = null, array $others = [], null|int $puzzlesCount = null, array $toAdd = [], array $toRemove = [], string $playerId = self::PLAYER): string
    {
        $id = Uuid::uuid7();
        $this->messageBus->dispatch(new SubmitPuzzleBoxChangeRequest(
            changeRequestId: $id,
            boxId: $boxId,
            playerId: $playerId,
            names: $name !== null ? new PuzzleBoxNames($name, null, new PuzzleNames($others)) : null,
            shownNames: null,
            puzzlesCount: $puzzlesCount,
            puzzlesToAdd: $toAdd,
            puzzlesToRemove: $toRemove,
        ));

        return $id->toString();
    }

    private function url(string $id): string
    {
        return '/admin/puzzle-boxes/change/' . $id;
    }

    private function asModerator(string $url, int $status = 200): Crawler
    {
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $page = $this->browser->request('GET', $url);
        self::assertResponseStatusCodeSame($status);

        return $page;
    }

    /**
     * @param array<string, string> $typed
     */
    private function save(Crawler $page, array $typed = [], null|string $leaveOut = null): Crawler
    {
        $form = $page->selectButton('Save the box')->form();
        $values = [...$form->getPhpValues(), ...$typed];

        if ($leaveOut !== null) {
            self::assertIsArray($values['puzzles']);
            $values['puzzles'] = array_values(array_filter($values['puzzles'], static fn (mixed $puzzleId): bool => $puzzleId !== $leaveOut));
        }

        return $this->browser->request('POST', $form->getUri(), $values);
    }

    private function hide(string $puzzleId): void
    {
        $this->database->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '3 days', approved = false WHERE id = :id", ['id' => $puzzleId]);
    }

    private function statusOf(string $id): mixed
    {
        return $this->database->fetchOne('SELECT status FROM puzzle_box_change_request WHERE id = :id', ['id' => $id]);
    }

    private function bellRow(): Crawler
    {
        TestingLogin::asPlayer($this->browser, self::PLAYER);
        $rows = $this->browser->request('GET', '/en/notifications-dropdown', server: ['HTTP_TURBO_FRAME' => 'notifications-dropdown'])->filter('.ntf-row');
        self::assertCount(1, $rows);

        return $rows;
    }

    /**
     * @return array<PlayerNotification>
     */
    private function notifications(): array
    {
        return self::getContainer()->get(GetNotifications::class)->forPlayer(self::PLAYER, 10);
    }

    private function pushBody(): null|string
    {
        $notification = $this->notifications()[0];
        self::assertInstanceOf(NotificationType::class, $notification->notificationType);

        return self::getContainer()->get(PushComposer::class)->forNotification($notification, Uuid::uuid7()->toString(), 'en')?->body;
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The card "Box picture" of Edit puzzle and "Use as the box picture" on the history (docs/features/puzzle-pictures.md).
 */
final class EditPuzzleBoxPictureControllerTest extends WebTestCase
{
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_01;
    private const string EDIT_URL = '/admin/puzzles/' . self::PUZZLE . '/edit';
    private const string HISTORY_URL = '/admin/puzzles/' . self::PUZZLE . '/history';
    private const string CARD = '[data-label="Box picture"]';
    private const string MODERATOR = PlayerFixture::PLAYER_WITH_FAVORITES;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(self::MODERATOR));
        $this->database->executeStatement("UPDATE puzzle SET image = 'main-picture.jpg', hide_until = NULL, hide_image_until = NULL WHERE id = :id", ['id' => self::PUZZLE]);
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
    }

    public function testAModeratorAddsReplacesAndRemovesIt(): void
    {
        $page = $this->browser->request('GET', self::EDIT_URL);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter(self::CARD . ' input[type="radio"]'), 'nothing to keep or remove yet');

        $this->send($page, photo: PuzzlePictureSeeding::photo());
        self::assertResponseRedirects();
        [$added] = $this->paths();

        $page = $this->browser->request('GET', self::EDIT_URL);
        $card = $page->filter(self::CARD);
        self::assertStringContainsString($added, $card->html());
        self::assertStringContainsString('Added by', $card->text());
        self::assertSame(['keep', 'remove'], $card->filter('input[type="radio"]')->extract(['value']));
        self::assertSame('keep', $card->filter('input[type="radio"][checked]')->attr('value'));

        // A save that touches something else keeps it
        $this->send($page, ['note' => 'Nothing about the box']);
        self::assertSame([$added], $this->paths());

        $this->send($this->browser->request('GET', self::EDIT_URL), photo: PuzzlePictureSeeding::photo());
        [$replaced] = $this->paths();
        self::assertNotSame($added, $replaced);

        $this->send($this->browser->request('GET', self::EDIT_URL), ['boxPicture' => 'remove']);
        self::assertResponseRedirects();
        self::assertSame([], $this->paths());

        // Each is on the history, and one tap brings the first back
        $history = $this->browser->request('GET', self::HISTORY_URL);
        self::assertCount(3, $history->filter('th[scope="row"]')->reduce(static fn (Crawler $label): bool => trim($label->text()) === 'Box picture'));
        self::assertCount(0, $history->filter('[data-role="restore-picture"]'), 'a box picture is no main picture to restore');
        $buttons = $history->filter('[data-role="use-as-box-picture"]');
        self::assertCount(2, $buttons);

        // The storage of the tests holds the uploaded files
        self::assertTrue(self::getContainer()->get(Filesystem::class)->fileExists($added));
        $this->browser->submit($buttons->last()->form());
        self::assertResponseRedirects(self::HISTORY_URL);
        self::assertCount(1, $this->paths());
        self::assertStringContainsString('The puzzle has this picture as its box picture now.', $this->browser->followRedirect()->text());
    }

    public function testAnotherModeratorsPictureIsNotReplacedUnseenAndEverythingTypedStays(): void
    {
        $page = $this->browser->request('GET', self::EDIT_URL);
        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, 'theirs.jpg');

        $page = $this->send($page, ['names' => ['name' => 'Typed by the moderator'], 'note' => 'Typed note'], PuzzlePictureSeeding::photo());

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['theirs.jpg'], $this->paths());
        $form = $page->filter('form[data-controller~="puzzle-record"]');
        self::assertStringContainsString('The box picture was changed', $form->text());
        $values = $form->form()->getPhpValues();
        self::assertIsArray($values['puzzle_record_form']);
        self::assertIsArray($values['puzzle_record_form']['names']);
        self::assertSame('Typed by the moderator', $values['puzzle_record_form']['names']['name']);
        self::assertSame('Typed note', $values['puzzle_record_form']['note']);
        self::assertStringContainsString('theirs.jpg', $page->filter(self::CARD)->html(), 'the one it has now');
        self::assertIsArray($values['photo_stash'] ?? null);
        self::assertArrayHasKey('boxPhoto', $values['photo_stash'], 'the photo waits, nobody picks it again');

        // Seen now, so saving again replaces it
        $this->browser->request('POST', self::EDIT_URL, $values);
        self::assertResponseRedirects();
        self::assertCount(1, $this->paths());
        self::assertNotSame(['theirs.jpg'], $this->paths());
        self::assertSame('Typed by the moderator', $this->database->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => self::PUZZLE]));
    }

    public function testAPuzzleWithoutAPictureSaysThatThePhotoBecomesItsMainOne(): void
    {
        $this->database->executeStatement('UPDATE puzzle SET image = NULL WHERE id = :id', ['id' => self::PUZZLE]);
        $page = $this->browser->request('GET', self::EDIT_URL);
        self::assertStringContainsString('This puzzle has no picture yet, so the photo becomes its main picture.', $page->filter(self::CARD)->text());

        $this->send($page, photo: PuzzlePictureSeeding::photo());

        self::assertResponseRedirects();
        self::assertSame([], $this->paths());
        self::assertIsString($this->database->fetchOne('SELECT image FROM puzzle WHERE id = :id', ['id' => self::PUZZLE]));
    }

    public function testThePictureOfABoxWithSeveralPuzzlesIsSaidToComeFromThere(): void
    {
        $boxId = PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), [self::PUZZLE, PuzzleFixture::PUZZLE_500_02], 'Two Harbours');
        $this->database->executeStatement("UPDATE puzzle_box SET image = 'shared-box.jpg' WHERE id = :id", ['id' => $boxId]);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL');

        $card = $this->browser->request('GET', self::EDIT_URL)->filter(self::CARD);

        self::assertStringContainsString('shared-box.jpg', $card->html());
        self::assertStringContainsString('Comes from the box Two Harbours', $card->filter('[data-role="shared-box-picture"]')->text());
        self::assertSame('/admin/puzzle-boxes/box/' . $boxId, $card->filter('[data-role="shared-box-picture"] a.link-underline')->attr('href'));
        self::assertCount(0, $card->filter('input[type="radio"]'), 'nothing to remove here');

        // The puzzle's own one goes first
        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, 'own-box.jpg');
        $card = $this->browser->request('GET', self::EDIT_URL)->filter(self::CARD);
        self::assertStringContainsString('own-box.jpg', $card->html());
        self::assertStringNotContainsString('shared-box.jpg', $card->html());
    }

    public function testNothingOfItShowsWhileThePictureIsHidden(): void
    {
        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, 'kept-secret.jpg');
        $this->database->executeStatement('UPDATE puzzle SET hide_image_until = :until WHERE id = :id', [
            'until' => TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'),
            'id' => self::PUZZLE,
        ]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $page = $this->browser->request('GET', self::EDIT_URL);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter(self::CARD));
        self::assertStringNotContainsString('kept-secret.jpg', $page->html());
    }

    public function testOnlyAModeratorWithAValidTokenUsesAnEarlierPicture(): void
    {
        $url = '/admin/puzzles/' . self::PUZZLE . '/history/018d0099-0000-0000-0000-000000000001/use-as-box-picture';
        $this->browser->request('POST', $url, ['_token' => 'wrong']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('POST', $url);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertSame([], $this->paths());
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function send(Crawler $page, array $changes = [], null|UploadedFile $photo = null): Crawler
    {
        $values = $page->filter('form[data-controller~="puzzle-record"]')->form()->getPhpValues();
        self::assertIsArray($values['puzzle_record_form']);
        $values['puzzle_record_form'] = array_replace_recursive($values['puzzle_record_form'], $changes);

        return $this->browser->request('POST', self::EDIT_URL, $values, $photo !== null ? ['puzzle_record_form' => ['boxPhoto' => $photo]] : []);
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        return array_column(PuzzlePictureSeeding::rows($this->database, self::PUZZLE), 'path');
    }
}

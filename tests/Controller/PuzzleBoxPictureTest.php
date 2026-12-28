<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChangePuzzleBoxPicture;
use SpeedPuzzling\Web\Message\EscalateModerationItem;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Message\SplitPuzzleBox;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetStoredFileReferences;
use SpeedPuzzling\Web\Results\PuzzleBoxView;
use SpeedPuzzling\Web\Services\PuzzleBoxes\SubmittedBoxPicture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\ImagesWithMetadata;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The picture of a box and "We know 3 of the 4 puzzles" (docs/features/multi-box/README.md "As built: part 5")
 */
final class PuzzleBoxPictureTest extends WebTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const string MODERATOR = PlayerFixture::PLAYER_WITH_FAVORITES;

    private KernelBrowser $browser;
    private MessageBusInterface $messageBus;
    private Connection $database;
    private Filesystem $storage;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->storage = self::getContainer()->get(Filesystem::class);
        $this->messageBus->dispatch(new GrantModeratorRole(self::MODERATOR));
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');

        foreach (['a' => self::A, 'b' => self::B, 'c' => self::C] as $name => $puzzleId) {
            $this->storage->write("box-test-{$name}.png", 'picture ' . $name);
            $this->database->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => "box-test-{$name}.png", 'id' => $puzzleId]);
        }
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->files, is_file(...)));
        parent::tearDown();
    }

    public function testTheCardOffersThePhotoOfTheBoxOneOfThePuzzlesHas(): void
    {
        $this->analysed(self::A, 'box_front', ['count' => 4, 'pieces' => 500]);
        $this->analysed(self::B, 'box_angled', null);
        $this->analysed(self::C, 'flat', ['count' => 4, 'pieces' => 500]);
        $this->messageBus->dispatch(new SuggestPuzzleBox(PlayerFixture::PLAYER_REGULAR, [self::A, self::B, self::C]));
        $card = '/admin/puzzle-boxes/' . $this->text('SELECT id FROM puzzle_box_suggestion');

        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $page = $this->browser->request('GET', $card);
        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing([self::A, self::B, 'none'], $page->filter('input[name="picture"]')->extract(['value']), 'photos of a box only');
        self::assertSame(self::A, $this->tickedPicture($page), 'the photo that says how many are inside');

        $this->browser->submit($page->selectButton('One box, different puzzles')->form());
        self::assertResponseRedirects();

        $image = $this->text('SELECT image FROM puzzle_box');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $image);
        self::assertSame('picture a', $this->storage->read($image));
        self::assertSame('box-test-a.png', $this->text("SELECT image FROM puzzle WHERE id = '" . self::A . "'"), 'the puzzle keeps its own');
        self::assertSame([$image => true], self::getContainer()->get(GetStoredFileReferences::class)->referencedAmong([$image, 'nobodys.png']));
        self::assertSame($image, $this->text("SELECT details->>'image' FROM puzzle_moderation_decision WHERE action = 'box_edited'"));

        // A picture analysed before it was replaced says nothing about the one there is now
        $this->database->executeStatement("UPDATE puzzle_image_analysis SET image_fingerprint = 'earlier' WHERE puzzle_id = :id", ['id' => self::B]);
        $editor = $this->browser->request('GET', '/admin/puzzle-boxes/box/' . $this->text('SELECT id FROM puzzle_box'));
        self::assertEqualsCanonicalizing(['', self::A, 'none'], $editor->filter('input[name="picture"]')->extract(['value']));
        self::assertSame('', $this->tickedPicture($editor), 'the one it has stays unless another is picked');
        $this->browser->submit($editor->selectButton('Save the box')->form());
        self::assertSame($image, $this->text('SELECT image FROM puzzle_box'));
    }

    public function testAPhotoIsUploadedReplacedOnlyByAGoodOneAndTakenAway(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $url = '/admin/puzzle-boxes/box/' . $boxId;
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $send = function (null|UploadedFile $photo, string $choice, string $name) use ($url): string {
            $form = $this->browser->request('GET', $url)->selectButton('Save the box')->form();
            $this->browser->request('POST', $url, [...$form->getPhpValues(), 'names' => ['name' => $name], 'picture' => $choice, 'answer' => 'save'], $photo !== null ? ['picture_photo' => $photo] : []);
            self::assertResponseStatusCodeSame(303);

            return $this->browser->followRedirect()->text();
        };

        self::assertStringContainsString('The box is saved.', $send($this->upload(ImagesWithMetadata::png(80, 60), 'box.png'), 'none', 'First'));
        $image = $this->text('SELECT image FROM puzzle_box');
        self::assertTrue($this->storage->fileExists($image), 'a new photo wins over the choice');

        // The box is saved, a file that is no photo is not
        self::assertStringContainsString('its picture is not', $send($this->upload('no picture', 'box.png'), '', 'Second'));
        self::assertSame(['Second', $image], $this->database->fetchNumeric('SELECT name, image FROM puzzle_box'));

        // A puzzle that is not in the box
        self::assertStringContainsString('not one of a puzzle in this box', $send(null, self::C, 'Second'));
        self::assertSame($image, $this->text('SELECT image FROM puzzle_box'));

        $send(null, 'none', 'Second');
        self::assertNull($this->database->fetchOne('SELECT image FROM puzzle_box'));
    }

    public function testAProposedPhotoOfTheWholeBoxGoesToTheBox(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $this->storage->write('proposal-box.png', 'the whole box');
        $this->database->executeStatement('DELETE FROM puzzle_change_request WHERE puzzle_id = :id', ['id' => self::A]);
        $requestId = $this->text("SELECT id FROM puzzle_change_request WHERE status = 'pending' LIMIT 1");
        $this->database->executeStatement(
            "UPDATE puzzle_change_request SET puzzle_id = :puzzle, proposed_image = 'proposal-box.png', original_image = 'box-test-a.png' WHERE id = :id",
            ['puzzle' => self::A, 'id' => $requestId],
        );

        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $page = $this->browser->request('GET', '/admin/puzzle-change-requests/' . $requestId);
        self::assertResponseIsSuccessful();
        $button = $page->filter('[data-role="photo-for-box"]')->selectButton('Use it for the box')->form();
        $this->browser->submit($button);
        self::assertResponseRedirects('/admin/puzzle-change-requests/' . $requestId);

        $image = $this->text('SELECT image FROM puzzle_box');
        self::assertSame('the whole box', $this->storage->read($image));
        self::assertTrue($this->storage->fileExists('proposal-box.png'), 'the proposal waits with its photo');
        self::assertSame('pending', $this->text("SELECT status FROM puzzle_change_request WHERE id = '{$requestId}'"));

        // Decided meanwhile: its photo is not taken any more
        $this->database->executeStatement("UPDATE puzzle_change_request SET status = 'rejected' WHERE id = :id", ['id' => $requestId]);
        $this->browser->submit($button);
        self::assertStringContainsString('not there any more', $this->browser->followRedirect()->text());
        self::assertSame($image, $this->text("SELECT image FROM puzzle_box WHERE id = '{$boxId}'"));
    }

    public function testThePageShowsThePictureAndWhatIsMissing(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B, self::C], 'Village', puzzlesCount: 4);
        $this->database->executeStatement("UPDATE puzzle_box SET image = '0123456789abcdef0123456789abcdef.png'");

        $guest = $this->browser->request('GET', '/en/box/' . $boxId);
        self::assertSame('Photo of the box Village', $guest->filter('[data-testid="box-photo"] img')->attr('alt'));
        self::assertStringContainsString('0123456789abcdef', (string) $guest->filter('meta[property="og:image"]')->attr('content'));
        self::assertStringContainsString('We know 3 of the 4 puzzles in this box.', $guest->filter('[data-testid="box-missing"]')->text());
        self::assertCount(0, $guest->filter('[data-testid="box-missing"] a'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $add = $this->browser->request('GET', '/en/box/' . $boxId)->filter('[data-testid="box-missing"] a');
        self::assertStringContainsString('box_with=' . self::A, (string) $add->attr('href'));
        self::assertCount(1, $this->browser->request('GET', (string) $add->attr('href'))->filter('input[name="box_with"]'));

        // One not approved yet is known, only not shown
        $this->database->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => self::B]);
        self::assertSame(1, $this->view($boxId)->missing);
        self::assertStringContainsString('We know 3 of the 4 puzzles', $this->browser->request('GET', '/en/box/' . $boxId)->filter('[data-testid="box-missing"]')->text());
        $this->database->executeStatement('UPDATE puzzle SET approved = true WHERE id = :id', ['id' => self::B]);

        // The photo shows every puzzle, and a gap would tell of the hidden one
        foreach (['hide_until', 'hide_image_until'] as $column) {
            $this->database->executeStatement("UPDATE puzzle SET {$column} = '2099-01-01' WHERE id = :id", ['id' => self::C]);
            self::assertNull($this->view($boxId)->image, $column);
            self::assertSame(0, $this->view($boxId)->missing, $column);
            $page = $this->browser->request('GET', '/en/box/' . $boxId);
            self::assertStringNotContainsString('0123456789abcdef', (string) $this->browser->getResponse()->getContent());
            self::assertCount(0, $page->filter('[data-testid="box-missing"]'));
            $this->database->executeStatement("UPDATE puzzle SET {$column} = NULL WHERE id = :id", ['id' => self::C]);
        }

        // Nor is it given one while a puzzle is hidden
        $this->database->executeStatement("UPDATE puzzle_box SET image = NULL");
        $this->database->executeStatement("UPDATE puzzle SET hide_image_until = '2099-01-01' WHERE id = :id", ['id' => self::C]);
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertStringContainsString('still hidden', (string) self::getContainer()->get(SubmittedBoxPicture::class)->change(
            new ChangePuzzleBoxPicture($boxId, self::MODERATOR, pictureOfPuzzleId: self::A),
        ));
        self::assertNull($this->database->fetchOne('SELECT image FROM puzzle_box'));
    }

    public function testADamagedPhotoNeverTakesTheSavedBoxWithIt(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        TestingLogin::asPlayer($this->browser, self::MODERATOR);

        $page = $this->save($boxId, ['names' => ['name' => 'Renamed']], $this->upload(substr(ImagesWithMetadata::png(80, 60), 0, 70), 'cut.png'));

        self::assertStringContainsString('cannot be read', $page);
        self::assertSame(['Renamed', null], $this->database->fetchNumeric('SELECT name, image FROM puzzle_box'));
    }

    public function testAStorageThatIsDownIsSaidAndLogged(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $this->storage->delete('box-test-a.png');

        // The puzzle's file is gone: nothing to copy
        self::assertStringContainsString('could not be stored', (string) self::getContainer()->get(SubmittedBoxPicture::class)->change(
            new ChangePuzzleBoxPicture($boxId, self::MODERATOR, pictureOfPuzzleId: self::A),
        ));
        self::assertNull($this->database->fetchOne('SELECT image FROM puzzle_box'));
        self::assertStringContainsString('not there any more', (string) self::getContainer()->get(SubmittedBoxPicture::class)->change(
            new ChangePuzzleBoxPicture(Uuid::uuid7()->toString(), self::MODERATOR, pictureOfPuzzleId: self::A),
        ));
    }

    public function testNoPictureStaysAsItWasAnsweredAndIsNoFailureWhileAPuzzleIsHidden(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $this->analysed(self::A, 'box_front', ['count' => 2, 'pieces' => 500]);
        TestingLogin::asPlayer($this->browser, self::MODERATOR);

        $editor = $this->browser->request('GET', '/admin/puzzle-boxes/box/' . $boxId);
        self::assertSame('none', $this->tickedPicture($editor), 'offered, not ticked: the box is there already');
        self::assertCount(1, $editor->filter('input[name="picture"][value="' . self::A . '"]'));

        // Hidden by hand, as the puzzles of the Puzzle Month
        $this->database->executeStatement("UPDATE puzzle SET hide_image_until = '2099-01-01' WHERE id = :id", ['id' => self::B]);
        self::assertStringContainsString('The box is saved.', $this->save($boxId, ['names' => ['name' => 'Renamed']]));
        $this->database->executeStatement("UPDATE puzzle_box SET image = 'old.png'");
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertStringContainsString('The box is saved.', $this->save($boxId, ['picture' => 'none']));
        self::assertNull($this->database->fetchOne('SELECT image FROM puzzle_box'), 'taken away');
    }

    public function testARefusedFormSaysThatThePhotoIsToBeChosenAgain(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $url = '/admin/puzzle-boxes/box/' . $boxId;
        $form = $this->browser->request('GET', $url)->selectButton('Save the box')->form();
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-role="photo-again"]'));

        $page = $this->browser->request('POST', $url, [...$form->getPhpValues(), 'names' => ['name' => ''], 'answer' => 'save'], ['picture_photo' => $this->upload(ImagesWithMetadata::png(80, 60), 'box.png')]);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $page->filter('[data-role="photo-again"]'));
    }

    public function testThePhotoOfAProposalWithTheTeamIsNotTaken(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $this->storage->write('proposal-box.png', 'the whole box');
        $requestId = $this->text("SELECT id FROM puzzle_change_request WHERE status = 'pending' LIMIT 1");
        $this->database->executeStatement("UPDATE puzzle_change_request SET puzzle_id = :puzzle, proposed_image = 'proposal-box.png', original_image = 'box-test-a.png' WHERE id = :id", ['puzzle' => self::A, 'id' => $requestId]);
        $url = '/admin/puzzle-change-requests/' . $requestId;

        TestingLogin::asPlayer($this->browser, self::MODERATOR);
        $button = $this->browser->request('GET', $url)->filter('[data-role="photo-for-box"]')->selectButton('Use it for the box')->form();
        $this->messageBus->dispatch(new EscalateModerationItem(Uuid::uuid7()->toString(), EscalationSubject::ChangeRequest, $requestId, self::MODERATOR, null));

        self::assertCount(0, $this->browser->request('GET', $url)->filter('[data-role="photo-for-box"]'));
        $this->browser->submit($button);
        self::assertStringContainsString('only an admin decides', $this->browser->followRedirect()->text());
        self::assertNull($this->database->fetchOne('SELECT image FROM puzzle_box'));

        // Nobody else reaches it at all
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('POST', $url . '/box-picture', ['box' => $boxId, '_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testASplitTakesThePictureAwayAndTheSameLabelTwiceIsOnePuzzle(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [new PuzzleBoxPlace(self::A, 'Day 1'), new PuzzleBoxPlace(self::B, '01'), new PuzzleBoxPlace(self::C, 'Day 2'), PuzzleFixture::PUZZLE_1000_01], puzzlesCount: 4);
        self::assertSame(1, $this->view($boxId)->missing, 'as PuzzleBoxPlace::countInside(): 1, 2 and the one without a number');
        $this->database->executeStatement("UPDATE puzzle_box SET image = 'both.png'");
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->messageBus->dispatch(new SplitPuzzleBox($boxId, Uuid::uuid7(), self::MODERATOR, 'The other', [self::C, PuzzleFixture::PUZZLE_1000_01]));

        self::assertSame([null, null], $this->database->fetchFirstColumn('SELECT image FROM puzzle_box'));
        self::assertSame('both.png', $this->text("SELECT details->'before'->>'image' FROM puzzle_moderation_decision WHERE action = 'box_split'"));
    }

    /**
     * @param array<string, string|array<string, string>> $fields
     */
    private function save(string $boxId, array $fields, null|UploadedFile $photo = null): string
    {
        $url = '/admin/puzzle-boxes/box/' . $boxId;
        $form = $this->browser->request('GET', $url)->selectButton('Save the box')->form();
        $this->browser->request('POST', $url, [...$form->getPhpValues(), 'answer' => 'save', ...$fields], $photo !== null ? ['picture_photo' => $photo] : []);
        self::assertResponseStatusCodeSame(303);

        return $this->browser->followRedirect()->text();
    }

    private function view(string $boxId): PuzzleBoxView
    {
        return self::getContainer()->get(GetPuzzleBoxes::class)->byId($boxId) ?? self::fail('The box is not shown.');
    }

    private function tickedPicture(Crawler $page): null|string
    {
        return $page->filter('input[name="picture"][checked]')->attr('value');
    }

    private function text(string $query): string
    {
        $value = $this->database->fetchOne($query);
        self::assertIsString($value, $query);

        return $value;
    }

    /**
     * @param null|array{count: int, pieces: int} $multiPack
     */
    private function analysed(string $puzzleId, string $kind, null|array $multiPack): void
    {
        $image = $this->text("SELECT image FROM puzzle WHERE id = '{$puzzleId}'");
        $now = TestClock::SQL_NOW;

        foreach (['artwork' => ['kind' => $kind], 'box_text' => ['multiPack' => $multiPack]] as $analyzer => $result) {
            $this->database->executeStatement(
                <<<SQL
INSERT INTO puzzle_image_analysis (id, puzzle_id, analyzer, analyzer_version, image_fingerprint, result, received_at)
VALUES (:id, :puzzle, :analyzer, '1.0.0', :fingerprint, CAST(:result AS jsonb), {$now})
ON CONFLICT (analyzer, puzzle_id) DO UPDATE SET image_fingerprint = EXCLUDED.image_fingerprint, result = EXCLUDED.result
SQL,
                [
                    'id' => Uuid::uuid7()->toString(),
                    'puzzle' => $puzzleId,
                    'analyzer' => $analyzer,
                    'fingerprint' => PuzzleImageFingerprint::of($image),
                    'result' => json_encode($result, JSON_THROW_ON_ERROR),
                ],
            );
        }
    }

    private function upload(string $content, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'box_');
        assert(is_string($path));
        file_put_contents($path, $content);
        $this->files[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }
}

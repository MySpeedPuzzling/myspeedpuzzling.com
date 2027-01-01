<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultPhotos;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Results\BoxPictureNow;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Services\PuzzlePictures\BoxPictureToSuggest;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultBoxPhoto;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "The box" beside the photos of a result (docs/features/result-photos.md "The photo of the box"): the browser's
 * background upload is played by writing the photo where the presigned URL points.
 */
final class ResultBoxPhotoTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_03;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheBoxOfThePuzzleIsAskedForAndGoesToTheModerators(): void
    {
        $browser = $this->browser();
        $this->puzzle(['image' => 'main.jpg']);
        $crawler = $browser->request('GET', '/en/puzzle-add/' . self::PUZZLE);
        self::assertResponseIsSuccessful();
        $field = $crawler->filter('[data-testid="result-box-photo"]');
        self::assertSame('true', $field->attr('data-box-photo-asked-value'));
        // "Show to others" beside it is about the result's photos only, and so is the number
        self::assertStringContainsString('Everybody sees the photo of the box once a moderator has checked it.', $field->text());
        self::assertStringContainsString('Up to 5 photos of the finished puzzle.', $crawler->filter('.photo-pair .photo-pair-both')->last()->text());
        // No name: neither another script nor a browser without one sends the file with the form
        self::assertCount(0, $field->filter('input[name]'));
        self::assertCount(0, $field->filter('.file-drop-input'));

        $submission = $this->submission($crawler, $this->uploadedPhoto($browser));
        $browser->request('POST', '/en/puzzle-add', $submission);
        $this->assertResponseRedirects('/en/time-added/' . $submission['time_id']);
        self::assertStringNotContainsString('photo of the box', $browser->followRedirect()->filter('body')->text());

        [$request] = $this->requests();
        self::assertSame([PuzzleProposalField::BoxImage], $request->proposedChanges()->changedFields());
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $request->reporter->id->toString());
        self::assertTrue(self::getContainer()->get(Filesystem::class)->fileExists((string) $request->proposedImage));

        // The same form sent twice: one result, one suggestion, not a word
        $browser->request('POST', '/en/puzzle-add', $submission);
        $this->assertResponseRedirects('/en/time-added/' . $submission['time_id']);
        self::assertCount(1, $this->requests());
        self::assertStringNotContainsString('of its box', $browser->followRedirect()->filter('body')->text());

        // One waits: nobody is asked for a second one
        $crawler = $browser->request('GET', '/en/puzzle-add/' . self::PUZZLE);
        self::assertSame('false', $crawler->filter('[data-testid="result-box-photo"]')->attr('data-box-photo-asked-value'));
        self::assertFalse($this->asks($browser, self::PUZZLE));
        // "Suggest a change" takes another one
        self::assertEquals(new BoxPictureNow(), self::getContainer()->get(BoxPictureToSuggest::class)->now(self::PUZZLE));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function boxesThatFail(): iterable
    {
        yield 'the upload of another player' => ['foreign', 'the photo of the box could not be sent'];
        yield 'an upload that is gone' => ['gone', 'the photo of the box could not be sent'];
        yield 'no upload at all' => ['made-up', 'the photo of the box could not be sent'];
        yield 'a file that is no photo' => ['text', 'the photo of the box could not be sent'];
        yield 'an upload the browser gave up on' => ['left-out', 'the photo of the box could not be sent'];
        yield 'a puzzle that has a picture of its box by now' => ['has-one', 'This puzzle needs no photo of its box'];
    }

    #[DataProvider('boxesThatFail')]
    public function testTheResultIsSavedWhateverHappensToTheBox(string $case, string $told): void
    {
        $browser = $this->browser();
        $this->puzzle(['image' => 'main.jpg']);
        $foreign = '';

        if ($case === 'foreign') {
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
            $foreign = $this->uploadedPhoto($browser);
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        }

        $crawler = $browser->request('GET', '/en/puzzle-add/' . self::PUZZLE);
        $submission = $this->submission($crawler, match ($case) {
            'foreign' => $foreign,
            'gone' => Uuid::uuid7()->toString(),
            'made-up' => '../../secret',
            'text' => $this->uploadedPhoto($browser, 'not a photo'),
            'left-out' => '',
            default => $this->uploadedPhoto($browser),
        });

        if ($case === 'left-out') {
            $submission['box_photo'] = ['id' => Uuid::uuid7()->toString(), 'left_out' => '1'];
        }

        if ($case === 'has-one') {
            PuzzlePictureSeeding::picture($this->connection(), self::PUZZLE, 'box.jpg');
        }

        $browser->request('POST', '/en/puzzle-add', $submission);
        $this->assertResponseRedirects('/en/time-added/' . $submission['time_id']);
        self::assertSame(1, $this->savedResults($submission['time_id']));
        self::assertSame([], $this->requests());
        self::assertStringContainsString($told, $browser->followRedirect()->filter('body')->text());
    }

    /**
     * "No" says nothing about why: a secret puzzle answers like one that has a picture and one that does not exist
     */
    public function testNothingIsSaidAboutAPuzzleThatIsNotAskedFor(): void
    {
        $browser = $this->browser();
        $this->puzzle(['image' => 'main.jpg']);
        self::assertTrue($this->asks($browser, self::PUZZLE));

        $this->puzzle(['hide_until' => '2100-01-01 00:00:00']);
        $secret = $this->answer($browser, self::PUZZLE);
        $this->puzzle(['hide_until' => null, 'hide_image_until' => '2100-01-01 00:00:00']);
        $secretPicture = $this->answer($browser, self::PUZZLE);
        $this->puzzle(['hide_image_until' => null]);
        PuzzlePictureSeeding::picture($this->connection(), self::PUZZLE, 'box.jpg');

        self::assertSame('{"ask":false}', $secret);
        self::assertSame($secret, $secretPicture);
        self::assertSame($secret, $this->answer($browser, self::PUZZLE));
        self::assertSame($secret, $this->answer($browser, Uuid::uuid7()->toString()));
        self::assertSame($secret, $this->answer($browser, 'typed'));
    }

    /**
     * The form asks with one statement (IsBoxPhotoMissing), "Suggest a change" shows the picture itself
     * (BoxPictureToSuggest::now()) - two ways, one answer
     */
    public function testTheFormAsksExactlyWhenSuggestAChangeShowsNoPicture(): void
    {
        $this->browser();
        $this->puzzle(['image' => 'main.jpg']);
        $this->assertAskedFor(true, 'no picture of its box');

        $this->puzzle(['hide_until' => '2100-01-01 00:00:00']);
        $this->assertAskedFor(false, 'secret');
        $this->puzzle(['hide_until' => null, 'hide_image_until' => '2100-01-01 00:00:00']);
        $this->assertAskedFor(false, 'its picture is secret');
        $this->puzzle(['hide_image_until' => null]);
        $this->assertAskedFor(false, 'unknown', Uuid::uuid7()->toString());

        PuzzlePictureSeeding::picture($this->connection(), self::PUZZLE, 'box.jpg');
        $this->assertAskedFor(false, 'a picture of its box');
        // Without a main picture its page shows no picture of the box either
        $this->puzzle(['image' => null]);
        $this->assertAskedFor(true, 'a picture of its box that nobody sees');
        $this->puzzle(['image' => 'main.jpg']);
        $this->connection()->executeStatement('DELETE FROM puzzle_picture');

        // The box it is sold in with others
        $messageBus = self::getContainer()->get(MessageBusInterface::class);
        $boxId = PuzzleBoxSeeding::box($messageBus, [self::PUZZLE, PuzzleFixture::PUZZLE_500_02], 'Two Harbours');
        $this->assertAskedFor(true, 'a shared box without a photo');
        $this->connection()->update('puzzle_box', ['image' => 'shared.jpg'], ['id' => $boxId]);
        $this->assertAskedFor(false, 'the photo of the shared box');
        $this->connection()->update('puzzle', ['hide_image_until' => '2100-01-01 00:00:00'], ['id' => PuzzleFixture::PUZZLE_500_02]);
        $this->assertAskedFor(true, 'a shared box that would show a secret puzzle');
        $this->connection()->update('puzzle', ['hide_image_until' => null], ['id' => PuzzleFixture::PUZZLE_500_02]);
        $other = PuzzleBoxSeeding::box($messageBus, [self::PUZZLE, PuzzleFixture::PUZZLE_500_03], 'Three Harbours');
        $this->connection()->update('puzzle_box', ['image' => 'other.jpg'], ['id' => $other]);
        $this->assertAskedFor(true, 'two shared boxes, nobody knows which');
    }

    public function testAHiddenResultTellsTheModeratorsNothing(): void
    {
        $browser = $this->browser();
        $this->puzzle(['image' => 'main.jpg']);
        $crawler = $browser->request('GET', '/en/puzzle-add/' . self::PUZZLE);
        $submission = $this->submission($crawler, $this->uploadedPhoto($browser));
        $submission['hidden_until'] = ['on' => '1', 'mode' => 'time', 'at' => TestClock::now()->modify('+3 days')->format('Y-m-d\TH:i'), 'timezone' => 'Europe/Prague'];
        $browser->request('POST', '/en/puzzle-add', $submission);

        self::assertSame(1, $this->connection()->fetchOne('SELECT COUNT(*) FROM hidden_result WHERE id = :id', ['id' => $submission['time_id']]));
        self::assertSame([], $this->requests());
    }

    public function testARefusedFormKeepsThePhotoOfTheBox(): void
    {
        $browser = $this->browser();
        $this->puzzle(['image' => 'main.jpg']);
        $crawler = $browser->request('GET', '/en/puzzle-add/' . self::PUZZLE);
        $token = $this->uploadedPhoto($browser);
        $submission = $this->submission($crawler, $token);
        $submission['puzzle_add_form']['timeHours'] = '';
        $submission['puzzle_add_form']['timeMinutes'] = '';
        $submission['puzzle_add_form']['timeSeconds'] = '';
        $crawler = $browser->request('POST', '/en/puzzle-add', $submission);
        self::assertResponseStatusCodeSame(422);

        $field = $crawler->filter('[data-testid="result-box-photo"]');
        self::assertSame('true', $field->attr('data-box-photo-asked-value'));
        self::assertSame([$token], $field->filter('.result-photos-tile')->extract(['data-token']));
        self::assertSame($submission['box_photo']['id'], $field->attr('data-box-photo-suggestion-id-value'));
        self::assertSame([], $this->requests());

        $browser->request('POST', '/en/puzzle-add', $this->submission($crawler, $token));
        self::assertCount(1, $this->requests());
    }

    public function testANewPuzzleSendsNoSecondPhotoOfItsBox(): void
    {
        $browser = $this->browser();
        $crawler = $browser->request('GET', '/en/puzzle-add');
        self::assertSame('false', $crawler->filter('[data-testid="result-box-photo"]')->attr('data-box-photo-asked-value'));

        // Its own photo: no "drag and drop" where there is no mouse - both words are there, the styles show one
        $words = $crawler->filter('input[name="puzzle_add_form[puzzlePhoto]"]')->closest('.file-drop-area')?->filter('.file-drop-message');
        self::assertSame('Drag and drop a file here to upload', $words?->filter('.drop-words-mouse')->text());
        self::assertSame('Take a photo or pick one from your device', $words->filter('.drop-words-touch')->text());
        self::assertSame($words->filter('.drop-words-touch')->text(), $words->attr('data-touch-words'));

        // As if a photo picked for a known puzzle was still there
        $submission = $this->submission($crawler, $this->uploadedPhoto($browser));
        $submission['puzzle_add_form']['puzzle'] = 'A Puzzle Nobody Added Before';
        $submission['puzzle_add_form']['puzzlePiecesCount'] = '500';
        $submission['photo_stash'] = ['puzzlePhoto' => $this->uploadedPhoto($browser)];

        // The second time the result is there already - an answer of its own in the controller
        foreach ([1, 2] as $time) {
            $browser->request('POST', '/en/puzzle-add', $submission);
            $this->assertResponseRedirects(message: 'Sent ' . $time . ' times');
            self::assertSame(1, $this->savedResults($submission['time_id']));
            self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM puzzle_change_request WHERE puzzle_id = :id', ['id' => $submission['new_puzzle_id']]));
        }
    }

    public function testEditingAResultAsksForTheBoxToo(): void
    {
        $browser = $this->browser();
        $this->puzzle(['image' => 'main.jpg']);
        $crawler = $browser->request('GET', '/en/puzzle-add/' . self::PUZZLE);
        $submission = $this->submission($crawler, '');
        $browser->request('POST', '/en/puzzle-add', $submission);
        $timeId = $submission['time_id'];
        self::assertSame(1, $this->savedResults($timeId));

        $crawler = $browser->request('GET', '/en/edit-time/' . $timeId);
        self::assertSame('true', $crawler->filter('[data-testid="result-box-photo"]')->attr('data-box-photo-asked-value'));
        $browser->request('POST', '/en/edit-time/' . $timeId, [
            'edit_puzzle_solving_time_form' => $this->fields($crawler, 'edit_puzzle_solving_time_form'),
            'box_photo' => ['id' => Uuid::uuid7()->toString(), 'token' => $this->uploadedPhoto($browser)],
        ]);
        self::assertResponseRedirects();
        self::assertSame([PuzzleProposalField::BoxImage], $this->requests()[0]->proposedChanges()->changedFields());
    }

    public function testTheKillSwitchLeavesTheFormAsItWas(): void
    {
        $this->overrideFeatureFlagEnv('BOX_PHOTO_IN_ADD_FORM', false);
        $browser = $this->browser();
        $this->puzzle(['image' => 'main.jpg']);
        $crawler = $browser->request('GET', '/en/puzzle-add/' . self::PUZZLE);
        self::assertCount(1, $crawler->filter('[data-controller="result-photos"]'));
        self::assertCount(0, $crawler->filter('.photo-pair, .photo-part-empty, .file-drop-area--photo, [data-controller="box-photo"]'));
        self::assertFalse($this->asks($browser, self::PUZZLE));

        $submission = $this->submission($crawler, $this->uploadedPhoto($browser));
        $browser->request('POST', '/en/puzzle-add', $submission);
        $this->assertResponseRedirects('/en/time-added/' . $submission['time_id']);
        self::assertSame([], $this->requests());
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->puzzle(['hide_until' => null, 'hide_image_until' => null]);

        return $browser;
    }

    /**
     * @param array<string, null|string> $values
     */
    private function puzzle(array $values): void
    {
        $this->connection()->update('puzzle', $values, ['id' => self::PUZZLE]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * @return array{puzzle_add_form: array<string, string>, time_id: string, new_puzzle_id: string, box_photo: array<string, string>}
     */
    private function submission(Crawler $crawler, string $token): array
    {
        $field = $crawler->filter('[data-testid="result-box-photo"]');

        return [
            'puzzle_add_form' => $this->fields($crawler, 'puzzle_add_form'),
            'time_id' => (string) $crawler->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => (string) $crawler->filter('input[name="new_puzzle_id"]')->attr('value'),
            'box_photo' => [
                'id' => $field->count() === 0 ? Uuid::uuid7()->toString() : (string) $field->attr('data-box-photo-suggestion-id-value'),
                'token' => $token,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function fields(Crawler $crawler, string $form): array
    {
        return [
            '_token' => (string) $crawler->filter('input[name="' . $form . '[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => self::PUZZLE,
            'timeHours' => '1',
            'timeMinutes' => '41',
            'timeSeconds' => '13',
            'finishedAt' => '12.07.2026',
        ];
    }

    private function uploadedPhoto(KernelBrowser $browser, null|string $photo = null): string
    {
        $photo ??= PuzzlePictureSeeding::photo()->getContent();
        $browser->request('POST', '/en/photo-upload', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/en/puzzle-add',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: (string) json_encode(['bytes' => strlen($photo), 'type' => 'image/jpeg', 'name' => 'box.jpg']));
        $this->assertResponseIsSuccessful();

        /** @var array<string, mixed> $answer */
        $answer = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertIsString($answer['token'] ?? null);
        self::assertIsString($answer['url'] ?? null);
        self::assertSame(1, preg_match('~/tmp-uploads/([0-9a-f-]{36})/~', $answer['url'], $match));

        $container = self::getContainer();
        $container->get(Filesystem::class)->write($container->get(PhotoStash::class)->objectKey($match[1], $answer['token']), $photo);

        return $answer['token'];
    }

    private function answer(KernelBrowser $browser, string $puzzleId): string
    {
        $browser->request('GET', '/en/puzzle/' . $puzzleId . '/box-photo-asked');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        return (string) $browser->getResponse()->getContent();
    }

    private function assertAskedFor(bool $expected, string $case, string $puzzleId = self::PUZZLE): void
    {
        $now = self::getContainer()->get(BoxPictureToSuggest::class)->now($puzzleId);

        self::assertSame($expected, $now !== null && $now->path === null, $case . ' - "Suggest a change"');
        self::assertSame($expected, self::getContainer()->get(ResultBoxPhoto::class)->isAskedFor($puzzleId), $case . ' - the form');
    }

    private function asks(KernelBrowser $browser, string $puzzleId): bool
    {
        return $this->answer($browser, $puzzleId) === '{"ask":true}';
    }

    private function savedResults(string $timeId): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @phpstan-impure
     * @return list<PuzzleChangeRequest>
     */
    private function requests(): array
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->clear();

        return $manager->getRepository(PuzzleChangeRequest::class)->findBy(['puzzle' => self::PUZZLE], ['id' => 'ASC']);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

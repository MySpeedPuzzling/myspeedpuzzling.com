<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\CopyPhotos;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * docs/features/collections/home-collection/README.md "Photos of your copy": every route answers a Turbo Stream that
 * replaces #copy-photos-<item> when Turbo (or the section's script) asks for one, else 303 back - the forms work
 * without JavaScript. Owner-only (anything else is "not found"), never cached, 404 with the flag off.
 *
 * Fixtures: PLAYER_WITH_STRIPE owns ITEM_01; PLAYER_REGULAR is somebody else.
 */
final class CopyPhotosControllersTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string ITEM = CollectionItemFixture::ITEM_01;
    private const string BASE = '/en/your-copy/' . self::ITEM . '/photos';
    private const string STREAM = 'text/vnd.turbo-stream.html';
    private const string RETURN = '/en/my-data/puzzle/' . self::ITEM;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheOwnersSectionPageShowsThePhotosAndIsNeverCached(): void
    {
        $browser = $this->browser();
        $this->addPhotos(2);
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('GET', self::BASE);

        $this->assertResponseIsSuccessful();
        $cache = (string) $browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cache);
        self::assertStringContainsString('no-store', $cache);
        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));

        $section = $crawler->filter('#copy-photos-' . self::ITEM);
        self::assertCount(1, $section);
        self::assertCount(2, $section->filter('[data-testid="copy-photo"]'));
        self::assertSame('2 of 6', trim($section->filter('[data-testid="copy-photos-counter"]')->text()));
        self::assertStringContainsString('X-Amz-Signature=', (string) $section->filter('.copy-photo-open img')->attr('src'));

        // The plain forms: the upload, and the first photo can move right but not left
        self::assertCount(1, $section->filter('form[enctype="multipart/form-data"] input[type="file"][name="photo"][accept="image/*"]'));
        $first = $section->filter('[data-testid="copy-photo"]')->first();
        self::assertCount(1, $first->filter('input[name="direction"][value="right"]'));
        self::assertCount(0, $first->filter('input[name="direction"][value="left"]'));
    }

    public function testAnEmptySectionSaysWhatItIsFor(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('GET', self::BASE);

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('Only you see them.', $crawler->filter('#copy-photos-' . self::ITEM)->text());
        self::assertSame('0 of 6', trim($crawler->filter('[data-testid="copy-photos-counter"]')->text()));
    }

    public function testNobodyButTheOwnerReachesAnyRoute(): void
    {
        $browser = $this->browser();
        [$photo] = $this->addPhotos(1);

        // A guest: sign in first
        $browser->request('GET', self::BASE);
        self::assertTrue($browser->getResponse()->isRedirect());
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));

        // Another player: "not found", for reading and for every change
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::BASE);
        $this->assertResponseStatusCodeSame(404);

        foreach (['/' . $photo . '/remove' => [], '/' . $photo . '/move' => ['direction' => 'left'], '/' . $photo . '/caption' => ['caption' => 'Mine']] as $route => $fields) {
            $this->post($browser, self::BASE . $route, $fields, stream: true);
            $this->assertResponseStatusCodeSame(404, $route);
        }

        $this->post($browser, self::BASE . '/upload', [], ['photo' => $this->photo()]);
        $this->assertResponseStatusCodeSame(404);

        self::assertSame(1, $this->photoCount());
        self::assertNull($this->database()->fetchOne('SELECT caption FROM copy_photo WHERE id = :id', ['id' => $photo]));
    }

    public function testWithTheFlagOffEveryRouteIsNotFoundAndNothingIsRead(): void
    {
        $this->overrideFeatureFlagEnv('COPY_PHOTOS', false);
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::OWNER);

        $this->startCountingQueries($browser);
        $browser->request('GET', self::BASE);
        $this->assertResponseStatusCodeSame(404);

        foreach ($this->executedSql($browser) as $sql) {
            self::assertStringNotContainsString('copy_photo', $sql);
        }

        $this->post($browser, self::BASE . '/upload', [], ['photo' => $this->photo()]);
        $this->assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->photoCount());
    }

    public function testABackgroundUploadedPhotoIsAttachedByItsTokenAndLeavesTheStashAtOnce(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::OWNER);
        $token = $this->stashedPhoto();

        $this->post($browser, self::BASE . '/attach', ['photo_token' => $token, 'return' => self::RETURN], stream: true);

        $this->assertResponseIsSuccessful();
        $stream = $this->stream($browser);
        self::assertSame('replace', $stream->attr('action'));
        self::assertSame('copy-photos-' . self::ITEM, $stream->attr('target'));
        self::assertCount(1, $this->streamContent($browser)->filter('[data-testid="copy-photo"]'));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        self::assertSame(1, $this->photoCount());
        self::assertNull(self::getContainer()->get(PhotoStash::class)->restore($token, self::OWNER), 'The stash entry is let go at once');

        // Sent again (its answer got lost): no second photo, a calm note
        $this->post($browser, self::BASE . '/attach', ['photo_token' => $token], stream: true);
        $this->assertResponseIsSuccessful();
        self::assertSame(1, $this->photoCount());
        self::assertStringContainsString('no longer waiting', $this->streamContent($browser)->filter('[data-testid="copy-photos-error"]')->text());
    }

    public function testAnotherPlayersTokenAttachesNothing(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $token = $this->stashedPhoto(PlayerFixture::PLAYER_REGULAR);

        TestingLogin::asPlayer($browser, self::OWNER);
        $this->post($browser, self::BASE . '/attach', ['photo_token' => $token], stream: true);

        $this->assertResponseIsSuccessful();
        self::assertSame(0, $this->photoCount());
        self::assertNotNull(self::getContainer()->get(PhotoStash::class)->restore($token, PlayerFixture::PLAYER_REGULAR), 'Theirs, untouched');
    }

    public function testASeventhPhotoIsRefusedInsideTheSectionAndItsStashEntryLetGo(): void
    {
        $browser = $this->browser();
        $this->addPhotos(CopyPhotoLimits::MAX_PER_ITEM);
        TestingLogin::asPlayer($browser, self::OWNER);
        $token = $this->stashedPhoto();

        $this->post($browser, self::BASE . '/attach', ['photo_token' => $token], stream: true);

        $this->assertResponseStatusCodeSame(422);
        $content = $this->streamContent($browser);
        self::assertStringContainsString('6 photos already', $content->filter('[data-testid="copy-photos-error"]')->text());
        self::assertCount(0, $content->filter('[data-copy-photos-target="addTile"]'), 'No "Add photo" at 6');
        self::assertSame(CopyPhotoLimits::MAX_PER_ITEM, $this->photoCount());
        self::assertNull(self::getContainer()->get(PhotoStash::class)->restore($token, self::OWNER));
    }

    public function testWithoutJavaScriptAFileIsUploadedAndThePageComesBack(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::OWNER);

        $this->post($browser, self::BASE . '/upload', ['return' => self::RETURN], ['photo' => $this->photo()]);

        $this->assertResponseRedirects(self::RETURN, 303);
        self::assertSame(1, $this->photoCount());

        // A file that is no photo: back with the reason
        $this->post($browser, self::BASE . '/upload', [], ['photo' => new UploadedFile(ExifPhotos::file('plain text', 'txt'), 'notes.txt', null, null, true)]);
        $this->assertResponseRedirects(self::BASE, 303);
        $crawler = $browser->followRedirect();
        self::assertStringContainsString('could not be read as a photo', $crawler->text());
        self::assertSame(1, $this->photoCount());

        // Nothing chosen
        $this->post($browser, self::BASE . '/upload', []);
        $this->assertResponseRedirects(self::BASE, 303);
    }

    public function testTheSectionsScriptSendsAFileTheSameWayWhenTheBackgroundUploadCanNotWork(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::OWNER);

        $this->post($browser, self::BASE . '/upload', ['photo_metadata' => '{"broken'], ['photo' => $this->photo()], stream: true);

        $this->assertResponseIsSuccessful();
        self::assertSame(self::STREAM . '; charset=UTF-8', $browser->getResponse()->headers->get('Content-Type'));
        self::assertCount(1, $this->streamContent($browser)->filter('[data-testid="copy-photo"]'), 'A broken summary never stops the upload');
    }

    public function testMovingRemovingAndCaptioningAnswerStreamsOrRedirects(): void
    {
        $browser = $this->browser();
        [$a, $b] = $this->addPhotos(2);
        TestingLogin::asPlayer($browser, self::OWNER);

        // Stream: the section in its new order
        $this->post($browser, self::BASE . '/' . $b . '/move', ['direction' => 'left'], stream: true);
        $this->assertResponseIsSuccessful();
        self::assertSame([$b, $a], $this->streamContent($browser)->filter('[data-testid="copy-photo"]')->each(static fn (Crawler $photo): string => (string) $photo->attr('data-photo-id')));

        // Without JavaScript: 303 back
        $this->post($browser, self::BASE . '/' . $a . '/caption', ['caption' => 'Corner bent', 'return' => self::RETURN]);
        $this->assertResponseRedirects(self::RETURN, 303);
        self::assertSame('Corner bent', $this->database()->fetchOne('SELECT caption FROM copy_photo WHERE id = :id', ['id' => $a]));

        // A caption that can not be kept comes back in its field
        $tooLong = str_repeat('x', CopyPhotoLimits::CAPTION_MAX + 1);
        $this->post($browser, self::BASE . '/' . $a . '/caption', ['caption' => $tooLong], stream: true);
        $this->assertResponseStatusCodeSame(422);
        $field = $this->streamContent($browser)->filter('#copy-photo-caption-' . $a);
        self::assertSame($tooLong, $field->attr('value'));
        self::assertStringContainsString('is-invalid', (string) $field->attr('class'));
        self::assertSame('Corner bent', $this->database()->fetchOne('SELECT caption FROM copy_photo WHERE id = :id', ['id' => $a]));

        $this->post($browser, self::BASE . '/' . $b . '/remove', [], stream: true);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $this->streamContent($browser)->filter('[data-testid="copy-photo"]'));
        self::assertSame(1, $this->photoCount());
    }

    public function testAFormFromAnotherSiteChangesNothing(): void
    {
        $browser = $this->browser();
        [$photo] = $this->addPhotos(1);
        TestingLogin::asPlayer($browser, self::OWNER);

        $browser->request('POST', self::BASE . '/' . $photo . '/remove', ['_token' => 'csrf-token'], server: [
            'HTTP_ORIGIN' => 'https://evil.example',
            'HTTP_ACCEPT' => self::STREAM . ', text/html',
        ]);

        $this->assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->photoCount());
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, UploadedFile> $files
     */
    private function post(KernelBrowser $browser, string $url, array $fields, array $files = [], bool $stream = false): void
    {
        $server = ['HTTP_ORIGIN' => 'http://localhost'];

        if ($stream) {
            $server['HTTP_ACCEPT'] = self::STREAM . ', text/html, application/xhtml+xml';
        }

        $browser->request('POST', $url, ['_token' => 'csrf-token', ...$fields], $files, $server);
    }

    private function stream(KernelBrowser $browser): Crawler
    {
        self::assertStringStartsWith(self::STREAM, (string) $browser->getResponse()->headers->get('Content-Type'));
        $stream = new Crawler((string) $browser->getResponse()->getContent())->filter('turbo-stream');
        self::assertCount(1, $stream);

        return $stream;
    }

    private function streamContent(KernelBrowser $browser): Crawler
    {
        $template = $this->stream($browser)->filter('template');

        return new Crawler($template->html());
    }

    /**
     * @return list<string>
     */
    private function addPhotos(int $count): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $item = $entityManager->find(CollectionItem::class, self::ITEM);
        self::assertNotNull($item);
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $id = Uuid::uuid7();
            $name = CopyPhotoLimits::directoryOf(self::OWNER) . bin2hex(random_bytes(16));
            $entityManager->persist(new CopyPhoto($id, $item, $name . '.jpg', $name . '-thumb.jpg', $i, null, null, TestClock::now()));
            $ids[] = $id->toString();
        }

        $entityManager->flush();
        $entityManager->clear();

        return $ids;
    }

    /**
     * What the browser does: start a background upload, then PUT the photo where the presigned URL points
     */
    private function stashedPhoto(string $playerId = self::OWNER): string
    {
        $container = self::getContainer();
        $stash = $container->get(PhotoStash::class);
        $photo = ExifPhotos::jpeg(64, 48, null);
        $token = $stash->reserve($playerId, 'box.jpg', 'image/jpeg', strlen($photo), null);
        self::assertIsString($token);
        $container->get(Filesystem::class)->write($stash->objectKey($playerId, $token), $photo);

        return $token;
    }

    private function photo(): UploadedFile
    {
        return new UploadedFile(ExifPhotos::file(ExifPhotos::jpeg(64, 48, null)), 'box.jpg', 'image/jpeg', null, true);
    }

    private function photoCount(): int
    {
        $count = $this->database()->fetchOne('SELECT COUNT(*) FROM copy_photo WHERE collection_item_id = :item', ['item' => self::ITEM]);
        self::assertIsInt($count);

        return $count;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

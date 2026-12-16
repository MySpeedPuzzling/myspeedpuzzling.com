<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultPicture;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Message\AppendResultPhoto;
use SpeedPuzzling\Web\Message\ArrangeResultPhotos;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\ResultPicture\SharedPictures;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Entity\ResultPhoto;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What the picture editor sends (docs/features/result-picture.md): a finished picture the app takes back from a short-lived
 * address, and a new photo that joins the result - added at the end, never instead of another, only by whoever may edit it.
 */
final class ResultPictureUploadsTest extends WebTestCase
{
    private const string RESULT = PuzzleSolvingTimeFixture::TIME_08;
    private const string EDITOR = '/en/result/' . self::RESULT . '/picture';

    public function testAPictureGetsAnAddressForTheAppThatEnds(): void
    {
        $browser = $this->browser();

        self::assertSame(['url' => null], $this->send($browser, '/share', ['picture' => self::file(self::picture(1080, 1080))], token: 'forged'));
        self::assertResponseStatusCodeSame(403);

        // Only a picture of the editor's own shape: no page, no other size
        foreach (['<html><script>alert(1)</script></html>', self::picture(1079, 1080), self::picture(1080, 1921), "\xFF\xD8\xFFbroken"] as $content) {
            self::assertSame(['url' => null], $this->send($browser, '/share', ['picture' => self::file($content)]));
            self::assertResponseStatusCodeSame(422);
        }

        // What hides behind the picture does not come along
        $answer = $this->send($browser, '/share', ['picture' => self::file(self::picture(1080, 1920) . '<?php secret();')]);
        self::assertResponseIsSuccessful();
        $url = $answer['url'] ?? null;
        self::assertIsString($url);
        self::assertMatchesRegularExpression('#^/shared-picture/[0-9a-f]{32}/\d{10}/[0-9a-f]{32}\.jpg$#', $url, 'a path of this site, as the installed apps want it');

        // The apps fetch it without any sign-in
        $browser->getCookieJar()->clear();
        $browser->request('HEAD', $url);
        self::assertResponseIsSuccessful('the editor asks so before it hands the same picture over again');
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('image/jpeg', $browser->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('secret', $content);
        self::assertSame([1080, 1920], array_slice((array) getimagesizefromstring($content), 0, 2));

        // A longer life, another picture, another ending: not without our signature
        [, , $token, $expires, $end] = explode('/', $url);
        foreach ([[$token, (string) ((int) $expires + 3600), $end], [strrev($token), $expires, $end], [$token, $expires, str_replace('.jpg', '.png', $end)]] as $parts) {
            $browser->request('GET', '/shared-picture/' . implode('/', $parts));
            self::assertResponseStatusCodeSame(404);
        }

        // Over: the signature is right, the time is not
        $pictures = $browser->getContainer()->get(SharedPictures::class);
        $sign = new \ReflectionMethod($pictures, 'sign');
        $past = (string) ((int) $expires - SharedPictures::LIFETIME_SECONDS - 1);
        $signature = $sign->invoke($pictures, $token, $past, 'jpg');
        self::assertIsString($signature);
        self::assertNull($pictures->read($token, $past, $signature, 'jpg'));
    }

    public function testANewPhotoJoinsTheResultUpToFive(): void
    {
        $browser = $this->browser();
        $this->sql($browser, 'UPDATE puzzle_solving_time SET finished_puzzle_photo = NULL WHERE id = :id', ['id' => self::RESULT]);

        // Not a photo, not from our page: nothing happens
        self::assertSame(['kept' => false], $this->send($browser, '/photo', ['photo' => self::file(self::picture(60, 40))], ['photo_token' => str_repeat('f', 32)], token: 'forged'));
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['kept' => false], $this->send($browser, '/photo', ['photo' => self::file('no picture')], ['photo_token' => str_repeat('f', 32)]));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['kept' => false], $this->send($browser, '/photo', ['photo' => self::file(self::picture(60, 40))], ['photo_token' => '../../elsewhere']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->photos($browser));

        // The first becomes the cover, the others follow; sent twice it is there once
        foreach (['1', '2', '2', '3', '4', '5'] as $token) {
            self::assertSame(['kept' => true], $this->send($browser, '/photo', ['photo' => self::file(self::picture(60, 40))], ['photo_token' => str_repeat($token, 32)]));
        }

        $photos = $this->photos($browser);
        self::assertCount(ResultPhoto::MAX_PHOTOS, $photos);
        self::assertSame(array_map(static fn(int $token): string => str_repeat((string) $token, 32), range(1, 5)), array_map(static fn(string $path): string => substr(pathinfo($path, PATHINFO_FILENAME), -32), $photos));

        $storage = $browser->getContainer()->get(Filesystem::class);
        foreach ($photos as $path) {
            self::assertStringStartsWith('players/' . PlayerFixture::PLAYER_REGULAR . '/', $path);
            self::assertTrue($storage->fileExists($path));
        }

        // No sixth, and no file left behind
        self::assertSame(['kept' => false], $this->send($browser, '/photo', ['photo' => self::file(self::picture(60, 40))], ['photo_token' => str_repeat('6', 32)]));
        self::assertSame($photos, $this->photos($browser));
        self::assertFalse($storage->fileExists(str_replace(str_repeat('5', 32), str_repeat('6', 32), $photos[4])));

        // Nobody is told, nothing is shown to others that was not before
        self::assertSame(0, $this->howMany($browser, 'SELECT COUNT(*) FROM result_media WHERE puzzle_solving_time_id = :id AND photos_public'));

        // The editor opens with them
        $crawler = $browser->request('GET', self::EDITOR);
        $shown = json_decode((string) $crawler->filter('.rpe')->attr('data-result-picture-photos-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($shown);
        self::assertCount(5, $shown);
    }

    /**
     * Two photos at once: the second was already being stored when the first became the cover - both stay
     */
    public function testAPhotoNeverTakesThePlaceOfOneThatCameMeanwhile(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = NULL WHERE id = :id', ['id' => self::RESULT]);
        $loaded = $container->get(PuzzleSolvingTimeRepository::class)->get(self::RESULT);
        self::assertNull($loaded->finishedPuzzlePhoto);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'first.jpg' WHERE id = :id", ['id' => self::RESULT]);

        $container->get(MessageBusInterface::class)->dispatch(new AppendResultPhoto(self::RESULT, PlayerFixture::PLAYER_REGULAR, 'second.jpg', null));

        self::assertSame('first.jpg', $connection->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => self::RESULT]));
        self::assertSame(['second.jpg'], $connection->fetchFirstColumn('SELECT path FROM result_photo WHERE puzzle_solving_time_id = :id', ['id' => self::RESULT]));

        // Two at the same moment wait for each other, so the last free place is taken once
        self::assertSame(new AppendResultPhoto(strtoupper(self::RESULT), '', 'a.jpg', null)->lockKey(), new ArrangeResultPhotos(self::RESULT, '', [])->lockKey());
    }

    /**
     * Several photos are sent one after another: one that is no picture leaves no gap and stops no other
     */
    public function testAPhotoThatFailsInTheMiddleStopsNoOther(): void
    {
        $browser = $this->browser();
        $this->sql($browser, 'UPDATE puzzle_solving_time SET finished_puzzle_photo = NULL WHERE id = :id', ['id' => self::RESULT]);

        foreach (['1' => true, '2' => false, '3' => true] as $token => $good) {
            $answer = $this->send($browser, '/photo', ['photo' => self::file($good ? self::picture(60, 40) : 'no picture')], ['photo_token' => str_repeat((string) $token, 32)]);
            self::assertSame(['kept' => $good], $answer);
        }

        // The same photo again, good this time, comes behind the others
        $this->send($browser, '/photo', ['photo' => self::file(self::picture(60, 40))], ['photo_token' => str_repeat('2', 32)]);
        self::assertSame(['1', '3', '2'], array_map(static fn(string $path): string => substr(pathinfo($path, PATHINFO_FILENAME), -1), $this->photos($browser)));
    }

    public function testOnlyWhoeverMayEditTheResultAddsAPhoto(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $before = $this->photos($browser);
        $add = static fn() => $browser->request('POST', self::EDITOR . '/photo', ['_token' => 'csrf-token', 'photo_token' => str_repeat('a', 32)], ['photo' => self::file(self::picture(60, 40))], ['HTTP_ORIGIN' => 'http://localhost']);

        $add();
        self::assertResponseStatusCodeSame(404);
        $browser->request('POST', self::EDITOR . '/share', ['_token' => 'csrf-token'], ['picture' => self::file(self::picture(1080, 1080))], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(404);

        // An event's own result: its player makes a picture of it, its photos are not theirs to change
        $this->sql($browser, "UPDATE puzzle_solving_time SET created_via = 'event_import' WHERE id = :id", ['id' => self::RESULT]);
        $this->sql($browser, "UPDATE puzzle SET image = 'tests/box.jpg'", []);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $add();
        self::assertResponseStatusCodeSame(404);
        $crawler = $browser->request('GET', self::EDITOR);
        self::assertResponseIsSuccessful();
        self::assertSame('false', $crawler->filter('.rpe')->attr('data-result-picture-can-keep-value'));

        self::assertSame($before, $this->photos($browser));
    }

    private function browser(string $player = PlayerFixture::PLAYER_REGULAR): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }

    /**
     * @param array<string, UploadedFile> $files
     * @param array<string, string> $fields
     * @return array<mixed>
     */
    private function send(KernelBrowser $browser, string $path, array $files, array $fields = [], string $token = 'csrf-token'): array
    {
        $browser->request('POST', self::EDITOR . $path, ['_token' => $token, ...$fields], $files, ['HTTP_ORIGIN' => $token === 'forged' ? 'https://evil.example' : 'http://localhost']);
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return $answer;
    }

    /**
     * @return list<string> the cover first
     */
    private function photos(KernelBrowser $browser): array
    {
        $connection = $browser->getContainer()->get(Connection::class);
        $cover = $connection->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => self::RESULT]);
        /** @var list<string> $others */
        $others = $connection->fetchFirstColumn('SELECT path FROM result_photo WHERE puzzle_solving_time_id = :id ORDER BY position', ['id' => self::RESULT]);

        return is_string($cover) ? [$cover, ...$others] : $others;
    }

    private function howMany(KernelBrowser $browser, string $sql): int
    {
        $connection = $browser->getContainer()->get(Connection::class);
        $count = $connection->fetchOne($sql, ['id' => self::RESULT]);

        return is_numeric($count) ? (int) $count : -1;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function sql(KernelBrowser $browser, string $sql, array $parameters): void
    {
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement($sql, $parameters);
    }

    private static function file(string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'picture');
        file_put_contents($path, $content);

        return new UploadedFile($path, 'picture.jpg', 'image/jpeg', test: true);
    }

    private static function picture(int $width, int $height): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }
}

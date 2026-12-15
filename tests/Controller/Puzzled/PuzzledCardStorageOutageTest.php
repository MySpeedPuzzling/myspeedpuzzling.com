<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Puzzled;

use Doctrine\DBAL\Connection;
use Imagick;
use ImagickPixel;
use League\Flysystem\Config;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCards;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardUrls;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use SpeedPuzzling\Web\Tests\TestDouble\ToggleableFailingFilesystemAdapter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A Puzzled card asked for while object storage is down (through the real FailoverS3Adapter): the player gets a card,
 * nobody keeps it, and the first one drawn with its covers is the one that stays
 */
final class PuzzledCardStorageOutageTest extends WebTestCase
{
    public function testACardDrawnDuringAnOutageIsReplacedByACompleteOne(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $storage = $container->get('app.storage.s3_adapter');
        assert($storage instanceof ToggleableFailingFilesystemAdapter);
        $clock = $container->get('clock');
        assert($clock instanceof MockClock);

        $storage->write('puzzled-outage.jpg', self::jpeg(), new Config());
        $database->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => 'puzzled-outage.jpg', 'id' => PuzzleFixture::PUZZLE_500_03]);
        $ownerId = YearRecapSeeding::player($database, 'outage', name: 'Olga Outage');
        YearRecapSeeding::result($database, $ownerId, PuzzleFixture::PUZZLE_500_03, '2026-07-01 10:00:00');
        $url = self::ogCardUrl($ownerId);

        $storage->setFailing(true);
        $incomplete = self::card($browser, $url);
        self::assertStringContainsString('no-store', $incomplete['cacheControl']);
        self::assertStringNotContainsString('public', $incomplete['cacheControl']);

        // Asked again at once (the share step's prefetch, the app's download): not drawn again, still nothing to keep
        $storage->setFailing(false);
        self::assertSame($incomplete, self::card($browser, $url));

        $clock->sleep(PuzzledCards::INCOMPLETE_KEEP_SECONDS + 1);
        $complete = self::card($browser, $url);
        self::assertNotSame($incomplete['content'], $complete['content'], 'Drawn again, with its cover');
        self::assertStringContainsString('public', $complete['cacheControl']);
        self::assertStringContainsString('max-age=3600', $complete['cacheControl']);

        // Kept as ever: the next outage does not reach it
        $storage->setFailing(true);
        $clock->sleep(47 * 3600);
        self::assertSame($complete, self::card($browser, $url));
    }

    /**
     * @return array{content: string, cacheControl: string}
     */
    private static function card(KernelBrowser $browser, string $url): array
    {
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $response = $browser->getResponse();

        return ['content' => (string) $response->getContent(), 'cacheControl' => (string) $response->headers->get('Cache-Control')];
    }

    private static function ogCardUrl(string $ownerId): string
    {
        $container = self::getContainer();
        $container->get(EnsureYearRecap::class)->ensure($ownerId, 2026);
        $recap = $container->get(GetYearRecap::class)->forOwner($ownerId, 2026);
        self::assertNotNull($recap);

        return $container->get(PuzzledCardUrls::class)->forOwner($recap, $container->get(GetPlayerProfile::class)->byId($ownerId), 'en')['og'];
    }

    private static function jpeg(): string
    {
        $picture = new Imagick();
        $picture->newImage(300, 200, new ImagickPixel('#1f7a4d'));
        $picture->setImageFormat('jpeg');

        return $picture->getImageBlob();
    }
}

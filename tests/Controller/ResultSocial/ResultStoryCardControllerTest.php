<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStorySignature;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The story share card (docs/features/home-feed/phase-3-reactions-share.md "The story share card"): a 1080×1920 JPEG
 * of a public result, served by its signed URL without a session (the apps' share bridge downloads it without
 * cookies) - and nothing for a time that needs verification, a secret puzzle or a private owner, whatever the URL.
 */
final class ResultStoryCardControllerTest extends WebTestCase
{
    // PLAYER_WITH_FAVORITES's solo time - public owner
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    // PLAYER_PRIVATE's own solo time
    private const string PRIVATE_OWNERS_TIME = PuzzleSolvingTimeFixture::TIME_16;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testThePublicResultsCardIsAStorySizedJpeg(): void
    {
        $this->browser->request('GET', $this->url(self::TIME, 'en'));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        self::assertStringContainsString('noindex', (string) $this->browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('no-cache', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        $size = getimagesizefromstring((string) $this->browser->getResponse()->getContent());
        self::assertIsArray($size);
        self::assertSame([1080, 1920], [$size[0], $size[1]]);

        // A signature the server did not issue
        $this->browser->request('GET', '/en/result/' . self::TIME . '/story/ffffffffffffffffffffffffffffffff.jpg');
        self::assertResponseStatusCodeSame(404);

        // Signed per locale: the English signature does not open the Czech card
        $this->browser->request('GET', str_replace('/en/', '/cs/', $this->url(self::TIME, 'en')));
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('GET', $this->url(self::TIME, 'cs'));
        self::assertResponseIsSuccessful();
    }

    public function testATimeThatNeedsVerificationHasNoCard(): void
    {
        $this->database()->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => self::TIME]);

        $this->browser->request('GET', $this->url(self::TIME, 'en'));
        self::assertResponseStatusCodeSame(404);
    }

    public function testASecretPuzzleHasNoCard(): void
    {
        $this->database()->executeStatement(
            "UPDATE puzzle SET hide_until = " . TestClock::SQL_NOW . " + INTERVAL '5 days', approved = false WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id)",
            ['id' => self::TIME],
        );

        $this->browser->request('GET', $this->url(self::TIME, 'en'));
        self::assertResponseStatusCodeSame(404);
    }

    public function testAPrivateOwnerHasNoCard(): void
    {
        $this->browser->request('GET', $this->url(self::PRIVATE_OWNERS_TIME, 'en'));
        self::assertResponseStatusCodeSame(404);
    }

    private function url(string $timeId, string $locale): string
    {
        $signature = self::getContainer()->get(ResultStorySignature::class)->sign($timeId, $locale);

        return '/' . $locale . '/result/' . $timeId . '/story/' . $signature . '.jpg';
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class OrganizerGuideControllerTest extends WebTestCase
{
    public function testTheGuideAnswersWithItsMainHeadings(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/organizer-guide');

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('h1'));
        self::assertStringContainsString('Running competitions on MySpeedPuzzling', $crawler->filter('h1')->text());

        $chapters = implode("\n", $crawler->filter('h2')->each(static fn ($heading): string => $heading->text()));
        foreach (['Welcome', 'Set up your event', 'Online competitions', 'Live video and the studio', 'In-person competitions', 'Checklists', 'Glossary', 'Help'] as $chapter) {
            self::assertStringContainsString($chapter, $chapters);
        }

        self::assertSelectorExists('link[rel="canonical"][href$="/en/organizer-guide"]');
        self::assertSelectorExists('link[rel="alternate"][hreflang="en"]');
        self::assertSelectorExists('link[rel="alternate"][hreflang="x-default"]');
        self::assertSelectorExists('meta[name="description"]');

        foreach ($crawler->filter('img') as $image) {
            self::assertTrue($image instanceof \DOMElement && $image->hasAttribute('alt'), 'Every image has an alt text (empty for decoration)');
        }
    }

    /**
     * Images are served stale-while-revalidate by the service worker, so a changed screenshot must change its ?v=
     * (the first 8 characters of the file's SHA-1) or returning visitors keep the old picture.
     */
    public function testEveryScreenshotCarriesTheHashOfItsFile(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/organizer-guide');
        $content = (string) $browser->getResponse()->getContent();

        preg_match_all('~src="(/organizer-guide/img/[^"?]+)\?v=([0-9a-f]{8})"~', $content, $matches, PREG_SET_ORDER);
        self::assertGreaterThan(20, count($matches));

        $public = dirname(__DIR__, 2) . '/public';
        foreach ($matches as [, $path, $version]) {
            $hash = sha1_file($public . $path);
            self::assertIsString($hash, $path);
            self::assertSame(substr($hash, 0, 8), $version, sprintf('%s has a stale ?v=', $path));
        }
    }

    public function testEveryFileThePageReferencesExists(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/organizer-guide');
        $content = (string) $browser->getResponse()->getContent();

        preg_match_all('~(?:src|href)="(/organizer-guide/[^"?#]+)~', $content, $matches);
        self::assertGreaterThan(20, count(array_unique($matches[1])), 'The page references its screenshots and stylesheet');

        $public = dirname(__DIR__, 2) . '/public';
        foreach (array_unique($matches[1]) as $path) {
            self::assertFileExists($public . $path, sprintf('%s is referenced by the guide but missing under public/', $path));
        }
    }
}

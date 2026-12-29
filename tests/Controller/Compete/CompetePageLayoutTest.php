<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Hands the participant page with live video to the browser that measures it: tests/compete-layout.mjs - "Finished is
 * whole on the first screen" on every phone size, also after a reload in the middle of a run (docs/features/
 * online-competitions/venue-parts.md §2 "As built: hearing the hosts"). The test image has no browser, so the page is
 * written to var/compete-layout/ and .github/workflows/compete-layout.yml measures it on a runner with Chrome.
 */
final class CompetePageLayoutTest extends WebTestCase
{
    use LiveVideoTesting;

    public static function localeProvider(): \Generator
    {
        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            yield $locale => [$locale];
        }
    }

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    #[DataProvider('localeProvider')]
    public function testThePageIsHandedToTheBrowser(string $locale): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', $browser->getContainer()->get(UrlGeneratorInterface::class)->generate('compete_page', ['token' => OnlineRoundsFixture::TOKEN_ANONYMOUS, '_locale' => $locale]));
        self::assertResponseIsSuccessful();

        // What the browser measures is there: the row between the puzzle and the clock, Finished, the help
        self::assertCount(1, $crawler->filter('[data-compete-screen="running"] > .compete-puzzle + .compete-hosts + .compete-clock'));
        self::assertCount(1, $crawler->filter('[data-compete-screen="running"] > .compete-finish'));
        self::assertCount(1, $crawler->filter('dialog[data-hear-help] > .compete-hear__text'));

        $folder = dirname(__DIR__, 3) . '/var/compete-layout';

        if (!is_dir($folder)) {
            mkdir($folder, recursive: true);
        }

        self::assertNotFalse(file_put_contents("{$folder}/{$locale}.html", (string) $browser->getResponse()->getContent()));
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The places that belong to a tab, on its first screen (templates/_shortcuts.html.twig, docs/design-system/shortcuts.md).
 * The apps' new menu leaves these places out, so a place missing here could be reached from nowhere in the apps.
 */
final class ShortcutsTest extends WebTestCase
{
    private const array PLACES = [
        '/en/puzzle' => [
            'What next?' => '/en/what-to-solve-next',
            'Marketplace' => '/en/marketplace',
            'Scanning' => '/en/multiscan',
            'Brands' => '/en/puzzle/brands',
            'Puzzle artists' => '/en/puzzle/artists',
            'Improve puzzles' => '/en/puzzles-needing-improvement',
        ],
        '/en/puzzlers' => [
            'Events' => '/en/events',
            'Leaderboards' => '/en/msp-rating',
            'Compare' => '/en/compare',
            'Partner finder' => '/en/partner-finder',
            'Latest times' => '/en/recent-activity',
            'WJPC' => '/en/world-jigsaw-puzzle-championship',
            'All achievements' => '/en/achievements',
        ],
    ];

    public function testTheFirstScreenOfPuzzlesAndCommunityLeadsToTheirPlaces(): void
    {
        $browser = self::createClient();

        foreach (['web' => null, 'ios' => NativeChromeTest::ios('button', 'top-bar', 'search'), 'android' => NativeChromeTest::android('button', 'top-bar', 'search')] as $platform => $agent) {
            foreach (self::PLACES as $page => $places) {
                $crawler = $browser->request('GET', $page, server: $agent === null ? [] : ['HTTP_USER_AGENT' => $agent]);
                self::assertResponseIsSuccessful();

                self::assertSame($places, $this->places($crawler), "{$page} on {$platform}");
                self::assertCount(1, $crawler->filter('[data-testid="shortcuts"][aria-label]'));
                // The computer has them in its top bar, the stylesheet hides the row there
                self::assertCount($agent === null ? 1 : 0, $crawler->filter('.shortcuts--web'), "{$page} on {$platform}");
            }

            // The buttons beside the page's name are the computer's: never both
            $buttons = $browser->request('GET', '/en/puzzle', server: $agent === null ? [] : ['HTTP_USER_AGENT' => $agent])->filter('.puzzle-page-head .page-head-buttons .btn');
            self::assertCount($agent === null ? 1 : 0, $buttons->filter('.puzzle-picker-entry'), $platform);
        }
    }

    public function testACountryIsAPageOnTopInTheAppsAndTheSamePageOnTheWeb(): void
    {
        $browser = self::createClient();

        self::assertCount(1, $browser->request('GET', '/en/puzzlers?scope=cz')->filter('[data-testid="shortcuts"]'));
        self::assertCount(0, $browser->request('GET', '/en/puzzlers?scope=cz', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'top-bar', 'search')])->filter('[data-testid="shortcuts"]'));
    }

    /**
     * @return array<string, string>
     */
    private function places(Crawler $crawler): array
    {
        $places = [];

        foreach ($crawler->filter('[data-testid="shortcuts"] a') as $link) {
            self::assertInstanceOf(\DOMElement::class, $link);
            $places[trim($link->textContent)] = $link->getAttribute('href');
        }

        return $places;
    }
}

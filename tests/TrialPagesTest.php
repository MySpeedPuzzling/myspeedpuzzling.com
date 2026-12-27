<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Trial, never merged: pages with the test data, written to files for a look without a server */
final class TrialPagesTest extends WebTestCase
{
    public function testPages(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $out = dirname(__DIR__) . '/var/trial-pages';
        @mkdir($out, 0777, true);
        $pages = ['/en/hub', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01, '/en/puzzle', '/en/puzzle/brands', '/en/ladder', '/en/ladder/solo/500-pieces', '/en/records', '/en/msp-rating',
            '/en/puzzlers', '/en/puzzlers/all', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE, '/en/events', '/en/marketplace', '/en/membership', '/en/notifications', '/en/recent-activity',
            '/en/settings', '/en/settings/features', '/en/settings/security', '/en/edit-profile', '/en/achievements', '/en/how-xp-works', '/en/faq', '/en/what-to-solve-next', '/en/my-galleries', '/en/feature-requests', '/en/multiscan', '/en/add-puzzle', '/en/puzzle-add', '/en/stopwatch', '/en/puzzle-stopwatch'];
        $saved = [];

        foreach ($pages as $url) {
            $browser->request('GET', $url);
            $answer = $browser->getResponse();
            fwrite(STDERR, $answer->getStatusCode() . ' ' . $url . "\n");

            if ($answer->getStatusCode() === 200) {
                $name = trim((string) preg_replace('~[^a-z0-9]+~', '-', substr($url, 4, 24)), '-');
                file_put_contents($out . '/' . $name . '.html', (string) $answer->getContent());
                $saved[] = $name;
            }
        }

        self::assertGreaterThan(12, count($saved));
    }
}

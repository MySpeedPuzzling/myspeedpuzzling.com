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

    public function testAppPages(): void
    {
        $out = dirname(__DIR__) . '/var/trial-app';
        @mkdir($out, 0777, true);
        $ua = ['HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.4.0; build/1900; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button search]'];
        $browser = self::createClient(server: $ua);
        $handler = self::getContainer()->get(\SpeedPuzzling\Web\MessageHandler\BackfillFeedEventsHandler::class);

        for ($day = 0; $day < 40; $day++) {
            $handler(new \SpeedPuzzling\Web\Message\BackfillFeedEvents(self::getContainer()->get(\Psr\Clock\ClockInterface::class)->now()->modify('-' . $day . ' days')->format('Y-m-d')));
        }

        self::getContainer()->get('doctrine.orm.entity_manager')->flush();
        $save = static function (string $name, string $url, array $server = []) use ($browser, $out): string {
            $browser->request('GET', $url, server: $server);
            $html = (string) $browser->getResponse()->getContent();
            fwrite(STDERR, $browser->getResponse()->getStatusCode() . ' ' . $url . ' ' . strlen($html) . "\n");
            file_put_contents($out . '/' . $name . '.html', $html);

            return $html;
        };

        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE] as $i => $player) {
            TestingLogin::asPlayer($browser, $player);
            $html = $save('home' . $i, '/en/hub');

            if (preg_match('~class="hf-next"[^>]*data-url="([^"]+)"~', $html, $m) === 1) {
                $save('home' . $i . '-next', html_entity_decode($m[1]));
            }
        }

        $save('times', '/en/recent-activity');
        $save('profile', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);
        $save('calendar', '/en/events?view=calendar');
        $save('activity-calendar', '/en/activity-calendar/' . PlayerFixture::PLAYER_WITH_STRIPE);
        $save('form', '/en/edit-profile');
        $save('add', '/en/puzzle-add');
        $save('menu', '/native/en/more');
        $save('search', '/native/en/search?q=puzzle');
        $save('settings', '/en/settings');
        $save('settings-features', '/en/settings/features');
        $save('marketplace', '/en/marketplace');
        $save('puzzle', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        $save('window', '/en/lend/' . PuzzleFixture::PUZZLE_500_01 . '?context=detail', ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $save('window2', '/en/collections/' . PuzzleFixture::PUZZLE_500_01 . '/add?context=detail', ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertFileExists($out . '/form.html');
    }
}

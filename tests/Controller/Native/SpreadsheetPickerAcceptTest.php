<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\RankingData;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\WithRankingData;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Android app opens no file picker for an `accept` made of file extensions ("No apps can perform this action",
 * PlatformDetector::acceptExtensions()): there the spreadsheet fields carry none, everywhere else they do.
 */
final class SpreadsheetPickerAcceptTest extends WebTestCase
{
    use WithRankingData;

    private const string ANDROID_APP = 'MySpeedPuzzling Android/1.2.1; Hotwire Native Android; Turbo Native Android; bridge-components: [photo-camera]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)';
    private const string IOS_APP = 'MySpeedPuzzling iOS/1.2.1; Hotwire Native iOS; Turbo Native iOS; bridge-components: []; Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)';
    private const string ANDROID_CHROME = 'Mozilla/5.0 (Linux; Android 15; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';

    public function testOnlyTheAndroidAppGetsNoExtensionsInTheFilePicker(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $ranking = $this->rankingData()->ranking(RankingData::rules(needed: 2));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $pages = [
            '/en/import/new' => '.xlsx,.csv,.tsv',
            '/en/participants-sheet/' . CompetitionFixture::COMPETITION_WJPC_2024 => '.xlsx,.csv,.tsv,.txt',
            '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS . '/roster' => '.xlsx,.csv,.tsv,.txt',
            '/en/manage-ranking/' . $ranking . '/points' => '.xlsx,.csv,.tsv,.txt',
        ];

        foreach ($pages as $url => $extensions) {
            foreach ([self::ANDROID_APP => null, self::IOS_APP => $extensions, self::ANDROID_CHROME => $extensions] as $userAgent => $expected) {
                $crawler = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $userAgent]);
                self::assertResponseIsSuccessful($url);

                $inputs = $crawler->filter('input[type="file"]');
                self::assertCount(1, $inputs, $url);
                self::assertSame($expected, $inputs->attr('accept'), $url . ' ' . $userAgent);
            }
        }
    }
}

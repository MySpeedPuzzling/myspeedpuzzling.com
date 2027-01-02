<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A photo field's words in the apps are "Take a photo or pick one from your device". The Android app offers its camera only for
 * a field that accepts pictures (photo_field_attributes(), docs/features/result-photos.md "Camera on Android").
 */
final class PhotoFieldCameraTest extends WebTestCase
{
    private const string ANDROID_APP = 'MySpeedPuzzling Android/1.5.0; Hotwire Native Android; Turbo Native Android; bridge-components: [button photo-camera]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)';
    /** Its camera fails without a word while the app has no permission */
    private const string OLD_ANDROID_APP = 'MySpeedPuzzling Android/1.2.0; Hotwire Native Android; Turbo Native Android; bridge-components: [button]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)';
    private const string IOS_APP = 'MySpeedPuzzling iOS/1.5.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [photo-camera]; Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)';
    /** With accept it would open the system's picker, which has no camera */
    private const string ANDROID_CHROME = 'Mozilla/5.0 (Linux; Android 15; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';

    public function testOnlyAnAndroidAppWithAWorkingCameraIsToldToOfferIt(): void
    {
        $browser = $this->admin();
        $fields = [
            '/en/puzzle-add' => 'puzzle_add_form[puzzlePhoto]',
            '/en/finish-profile' => 'edit_profile_form[avatar]',
            '/en/add-puzzle-to-round/' . CompetitionRoundFixture::ROUND_WJPC_FINAL => 'round_puzzle_form[puzzlePhoto]',
        ];

        foreach ($fields as $address => $field) {
            foreach ([self::ANDROID_APP => 'image/*', self::OLD_ANDROID_APP => null, self::IOS_APP => null, self::ANDROID_CHROME => null] as $userAgent => $accept) {
                self::assertSame($accept, $this->acceptOf($browser, $address, $field, $userAgent), $address . ' ' . $userAgent);
            }
        }
    }

    public function testAnOnlineEventStaysAsItIs(): void
    {
        self::assertNull($this->acceptOf($this->admin(), '/en/add-puzzle-to-round/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'round_puzzle_form[puzzlePhoto]', self::ANDROID_APP));
    }

    public function testWhatAFieldAcceptsByItselfStays(): void
    {
        self::assertSame('image/jpeg,image/png,image/webp', $this->acceptOf($this->admin(), '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '/suggest-change?field=photo', 'propose_puzzle_changes_form[photo]', self::ANDROID_APP));
    }

    private function admin(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        return $browser;
    }

    private function acceptOf(KernelBrowser $browser, string $address, string $field, string $userAgent): null|string
    {
        $page = $browser->request('GET', $address, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful($address);
        $input = $page->filter('input[type="file"][name="' . $field . '"]');
        self::assertCount(1, $input, $address);

        return $input->attr('accept');
    }
}

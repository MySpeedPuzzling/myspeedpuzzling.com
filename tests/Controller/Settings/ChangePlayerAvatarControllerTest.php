<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Settings;

use Imagick;
use ImagickDraw;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\PlayerAvatarStorage;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * "Save photo" on Edit profile (docs/features/settings.md "The photo"): the photo alone is saved, always as a small JPEG
 */
final class ChangePlayerAvatarControllerTest extends WebTestCase
{
    public function testThePhotoIsSavedAndNothingElseChanges(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();
        // Save and Cancel stay in view under the photo, the × and Cancel both close
        self::assertSelectorExists('[data-testid="photo-position"] .modal-dialog-scrollable .modal-footer [data-testid="photo-save"][type="button"]');
        self::assertSelectorCount(2, '[data-testid="photo-position"] [data-bs-dismiss="modal"][data-profile-photo-target="cancel"]');
        $page = $crawler->filter('[data-controller~="profile-photo"]');
        $before = $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        [$name, $city, $bio] = [$before->name, $before->city, $before->bio];

        $this->send($browser, (string) $page->attr('data-profile-photo-token-value'), $this->picture('png', 1200, 1600));

        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertTrue($answer['saved']);

        $player = $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($player->avatar);
        self::assertStringStartsWith('avatars/' . PlayerFixture::PLAYER_REGULAR . '-', $player->avatar);
        self::assertStringEndsWith('.jpg', $player->avatar);
        self::assertIsString($answer['picture']);
        self::assertStringContainsString($player->avatar, $answer['picture']);
        self::assertSame([$name, $city, $bio], [$player->name, $player->city, $player->bio]);

        $stored = new Imagick();
        $stored->readImageBlob($browser->getContainer()->get(Filesystem::class)->read($player->avatar));
        self::assertSame('JPEG', $stored->getImageFormat());
        self::assertSame([600, PlayerAvatarStorage::MAX_SIZE], [$stored->getImageWidth(), $stored->getImageHeight()]);
    }

    public function testWhatIsNoPhotoIsRefusedWithWords(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $token = (string) $browser->request('GET', '/en/edit-profile')->filter('[data-controller~="profile-photo"]')->attr('data-profile-photo-token-value');

        $broken = $this->file('jpg');
        // Says it is a JPEG, its pictures part is missing
        file_put_contents($broken, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00");
        $text = $this->file('jpg');
        file_put_contents($text, 'not a photo');

        foreach ([$broken, $text, null] as $file) {
            $this->send($browser, $token, $file);
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString('Please try another one.', (string) $browser->getResponse()->getContent());
        }

        // Another site's form
        $this->send($browser, 'nothing', $this->picture('png', 20, 20));
        self::assertResponseStatusCodeSame(403);

        self::assertNull($browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR)->avatar);
    }

    public function testWithoutAScriptThePhotoGoesWithTheProfile(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $form = $browser->request('GET', '/en/edit-profile')->filter('form[name="edit_profile_form"]')->form(['edit_profile_form[city]' => 'Ostrava']);
        $values = $form->getPhpValues();

        $broken = $this->file('jpg');
        file_put_contents($broken, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00");
        $browser->request('POST', $form->getUri(), $values, ['edit_profile_form' => ['avatar' => new UploadedFile($broken, 'me.jpg', 'image/jpeg', null, true)]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.set-photo', 'Please try another one.');
        self::assertInputValueSame('edit_profile_form[city]', 'Ostrava');

        $browser->request('POST', $form->getUri(), $values, ['edit_profile_form' => ['avatar' => new UploadedFile($this->picture('webp', 1000, 1000), 'me.webp', 'image/webp', null, true)]]);
        self::assertResponseRedirects('/en/edit-profile');
        $player = $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertStringEndsWith('.jpg', (string) $player->avatar);
        self::assertSame('Ostrava', $player->city);
    }

    public function testAGuestIsSentToSignIn(): void
    {
        $browser = self::createClient();
        $this->send($browser, 'nothing', null);

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    private function send(KernelBrowser $browser, string $token, null|string $file): void
    {
        $browser->request(
            'POST',
            '/en/profile-photo',
            ['_token' => $token],
            $file === null ? [] : ['photo' => new UploadedFile($file, 'photo.jpg', 'image/jpeg', null, true)],
            ['HTTP_ACCEPT' => 'application/json'],
        );
    }

    private function picture(string $format, int $width, int $height): string
    {
        $imagick = new Imagick();
        $imagick->newImage($width, $height, '#9ad0f5');
        $draw = new ImagickDraw();
        $draw->setFillColor('#f2c14e');
        $draw->circle($width / 2, $height / 2, $width / 2, $height / 4);
        $imagick->drawImage($draw);
        $imagick->setImageFormat($format);
        $file = $this->file($format);
        $imagick->writeImage("$format:$file");

        return $file;
    }

    private function file(string $extension): string
    {
        $file = tempnam(sys_get_temp_dir(), 'avatar-' . $extension);
        self::assertIsString($file);

        return $file;
    }
}

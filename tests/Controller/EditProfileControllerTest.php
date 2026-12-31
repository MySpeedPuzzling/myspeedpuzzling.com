<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Settings → Edit profile (docs/features/settings.md) and the credential rows on Settings → Sign-in and security.
 */
final class EditProfileControllerTest extends WebTestCase
{
    public function testAccountGetsTheCredentialRows(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedNativeAccount($browser);
        $browser->loginUser($userAccount, 'main');

        $crawler = $browser->request('GET', '/en/settings/security');

        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('a[href$="/edit-profile/change-password"]'));
        self::assertCount(1, $crawler->filter('a[href$="/edit-profile/change-email"]'));
        self::assertCount(1, $crawler->filter('a[href$="/account/recent-activity"]'));

        self::assertStringContainsString($userAccount->email, $crawler->filter('[data-testid="settings-email"]')->text());
    }

    /**
     * The apps' own Back asks before typed text is lost (native-chrome.md "Back over unsaved text"): only in a shell that
     * can, an installed app without the component and the web get no controller of it
     */
    public function testOnlyAnAppThatCanHoldItsBackIsAskedTo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $app = 'MySpeedPuzzling Android; Hotwire Native Android; Turbo Native Android; bridge-components: [%s]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)';

        foreach (['Mozilla/5.0' => 0, sprintf($app, 'button top-bar') => 0, sprintf($app, 'button leave-guard') => 1] as $userAgent => $guards) {
            $crawler = $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => $userAgent]);

            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('[data-controller~="profile-form"]'));
            self::assertCount($guards, $crawler->filter('[data-controller~="profile-form"][data-controller~="native-leave-guard"]'), $userAgent);
            // The one of every page, for what is open over it ("Back closes what is open")
            self::assertCount($guards, $crawler->filter('[data-native-leave-guard-windows-value="true"]'), $userAgent);
        }
    }

    /**
     * Longer than its column is a mistake at the field, never an error page - and what was typed stays
     */
    #[TestWith(['/en/edit-profile'])]
    #[TestWith(['/en/finish-profile'])]
    public function testATextLongerThanItsColumnIsRefusedAtItsField(string $address): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $form = $browser->request('GET', $address)->filter('form[name="edit_profile_form"]')->form();
        $tooLong = array_fill_keys(['name', 'city', 'facebook', 'instagram', 'twitch'], str_repeat('é', 256));

        foreach ($tooLong as $field => $text) {
            $form['edit_profile_form[' . $field . ']'] = $text;
        }

        $bio = str_repeat('About me. ', 200);
        $form['edit_profile_form[bio]'] = $bio;
        $crawler = $browser->submit($form);

        self::assertResponseStatusCodeSame(422);

        foreach ($tooLong as $field => $text) {
            self::assertSame('Use at most 255 characters.', $crawler->filter('#edit_profile_form_' . $field . '_error1')->text(), $field);
            self::assertSame($text, $crawler->filter('#edit_profile_form_' . $field)->attr('value'), $field);
        }

        self::assertSame(trim($bio), trim($crawler->filter('#edit_profile_form_bio')->text(normalizeWhitespace: false)));
    }

    public function testATextAsLongAsItsColumnIsSaved(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $form = $browser->request('GET', '/en/edit-profile')->filter('form[name="edit_profile_form"]')->form();
        $texts = array_fill_keys(['name', 'city', 'facebook', 'instagram', 'twitch'], str_repeat('é', 255));

        foreach ($texts as $field => $text) {
            $form['edit_profile_form[' . $field . ']'] = $text;
        }

        $browser->submit($form);

        self::assertResponseRedirects();

        $crawler = $browser->request('GET', '/en/edit-profile');

        foreach ($texts as $field => $text) {
            self::assertSame($text, $crawler->filter('#edit_profile_form_' . $field)->attr('value'), $field);
        }
    }

    /**
     * Year of birth (docs/features/player-birth-year.md): a plain select of the allowed years, newest first (the suite's
     * clock stands in 2026, so 2013 down to 1920), saved with the profile and removed by choosing "Not given"
     */
    public function testTheYearOfBirthIsChosenAndRemoved(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();

        $select = $crawler->filter('select[name="edit_profile_form[birthYear]"]');
        self::assertCount(1, $select);
        self::assertSame('bday-year', $select->attr('autocomplete'));
        $values = $select->filter('option')->each(static fn ($option): string => (string) $option->attr('value'));
        self::assertSame(['', '2013'], array_slice($values, 0, 2));
        self::assertSame('1920', end($values));
        self::assertNotContains('2014', $values);

        $form = $crawler->filter('form[name="edit_profile_form"]')->form();
        $browser->submit($form, ['edit_profile_form[birthYear]' => '1985']);
        self::assertResponseRedirects();

        $player = $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertSame(1985, $player->birthYear);

        $crawler = $browser->request('GET', '/en/edit-profile');
        self::assertSame('1985', $crawler->filter('select[name="edit_profile_form[birthYear]"] option[selected]')->attr('value'));

        $form = $crawler->filter('form[name="edit_profile_form"]')->form();
        $browser->submit($form, ['edit_profile_form[birthYear]' => '']);
        self::assertResponseRedirects();

        $player = $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertNull($player->birthYear);
    }

    /**
     * A stored time zone the list does not have (any more), or not yet: the page opens with it chosen, saving another
     * field keeps it, and only choosing none takes it away (docs/features/player-timezone.md)
     */
    public function testAStoredTimeZoneTheListDoesNotHaveSurvivesSavingAnotherField(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $database = $browser->getContainer()->get(Connection::class);
        $stored = static fn (): mixed => $database->fetchOne('SELECT timezone FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);

        foreach (['Nowhere/Gone' => 'Nowhere/Gone', 'America/Coyhaique' => TimezoneIdentifier::known('America/Coyhaique')] as $zone => $shown) {
            $database->executeStatement('UPDATE player SET timezone = :zone WHERE id = :id', ['zone' => $zone, 'id' => PlayerFixture::PLAYER_REGULAR]);

            $crawler = $browser->request('GET', '/en/edit-profile');
            self::assertResponseIsSuccessful();
            self::assertSame($shown, $crawler->filter('select[name="edit_profile_form[timezone]"] option[selected]')->attr('value'));

            $browser->submit($crawler->filter('form[name="edit_profile_form"]')->form(), ['edit_profile_form[city]' => 'Another city']);
            self::assertResponseRedirects();
            self::assertSame($zone, $stored());
        }

        $crawler = $browser->request('GET', '/en/edit-profile');
        $browser->submit($crawler->filter('form[name="edit_profile_form"]')->form(), ['edit_profile_form[timezone]' => '']);
        self::assertResponseRedirects();
        self::assertNull($stored());
    }

    /**
     * Fixture players carry auth0|... ids - accounts imported from Auth0. Their
     * settings page must render just the same.
     */
    public function testImportedAuth0AccountGetsTheSameRows(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/settings/security');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href$="/edit-profile/change-email"]'));
        self::assertCount(1, $crawler->filter('a[href$="/account/recent-activity"]'));
    }

    /**
     * user_account.email is the single source of truth and the verified change-e-mail flow
     * (current password + link to the new inbox) is the only way to change it: the profile
     * form has no e-mail field any more, and smuggling one in changes nothing.
     */
    public function testProfileFormHasNoEmailFieldAndIgnoresASmuggledOne(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedNativeAccount($browser);
        $originalEmail = $userAccount->email;
        $browser->loginUser($userAccount, 'main');

        $crawler = $browser->request('GET', '/en/edit-profile');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name="edit_profile_form[email]"]'));

        $form = $crawler->filter('form[name="edit_profile_form"]')->form();
        $formValues = $form->getPhpValues()['edit_profile_form'] ?? null;
        self::assertIsArray($formValues);
        $formValues['name'] = 'Renamed Puzzler';
        $formValues['email'] = 'hijacked@example.com';

        $browser->request('POST', '/en/edit-profile', ['edit_profile_form' => $formValues]);

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $reloadedAccount = $entityManager->getRepository(UserAccount::class)->findOneBy(['userId' => $userAccount->userId]);
        self::assertNotNull($reloadedAccount);
        self::assertSame($originalEmail, $reloadedAccount->email);
    }

    public function testAnSvgAvatarIsRefused(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedNativeAccount($browser);
        $browser->loginUser($userAccount, 'main');

        $crawler = $browser->request('GET', '/en/edit-profile');
        $form = $crawler->filter('form[name="edit_profile_form"]')->form();
        $formValues = $form->getPhpValues()['edit_profile_form'] ?? null;
        self::assertIsArray($formValues);

        $svg = tempnam(sys_get_temp_dir(), 'avatar');
        self::assertIsString($svg);
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>');

        $browser->request(
            'POST',
            '/en/edit-profile',
            ['edit_profile_form' => $formValues],
            ['edit_profile_form' => ['avatar' => new UploadedFile($svg, 'avatar.svg', 'image/svg+xml', null, true)]],
        );

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="edit_profile_form"]', 'Supported are: jpg, jpeg, gif, png, webp, heic, heif, avif');

        $player = $browser->getContainer()->get(PlayerRepository::class)->findByUserId($userAccount->userId);
        self::assertNotNull($player);
        self::assertNull($player->avatar);
    }

    public function testResultEmailsSwitchIsSavedWithTheMessagingSettings(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/notification-settings/puzzling');

        $form = $crawler->filter('form[name="notification_topic"]')->form();
        $resultEmailsField = $form['notification_topic[resultEmailsEnabled]'];
        assert($resultEmailsField instanceof ChoiceFormField);
        self::assertSame('1', $resultEmailsField->getValue(), 'On by default');
        $resultEmailsField->untick();
        $browser->submit($form);

        self::assertResponseRedirects();

        $player = $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->resultEmailsEnabled);
        // It is neither the newsletter nor the chat digest
        self::assertTrue($player->newsletterEnabled);
        self::assertTrue($player->emailNotificationsEnabled);
    }

    public function testPartnerFinderEmailsSwitchIsSavedWithTheMessagingSettings(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/notification-settings/puzzlers');

        $form = $crawler->filter('form[name="notification_topic"]')->form();
        $field = $form['notification_topic[partnerFinderEmails]'];
        assert($field instanceof ChoiceFormField);
        self::assertSame('1', $field->getValue(), 'On by default');
        $field->untick();
        $browser->submit($form);

        self::assertResponseRedirects();

        $player = $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->partnerFinderEmails);
        self::assertTrue($player->resultEmailsEnabled);
        self::assertTrue($player->emailNotificationsEnabled);
    }

    private function seedNativeAccount(KernelBrowser $browser): UserAccount
    {
        $email = sprintf('editprofile+%s@example.com', bin2hex(random_bytes(4)));
        $userId = 'msp|' . bin2hex(random_bytes(4));

        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());
        $userAccount->changePassword(password_hash('a-properly-long-passphrase', PASSWORD_ARGON2ID));

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->persist(
            new Player(Uuid::uuid7(), 'EDPR' . bin2hex(random_bytes(2)), $userId, null, TestClock::now()),
        );
        $entityManager->flush();

        return $userAccount;
    }
}

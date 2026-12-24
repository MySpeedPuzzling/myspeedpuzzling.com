<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class FinishProfileControllerTest extends WebTestCase
{
    public function testAnonymousUserIsSentToSignIn(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/finish-profile');

        self::assertResponseRedirects();
    }

    public function testSavingTheProfileLeadsToTheHub(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/finish-profile');
        self::assertResponseIsSuccessful();
        self::assertSame('You can leave anything empty', $crawler->filter('.field-legend')->text());
        self::assertCount(0, $crawler->filter('.field-star, .field-optional'));

        $form = $crawler->selectButton('Save')->form();
        $browser->submit($form, [
            $form->getName() . '[name]' => 'Renamed Puzzler',
            $form->getName() . '[country]' => 'cz',
        ]);

        self::assertResponseRedirects('/en/hub');

        $player = $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertSame('Renamed Puzzler', $player->name);
        self::assertSame('cz', $player->country);
    }

    public function testAnUnreadablePhotoIsSaidAndNothingIsSaved(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $form = $browser->request('GET', '/en/finish-profile')->selectButton('Save')->form();
        $broken = tempnam(sys_get_temp_dir(), 'avatar');
        self::assertIsString($broken);
        // Says it is a JPEG, its picture is missing
        file_put_contents($broken, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00");
        $values = $form->getPhpValues();
        self::assertIsArray($values[$form->getName()]);
        $values[$form->getName()]['name'] = 'Renamed Puzzler';
        $browser->request('POST', $form->getUri(), $values, [
            $form->getName() => ['avatar' => new UploadedFile($broken, 'me.jpg', 'image/jpeg', null, true)],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Please try another one.');
        self::assertSelectorTextContains('.form-end-wrong', 'One field needs another look.');
        self::assertNotSame('Renamed Puzzler', $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR)->name);
    }

    public function testNationalityAndTimezoneAreAskedUpFront(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/finish-profile');
        self::assertResponseIsSuccessful();

        self::assertCount(0, $crawler->filter('details select#timezone'));
        self::assertCount(1, $crawler->filter('.timezone-field select#timezone'));
        self::assertCount(0, $crawler->filter('details .country-field'));

        // Codes as values (the guess picks one) and a flag for every country
        $czechia = $crawler->filter('.country-field select option[value="cz"]');
        self::assertGreaterThanOrEqual(1, $czechia->count());
        self::assertSame('cz', $czechia->first()->attr('data-flag'));
        self::assertSame('Czechia', $czechia->first()->attr('data-alias'));
    }

    public function testTheCountryIsGuessedOnlyWhileNoneIsSaved(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/finish-profile');
        self::assertSame('', $crawler->filter('.country-field')->attr('data-profile-country-saved-zone-value') ?? '');
        // A saved country: nothing to guess, so no zone map in the page
        self::assertSame('[]', $crawler->filter('.country-field')->attr('data-profile-country-zone-countries-value'));

        $container = $browser->getContainer();
        $player = $container->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        $player->changeProfile(
            name: $player->name,
            city: $player->city,
            country: null,
            avatar: $player->avatar,
            bio: $player->bio,
            facebook: $player->facebook,
            instagram: $player->instagram,
            twitch: $player->twitch,
        );
        $player->changeTimezone('Europe/Prague');
        $container->get(EntityManagerInterface::class)->flush();

        $crawler = $browser->request('GET', '/en/finish-profile');
        $field = $crawler->filter('.country-field');
        self::assertSame('Europe/Prague', $field->attr('data-profile-country-saved-zone-value'));

        $zoneCountries = json_decode((string) $field->attr('data-profile-country-zone-countries-value'), true);
        self::assertIsArray($zoneCountries);
        self::assertSame('cz', $zoneCountries['Europe/Prague'] ?? null);
        self::assertSame('in', $zoneCountries['Asia/Calcutta'] ?? null);
    }

    /**
     * We do not ask for age at sign-up (privacy policy, section 20): the year lives in Edit profile only, and saving
     * this page must not wipe one given there
     */
    public function testTheYearOfBirthIsNotAskedAndStaysAsItWas(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $container = $browser->getContainer();
        $player = $container->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        $player->changeBirthYear(1985, new \DateTimeImmutable('2026-10-14'));
        $container->get(EntityManagerInterface::class)->flush();

        $crawler = $browser->request('GET', '/en/finish-profile');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[name$="[birthYear]"]'));

        $form = $crawler->selectButton('Save')->form();
        $browser->submit($form, [
            $form->getName() . '[name]' => 'Renamed Puzzler',
        ]);
        self::assertResponseRedirects('/en/hub');

        $player = $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertSame(1985, $player->birthYear);
    }
}

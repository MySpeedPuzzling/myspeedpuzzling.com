<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\DataImport;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\DataImport\ImportEmailsUnsubscribeUrl;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * `player.import_emails` (docs/features/data-import/adding.md "Telling the player"): on by default, switched in the
 * Notification settings where the other e-mail switches live, and by the e-mail's signed one-click unsubscribe.
 */
final class ImportEmailsSwitchTest extends WebTestCase
{
    use OneThingPageAssertions;

    public function testTheSwitchIsSavedWithTheMessagingSettings(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/notification-settings');

        $form = $crawler->filter('form[name="notification_settings_email"]')->form();
        $field = $form['notification_settings_email[importEmails]'];
        assert($field instanceof ChoiceFormField);
        self::assertSame('1', $field->getValue(), 'On by default');
        $field->untick();
        $browser->submit($form);

        self::assertResponseRedirects();

        $player = $browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->importEmails);
        // Nothing else moved
        self::assertTrue($player->listingRequestEmails);
        self::assertTrue($player->resultEmailsEnabled);
    }

    public function testTheSignedLinkUnsubscribesOnlyOnPost(): void
    {
        $browser = self::createClient();
        $url = $browser->getContainer()->get(ImportEmailsUnsubscribeUrl::class)->forPlayer(PlayerFixture::PLAYER_REGULAR, 'en');

        // A mail scanner opening the link changes nothing
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="import-emails-unsubscribe-form"]');
        self::assertSaysOneThing($browser->getCrawler(), null, 'Stop import e-mails?', $url);
        self::assertTrue($browser->getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR)->importEmails);

        // The mail client's one-click POST (RFC 8058): a plain 200, no redirect
        $browser->request('POST', $url, ['List-Unsubscribe' => 'One-Click']);
        self::assertResponseIsSuccessful();
        self::assertFalse($browser->getContainer()->get(Connection::class)->fetchOne('SELECT import_emails FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]));

        $browser->request('GET', $url);
        self::assertSaysOneThing($browser->getCrawler(), 'import-emails-unsubscribed', 'No more import e-mails', '/');

        // Without the signature nobody switches anybody's e-mails off
        $browser->request('POST', '/en/import-emails/unsubscribe/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseStatusCodeSame(404);
    }
}

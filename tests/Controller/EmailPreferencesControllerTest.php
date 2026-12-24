<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\NewsletterTokenSigner;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\FixedXpLaunchReadiness;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\EmailNotificationFrequency;
use SpeedPuzzling\Web\Value\NewsletterAudience;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

final class EmailPreferencesControllerTest extends WebTestCase
{
    public function testPageLoadsWithValidToken(): void
    {
        $browser = self::createClient();
        $token = $this->preferencesToken();

        $browser->request('GET', '/en/email-preferences/' . $token);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            PlayerFixture::PLAYER_REGULAR_EMAIL,
            (string) $browser->getResponse()->getContent(),
        );

        // Anonymous page reached from e-mail links: no session cookie (#164),
        // and personal data behind a capability URL must never be shared-cached
        self::assertSame([], $browser->getResponse()->headers->getCookies());
        $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
    }

    public function testGarbageTokenShowsInvalidTokenPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/email-preferences/not-a-token');

        self::assertResponseStatusCodeSame(404);
    }

    public function testUnsubscribeTokenIsRejected(): void
    {
        $browser = self::createClient();
        $token = $this->tokenSigner()->generateUnsubscribeToken(
            NewsletterAudience::Player,
            PlayerFixture::PLAYER_REGULAR,
            PlayerFixture::PLAYER_REGULAR_EMAIL,
        );

        $browser->request('GET', '/en/email-preferences/' . $token);

        self::assertResponseStatusCodeSame(404);
    }

    public function testGuestAudienceTokenIsRejected(): void
    {
        $browser = self::createClient();
        $token = $this->tokenSigner()->generatePreferencesToken(
            NewsletterAudience::Guest,
            PlayerFixture::PLAYER_REGULAR,
            PlayerFixture::PLAYER_REGULAR_EMAIL,
        );

        $browser->request('GET', '/en/email-preferences/' . $token);

        self::assertResponseStatusCodeSame(404);
    }

    public function testTokenDiesWhenEmailNoLongerMatches(): void
    {
        $browser = self::createClient();

        // Signed for the address the player had when the e-mail was sent
        $token = $this->tokenSigner()->generatePreferencesToken(
            NewsletterAudience::Player,
            PlayerFixture::PLAYER_REGULAR,
            'previous-address@example.com',
        );

        $browser->request('GET', '/en/email-preferences/' . $token);

        self::assertResponseStatusCodeSame(404);
    }

    public function testSavingUpdatesPreferences(): void
    {
        $browser = self::createClient();
        $token = $this->preferencesToken();

        $crawler = $browser->request('GET', '/en/email-preferences/' . $token);

        $form = $crawler->selectButton('Save my preferences')->form();
        $newsletterField = $form['newsletter_enabled'];
        assert($newsletterField instanceof ChoiceFormField);
        $newsletterField->untick();
        $frequencyField = $form['email_notification_frequency'];
        assert($frequencyField instanceof ChoiceFormField);
        $frequencyField->select('1_week');
        $browser->submit($form);

        self::assertResponseRedirects('/en/email-preferences/' . $token . '?saved=1');

        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->newsletterEnabled);
        self::assertTrue($player->emailNotificationsEnabled);
        self::assertSame(EmailNotificationFrequency::OneWeek, $player->emailNotificationFrequency);
        self::assertTrue($player->resultEmailsEnabled, 'An untouched switch stays on');

        // Following the redirect shows the success confirmation
        $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('notice is-done', (string) $browser->getResponse()->getContent());
    }

    public function testResultEmailsHaveTheirOwnSwitch(): void
    {
        $browser = self::createClient();
        $token = $this->preferencesToken();

        $crawler = $browser->request('GET', '/en/email-preferences/' . $token);

        $form = $crawler->selectButton('Save my preferences')->form();
        $resultEmailsField = $form['result_emails_enabled'];
        assert($resultEmailsField instanceof ChoiceFormField);
        self::assertSame('1', $resultEmailsField->getValue(), 'On by default');
        $resultEmailsField->untick();
        $browser->submit($form);

        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($player->resultEmailsEnabled);
        self::assertTrue($player->newsletterEnabled);
        self::assertTrue($player->emailNotificationsEnabled);
    }

    public function testTheActivityEmailHasItsOwnFrequencyOnceTheLaunchSwitchShowsIt(): void
    {
        // Before the XP launch (the switch off): only admins see progression
        FixedXpLaunchReadiness::$ready = false;
        $browser = self::createClient();

        // A player: the switch follows the XP launch switch (off here) - not on the page, saving keeps the value
        $crawler = $browser->request('GET', '/en/email-preferences/' . $this->preferencesToken());
        self::assertCount(0, $crawler->filter('select[name="content_digest_frequency"]'));

        // An admin sees it before the launch: weekly, every two weeks, monthly, off - no "daily"
        $adminToken = $this->tokenSigner()->generatePreferencesToken(NewsletterAudience::Player, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_ADMIN_EMAIL);
        $crawler = $browser->request('GET', '/en/email-preferences/' . $adminToken);
        self::assertSame(
            ['weekly', 'every_two_weeks', 'monthly', 'off'],
            $crawler->filter('select[name="content_digest_frequency"] option')->each(static fn ($option): string => (string) $option->attr('value')),
        );

        $form = $crawler->selectButton('Save my preferences')->form();
        $frequencyField = $form['content_digest_frequency'];
        assert($frequencyField instanceof ChoiceFormField);
        $frequencyField->select('monthly');
        $browser->submit($form);

        $admin = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_ADMIN);
        self::assertSame(ContentDigestFrequency::Monthly, $admin->contentDigestFrequency);
        self::assertTrue($admin->emailNotificationsEnabled, 'The unread-messages digest is a separate switch');
    }

    public function testSavingWithInvalidTokenIsRejected(): void
    {
        $browser = self::createClient();

        $browser->request('POST', '/en/email-preferences/not-a-token/save', [
            '_token' => 'csrf-token',
            'newsletter_enabled' => '1',
        ], [], [
            'HTTP_ORIGIN' => 'http://localhost',
        ]);

        self::assertResponseStatusCodeSame(404);
    }

    public function testSavingWithoutValidCsrfChangesNothing(): void
    {
        $browser = self::createClient();
        $token = $this->preferencesToken();

        // No Origin/Referer header and no double-submit cookie: stateless CSRF fails
        $browser->request('POST', '/en/email-preferences/' . $token . '/save', [
            '_token' => 'forged',
        ]);

        self::assertResponseRedirects('/en/email-preferences/' . $token);

        $player = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR);
        self::assertTrue($player->newsletterEnabled);
    }

    private function preferencesToken(): string
    {
        return $this->tokenSigner()->generatePreferencesToken(
            NewsletterAudience::Player,
            PlayerFixture::PLAYER_REGULAR,
            PlayerFixture::PLAYER_REGULAR_EMAIL,
        );
    }

    private function tokenSigner(): NewsletterTokenSigner
    {
        return self::getContainer()->get(NewsletterTokenSigner::class);
    }
}

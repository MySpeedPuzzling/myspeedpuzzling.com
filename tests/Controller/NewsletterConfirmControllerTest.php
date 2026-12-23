<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Message\SubscribeToNewsletter;
use SpeedPuzzling\Web\Repository\NewsletterSubscriberRepository;
use SpeedPuzzling\Web\Services\NewsletterTokenSigner;
use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use SpeedPuzzling\Web\Value\NewsletterAudience;
use SpeedPuzzling\Web\Value\NewsletterSubscriberStatus;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Mail security scanners open every link of an incoming e-mail - the confirmation link only shows a button,
 * the button subscribes.
 */
final class NewsletterConfirmControllerTest extends WebTestCase
{
    use OneThingPageAssertions;

    private const string EMAIL = 'confirm-by-button@example.com';

    public function testOpeningTheLinkConfirmsNothing(): void
    {
        $browser = self::createClient();
        $token = $this->confirmToken();

        $browser->request('GET', '/en/newsletter/confirm/' . $token);

        self::assertResponseIsSuccessful();
        self::assertSaysOneThing($browser->getCrawler(), 'newsletter-confirm', 'Confirm your subscription', '/en/newsletter/confirm/' . $token . '/confirm');
        self::assertSelectorTextContains('main', self::EMAIL);
        self::assertSame(NewsletterSubscriberStatus::Pending, $this->subscriberStatus());
    }

    public function testTheButtonConfirmsAndShowsTheResult(): void
    {
        $browser = self::createClient();
        $token = $this->confirmToken();

        $crawler = $browser->request('GET', '/en/newsletter/confirm/' . $token);
        $browser->submit($crawler->selectButton('Yes, subscribe me')->form(), [], [
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml',
        ]);

        self::assertResponseRedirects('/en/newsletter/confirm/' . $token . '/done');
        self::assertSame(NewsletterSubscriberStatus::Confirmed, $this->subscriberStatus());

        $browser->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSaysOneThing($browser->getCrawler(), 'newsletter-confirmed', "You're in! 🧩", '/register', '/');
    }

    public function testTheButtonWithoutValidCsrfConfirmsNothing(): void
    {
        $browser = self::createClient();
        $token = $this->confirmToken();

        $browser->request('POST', '/en/newsletter/confirm/' . $token . '/confirm', ['_token' => 'forged']);

        self::assertResponseRedirects('/en/newsletter/confirm/' . $token);
        self::assertSame(NewsletterSubscriberStatus::Pending, $this->subscriberStatus());
    }

    public function testGarbageTokenShowsTheInvalidPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/newsletter/confirm/not-a-token');

        self::assertResponseStatusCodeSame(404);
        self::assertSaysOneThing($browser->getCrawler(), 'newsletter-link-dead', "This link doesn't work anymore", '/');
    }

    public function testCheckYourInboxSaysHowLongTheLinkWorks(): void
    {
        $browser = self::createClient();

        $page = $browser->request('GET', '/en/newsletter/check-your-inbox');

        self::assertResponseIsSuccessful();
        $block = self::assertSaysOneThing($page, 'newsletter-check-inbox', 'One more step: check your inbox', '/');
        self::assertStringContainsString(NewsletterTokenSigner::CONFIRM_LIFETIME_HOURS . ' hours', $block->filter('.one-thing-note')->text());
    }

    private function confirmToken(): string
    {
        $container = self::getContainer();
        $container->get(MessageBusInterface::class)->dispatch(new SubscribeToNewsletter(self::EMAIL, 'en', null));
        $subscriber = $container->get(NewsletterSubscriberRepository::class)->findByEmail(self::EMAIL);
        self::assertNotNull($subscriber);

        return $container->get(NewsletterTokenSigner::class)
            ->generateConfirmToken(NewsletterAudience::Guest, $subscriber->id->toString(), $subscriber->email);
    }

    private function subscriberStatus(): null|NewsletterSubscriberStatus
    {
        return self::getContainer()->get(NewsletterSubscriberRepository::class)->findByEmail(self::EMAIL)?->status;
    }
}

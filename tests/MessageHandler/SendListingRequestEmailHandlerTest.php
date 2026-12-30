<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\ChangeListingRequestEmails;
use SpeedPuzzling\Web\Message\SendListingRequestEmail;
use SpeedPuzzling\Web\Message\WithdrawListingRequest;
use SpeedPuzzling\Web\MessageHandler\SendListingRequestEmailHandler;
use SpeedPuzzling\Web\Query\GetOfferedBoxes;
use SpeedPuzzling\Web\Repository\ListingRequestRepository;
use SpeedPuzzling\Web\Services\EmailPreferencesLinkGenerator;
use SpeedPuzzling\Web\Services\ListingRequest\ListingRequestEmailsUnsubscribeUrl;
use SpeedPuzzling\Web\Services\PlayerAccountEmail;
use SpeedPuzzling\Web\Services\ListingRequest\SecretListings;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The e-mail to the seller about a sell/swap request (docs/features/marketplace/12-listing-requests.md): read fresh, on
 * the notifications stream with a one-click unsubscribe; nothing when switched off or nothing waits any more.
 */
final class SendListingRequestEmailHandlerTest extends KernelTestCase
{
    use BoxOfferSeeding;
    use ListingRequestSeeding;

    private const string BUYER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string SELLER = PlayerFixture::PLAYER_REGULAR;

    private TestMailerSpy $mailer;
    private SendListingRequestEmailHandler $handler;
    private string $requestId;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->mailer = new TestMailerSpy();
        $this->handler = new SendListingRequestEmailHandler(
            listingRequestRepository: $container->get(ListingRequestRepository::class),
            playerAccountEmail: $container->get(PlayerAccountEmail::class),
            emailPreferencesLinkGenerator: $container->get(EmailPreferencesLinkGenerator::class),
            unsubscribeUrl: $container->get(ListingRequestEmailsUnsubscribeUrl::class),
            urlGenerator: $container->get(UrlGeneratorInterface::class),
            mailer: $this->mailer,
            translator: $container->get(TranslatorInterface::class),
            clock: $container->get(ClockInterface::class),
            secretListings: $container->get(SecretListings::class),
            getOfferedBoxes: $container->get(GetOfferedBoxes::class),
        );

        $listing = $this->seedListing(self::SELLER, $this->seedPuzzle(1000, 'Lighthouse at Dusk'));
        $offered = $this->seedListing(self::BUYER, $this->seedPuzzle(500, 'Swap Me'));
        $this->seedListingType($listing, 'both');

        $this->askFor(self::BUYER, [self::SELLER => [$listing]], offersBySeller: [self::SELLER => [$offered]], notes: [self::SELLER => 'Ship to Brno?']);
        $this->requestId = $this->requestIdOf(self::BUYER, self::SELLER);
    }

    public function testTheSellerGetsAnEmailNamingWhoAsksForWhatAndTheOffers(): void
    {
        ($this->handler)(new SendListingRequestEmail($this->requestId));

        self::assertCount(1, $this->mailer->sent);
        $email = $this->mailer->sent[0];
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_EMAIL, $email->getTo()[0]->getAddress());
        self::assertSame('emails/listing_request.html.twig', $email->getHtmlTemplate());
        self::assertSame('notifications', $email->getHeaders()->get('X-Transport')?->getBodyAsString());
        self::assertStringContainsString('/sell-swap-request-emails/unsubscribe/' . self::SELLER, (string) $email->getHeaders()->get('List-Unsubscribe')?->getBodyAsString());
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, (string) $email->getSubject());

        $context = $email->getContext();
        self::assertSame('Ship to Brno?', $context['note']);
        self::assertSame([['image' => null, 'name' => 'Lighthouse at Dusk', 'pieces' => 1000, 'brand' => null, 'type' => 'both', 'price' => 10.0, 'currency' => 'EUR']], $context['listings']);
        self::assertSame([['image' => null, 'name' => 'Swap Me', 'pieces' => 500, 'brand' => null]], $context['offers']);
        self::assertIsString($context['answerUrl']);
        self::assertStringContainsString('/sell-swap-requests/' . $this->requestId, $context['answerUrl']);
    }

    /**
     * Sent late: a round hid both puzzles since. The seller's own listing is theirs to read, what the buyer offers is not
     */
    public function testAnOfferHiddenMeanwhileIsNotNamed(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '3 days', approved = false WHERE name IN ('Lighthouse at Dusk', 'Swap Me')");
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        ($this->handler)(new SendListingRequestEmail($this->requestId));

        $email = $this->mailer->sent[0];
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertSame(['Lighthouse at Dusk'], array_column((array) $email->getContext()['listings'], 'name'));
        self::assertSame([['image' => null, 'name' => 'Secret puzzle', 'pieces' => null, 'brand' => null]], $email->getContext()['offers']);
        self::getContainer()->get('twig.mime_body_renderer')->render($email);
        self::assertStringContainsString('Secret puzzle', (string) $email->getHtmlBody());
        self::assertStringNotContainsString('500 pieces', (string) $email->getHtmlBody());
    }

    public function testAWholeBoxIsNamedOnceAndNotAtAllWithAPuzzleHiddenMeanwhile(): void
    {
        $asked = $this->seedBoxOffer(self::SELLER, [$this->seedPuzzle(1000, 'Wombat Meadow'), $this->seedPuzzle(500, 'Bilby Station')], 'Bandicoot Days');
        $this->seedListingType($asked, 'both');
        $offered = $this->seedBoxOffer(PlayerFixture::PLAYER_WITH_STRIPE, [$this->seedPuzzle(1000, 'Echidna Bay'), $this->seedPuzzle(500, 'Numbat Lighthouse')], 'Quokka Nights');
        $this->askFor(PlayerFixture::PLAYER_WITH_STRIPE, [self::SELLER => [$asked]], offersBySeller: [self::SELLER => [$offered]]);
        $request = $this->requestIdOf(PlayerFixture::PLAYER_WITH_STRIPE, self::SELLER);

        ($this->handler)(new SendListingRequestEmail($request));
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '3 days', approved = false WHERE name = 'Numbat Lighthouse'");
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
        ($this->handler)(new SendListingRequestEmail($request));

        [$before, $after] = $this->mailer->sent;
        self::assertInstanceOf(TemplatedEmail::class, $before);
        self::assertInstanceOf(TemplatedEmail::class, $after);
        self::assertSame(['500, 1000'], array_column((array) $before->getContext()['listings'], 'pieces'));
        self::assertSame(['Bandicoot Days'], array_column((array) $before->getContext()['listings'], 'name'));
        self::assertSame([['image' => null, 'name' => 'Quokka Nights', 'pieces' => '500, 1000', 'brand' => null]], $before->getContext()['offers']);
        self::assertSame([['image' => null, 'name' => 'Secret puzzle', 'pieces' => null, 'brand' => null]], $after->getContext()['offers']);
        self::getContainer()->get('twig.mime_body_renderer')->render($before);
        self::assertStringContainsString('500, 1000 pieces', (string) $before->getHtmlBody());
    }

    public function testNothingWhenTheSellerSwitchedTheseEmailsOff(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeListingRequestEmails(self::SELLER, false));

        ($this->handler)(new SendListingRequestEmail($this->requestId));

        self::assertSame([], $this->mailer->sent);
    }

    public function testNothingWhenTheBuyerWithdrewMeanwhile(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new WithdrawListingRequest($this->requestId, self::BUYER));

        ($this->handler)(new SendListingRequestEmail($this->requestId));

        self::assertSame([], $this->mailer->sent);
    }

    public function testTheEmailRendersInEveryLocaleWithoutAnUntranslatedText(): void
    {
        $renderer = self::getContainer()->get('twig.mime_body_renderer');

        // The price as the seller's language writes it
        $prices = ['en' => '€10', 'cs' => "10\u{A0}€", 'de' => "10\u{A0}€", 'es' => "10\u{A0}€", 'fr' => "10\u{A0}€", 'ja' => '€10'];

        foreach (array_keys($prices) as $i => $locale) {
            self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET locale = :locale WHERE id = :id', ['id' => self::SELLER, 'locale' => $locale]);
            self::getContainer()->get('doctrine.orm.entity_manager')->clear();

            ($this->handler)(new SendListingRequestEmail($this->requestId));

            $email = $this->mailer->sent[$i];
            self::assertInstanceOf(TemplatedEmail::class, $email);
            $renderer->render($email);
            $html = $email->getHtmlBody();
            self::assertIsString($html);

            self::assertStringContainsString('Lighthouse at Dusk', $html, $locale);
            self::assertStringContainsString('Swap Me', $html, $locale);
            self::assertStringContainsString($prices[$locale], $html, $locale);
            self::assertStringNotContainsString('listing_request.', $html . (string) $email->getSubject(), $locale);
        }
    }
}

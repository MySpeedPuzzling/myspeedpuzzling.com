<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Message\StartConversation;
use SpeedPuzzling\Web\Services\NewsletterTokenSigner;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Value\NewsletterAudience;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Text a person typed must never reach a page or an e-mail as markup. The risky spot is a translation printed with
 * `|raw` (its own HTML is ours): every value put into it has to be escaped by hand - `|e`, `|e('html_attr')`, or
 * `|nl2br` (escapes first). A name like the payload below was once printed raw in the bell (#601).
 *
 * Each surface gets the payload into the field a player controls and checks the rendered HTML holds its escaped form
 * (so the surface really prints it - no canary otherwise) and never the tag itself. **Add every new `trans(…)|raw`
 * that carries user text here.**
 */
final class HtmlEscapingCanaryTest extends WebTestCase
{
    private const string PAYLOAD = '<img src=x onerror=alert(1)>';
    private const string ESCAPED = '&lt;img src=x onerror=alert(1)&gt;';

    /**
     * The bell row of a conversation request: the initiator's name, and the puzzle of a marketplace request
     */
    public function testBellRowOfAConversationRequest(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);

        $connection->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => self::PAYLOAD, 'id' => PlayerFixture::PLAYER_ADMIN]);
        $connection->executeStatement(
            'UPDATE puzzle SET name = :name WHERE id = (SELECT puzzle_id FROM sell_swap_list_item WHERE id = :item)',
            ['name' => 'Puzzle ' . self::PAYLOAD, 'item' => SellSwapListItemFixture::SELLSWAP_01],
        );

        $bus = $container->get(MessageBusInterface::class);
        // A general request and a marketplace one (the seller of SELLSWAP_01 is PLAYER_WITH_STRIPE)
        $bus->dispatch(new StartConversation(
            initiatorId: PlayerFixture::PLAYER_ADMIN,
            recipientId: PlayerFixture::PLAYER_WITH_FAVORITES,
            initialMessage: 'Hello',
        ));
        $bus->dispatch(new StartConversation(
            initiatorId: PlayerFixture::PLAYER_ADMIN,
            recipientId: PlayerFixture::PLAYER_WITH_STRIPE,
            initialMessage: 'Is it still available?',
            sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_01,
        ));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'general conversation request');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        $this->assertEscaped($content, 'marketplace conversation request');
        self::assertStringContainsString('Puzzle ' . self::ESCAPED, $content, 'The marketplace request does not name its puzzle - no canary.');
    }

    /**
     * The site search (docs/features/site-search.md): the typed text inside "No matches for …" (a translation), a
     * player's name and an organizer's name in the results - on the fragment (overlay, native screen) and the page
     */
    public function testSiteSearch(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);

        foreach (['/en/search/results?q=', '/en/search?q='] as $url) {
            $browser->request('GET', $url . rawurlencode(self::PAYLOAD));
            self::assertResponseIsSuccessful();
            $this->assertEscaped((string) $browser->getResponse()->getContent(), "site search no-match text ({$url})");
        }

        $connection->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => 'Zyxwvut ' . self::PAYLOAD, 'id' => PlayerFixture::PLAYER_ADMIN]);
        $connection->executeStatement('UPDATE organization SET name = :name WHERE id = :id', ['name' => 'Zyxwvut Club ' . self::PAYLOAD, 'id' => OrganizationFixture::ORGANIZATION_RIVERBEND]);

        foreach (['/en/search/results?q=zyxwvut', '/en/search?q=zyxwvut'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('Zyxwvut</span> ' . self::ESCAPED, $content, "{$url}: the player is not found - no canary");
            self::assertStringContainsString('Zyxwvut</span> Club ' . self::ESCAPED, $content, "{$url}: the organizer is not found - no canary");
            $this->assertEscaped($content, "site search results ({$url})");
        }
    }

    /**
     * The newsletter landing pages print the address from the signed link inside a translation
     */
    public function testNewsletterUnsubscribePage(): void
    {
        $browser = self::createClient();
        $email = 'x' . self::PAYLOAD . '@example.com';
        $token = self::getContainer()->get(NewsletterTokenSigner::class)
            ->generateUnsubscribeToken(NewsletterAudience::Player, PlayerFixture::PLAYER_REGULAR, $email);

        $browser->request('GET', '/en/newsletter/unsubscribe/' . $token);

        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'newsletter unsubscribe');
    }

    public function testEmailPreferencesPage(): void
    {
        $browser = self::createClient();
        $email = 'x' . self::PAYLOAD . '@example.com';
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE user_account SET email = :email WHERE user_id = (SELECT user_id FROM player WHERE id = :id)',
            ['email' => $email, 'id' => PlayerFixture::PLAYER_REGULAR],
        );
        $token = self::getContainer()->get(NewsletterTokenSigner::class)
            ->generatePreferencesToken(NewsletterAudience::Player, PlayerFixture::PLAYER_REGULAR, $email);

        $browser->request('GET', '/en/email-preferences/' . $token);

        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'e-mail preferences');
    }

    /**
     * An organization's name in the events page's "by …" (series lines and one-time event rows, raw-printed translations)
     * and on its organizer card (docs/features/events-page/README.md "Organizers")
     */
    public function testOrganizationNameOnTheEventsPage(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE organization SET name = :name WHERE id = :id',
            ['name' => 'Riverbend ' . self::PAYLOAD, 'id' => OrganizationFixture::ORGANIZATION_RIVERBEND],
        );

        $browser->request('GET', '/en/events');

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        $this->assertEscaped($content, 'events page');
        self::assertStringContainsString('data-ev-row-by', $content, 'No one-time event row says "by …" - no canary.');
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('provideEmails')]
    public function testEmail(string $template, array $context): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(TranslatorInterface::class)->setLocale('en');

        $html = $container->get(Environment::class)->render($template, $context);

        $this->assertEscaped($html, $template);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideEmails(): iterable
    {
        $featureRequest = [
            'featureRequestId' => '018d0010-0000-0000-0000-000000000001',
            'featureRequestTitle' => self::PAYLOAD,
            'githubUrl' => 'https://github.com/example/repo/pull/1',
            'adminComment' => "Shipped.\n" . self::PAYLOAD,
            'settingsUrl' => 'https://example.com/settings-link',
            'unsubscribeUrl' => 'https://example.com/unsubscribe-link',
        ];

        foreach (['completed', 'declined'] as $status) {
            foreach (['' => 'author', '_upvoter' => 'upvoter', '_follower' => 'follower'] as $suffix => $reason) {
                yield "feature request $status $reason" => [
                    "emails/feature_request_$status$suffix.html.twig",
                    $featureRequest + ['optOutKey' => 'feature_request_emails.opt_out.' . $reason],
                ];
            }
        }

        // Each user-typed field on its own, so one escaped field cannot hide a raw one
        foreach (['playerName', 'competitionName', 'location'] as $field) {
            yield "competition submitted - $field" => ['emails/competition_submitted.html.twig', [$field => self::PAYLOAD] + [
                'playerName' => 'Player',
                'competitionName' => 'Event',
                'location' => 'Prague',
                'adminUrl' => 'https://example.com/admin',
            ]];
        }

        yield 'competition approved' => ['emails/competition_approved.html.twig', [
            'competitionName' => self::PAYLOAD,
            'eventUrl' => 'https://example.com/event',
        ]];

        foreach (['competitionName', 'reason'] as $field) {
            yield "competition rejected - $field" => ['emails/competition_rejected.html.twig', [$field => self::PAYLOAD] + [
                'competitionName' => 'Event',
                'reason' => 'Duplicate',
            ]];
        }

        foreach (['playerName', 'clientName', 'purpose'] as $field) {
            yield "oauth2 client request - $field" => ['emails/oauth2_client_request.html.twig', [$field => self::PAYLOAD] + [
                'playerName' => 'Player',
                'clientName' => 'My app',
                'purpose' => 'Stats',
                'adminUrl' => 'https://example.com/admin',
            ]];
        }

        yield 'oauth2 client approved' => ['emails/oauth2_client_approved.html.twig', [
            'clientName' => self::PAYLOAD,
            'claimUrl' => 'https://example.com/claim',
        ]];

        foreach (['clientName', 'reason'] as $field) {
            yield "oauth2 client rejected - $field" => ['emails/oauth2_client_rejected.html.twig', [$field => self::PAYLOAD] + [
                'clientName' => 'My app',
                'reason' => 'No',
            ]];
        }

        yield 'account deletion' => ['emails/account_deletion.html.twig', [
            'confirmUrl' => 'https://example.com/confirm',
            'exportUrl' => 'https://example.com/export',
            'accountEmail' => 'x' . self::PAYLOAD . '@example.com',
            'expiresInMinutes' => 30,
        ]];
    }

    private function assertEscaped(string $html, string $surface): void
    {
        self::assertStringContainsString(self::ESCAPED, $html, "$surface does not print the typed text at all - it is no canary.");
        // A pattern, not the literal payload: the e-mails' CSS inliner re-serialises markup (`<img src="x" onerror="…">`)
        self::assertDoesNotMatchRegularExpression('~<img\b[^>]*\bonerror\b~i', $html, "$surface prints typed text as markup (stored XSS).");
    }
}

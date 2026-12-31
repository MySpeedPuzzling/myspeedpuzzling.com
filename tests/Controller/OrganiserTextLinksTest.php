<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPageSection;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PageSectionType;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An address in a text of the organisers is a link (`chat_links`), the words around it stay text: how to pay, what an event,
 * an organization and a league are about, and the plain texts of their own page sections.
 */
final class OrganiserTextLinksTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string TEXT = "See <here>:\nhttps://club.example/a?b=1&c=2.";
    private const string WORDS = 'See &lt;here&gt;:<br>' . "\n";
    private const string ADDRESS = 'https://club.example/a?b=1&amp;c=2';

    public function testThePublicPages(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition SET description = ? WHERE id = ?', [self::TEXT, self::EVENT]);
        $database->executeStatement('UPDATE organization SET about = ? WHERE id = ?', [self::TEXT, OrganizationFixture::ORGANIZATION_RIVERBEND]);
        $database->executeStatement('UPDATE league SET description = ? WHERE id = ?', [self::TEXT, LeagueFixture::LEAGUE_PAIRS]);
        $this->section(PageSectionType::Faq, ['items' => [['question' => 'Parking?', 'answer' => self::TEXT]]]);
        $this->section(PageSectionType::Venue, ['address' => 'Hall 1', 'directions' => self::TEXT]);
        $this->section(PageSectionType::Contact, ['email' => 'club@example.com', 'note' => self::TEXT]);

        // Others' pages open in a new tab and are not vouched for in front of search engines
        $expected = self::WORDS . '<a href="' . self::ADDRESS . '" target="_blank" rel="noopener noreferrer nofollow ugc">' . self::ADDRESS . '</a>.';
        $places = [
            '/en/events/czech-nationals-2024' => ['[data-event-description]', '[data-page-section="faq"] p', '[data-page-section="venue"] p:last-of-type', '[data-page-section="contact"] p:last-of-type'],
            '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG => ['[data-org-about] p'],
            '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG => ['[data-league-description] p'],
        ];

        foreach ($places as $url => $selectors) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);

            foreach ($selectors as $selector) {
                self::assertSame($expected, trim($crawler->filter($selector)->html()), $selector);
            }
        }
    }

    public function testHowToPay(): void
    {
        $browser = self::createClient();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new ChangeCompetitionRegistrationSettings(self::EVENT, true, null, null, null, 'Europe/Prague', '10 EUR', self::TEXT));
        $bus->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN));
        // A new tab for every address: a form stands beside it
        $expected = self::WORDS . '<a href="' . self::ADDRESS . '" target="_blank" rel="noopener nofollow ugc">' . self::ADDRESS . '</a>.';

        $mails = self::getMailerMessages();
        self::assertNotSame([], $mails);
        $mail = quoted_printable_decode(array_last($mails)->toString());
        self::assertStringContainsString(self::ADDRESS, $mail);
        self::assertStringNotContainsString('href="' . self::ADDRESS, $mail, 'never a link of theirs in an e-mail of ours');
        self::assertSame(2, preg_match_all('~<p class="typed-words" style="[^"]*overflow-wrap: ?anywhere[^"]*"><strong~', $mail), 'a long address in the fee or in how to pay does not make the mail wider than the phone');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        foreach (['/en/events/czech-nationals-2024', '/en/my-registration/' . self::EVENT] as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertStringContainsString($expected, $crawler->filter('p[data-registration-payment-instructions]')->html(), $url);
            // Cancelled, its answer takes the page's place
            self::assertCount(1, $crawler->filter('[data-registration-leave] form[data-turbo-action="replace"]'), $url);
        }

        // The same words stand in several places (rounds, a guest's link)
        $boxes = 0;

        foreach (new Finder()->files()->in(__DIR__ . '/../../templates')->name('*.twig')->contains('data-registration-payment-instructions') as $template) {
            self::assertDoesNotMatchRegularExpression('~<(?!p )\w+ [^>]*data-registration-payment-instructions~', $template->getContents(), $template->getRelativePathname() . ': a link among words has a line only in a paragraph');
            ++$boxes;
        }

        self::assertSame(3, $boxes);

        foreach (new Finder()->files()->in(__DIR__ . '/../../templates')->exclude('emails')->name('*.twig')->contains('/paymentInstructions\s*\|\s*nl2br/') as $template) {
            self::fail($template->getRelativePathname() . ' shows how to pay without links');
        }
    }

    /**
     * @param array<string, mixed> $content
     */
    private function section(PageSectionType $type, array $content): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPageSection(Uuid::uuid7(), self::EVENT, null, $type, 'Title', $content));
    }
}

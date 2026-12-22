<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use SpeedPuzzling\Web\Value\RoundPlaces;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * People choose their rounds through the pages (docs/features/competitions-management/registration.md "Per round") - the
 * rules themselves are RoundRegistrationTest's. WJPC 2024: two rounds ahead, some people listed; Nationals: one round.
 */
final class RoundRegistrationControllerTest extends WebTestCase
{
    private const string NATIONALS = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string ROUND = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    private const string CHOOSE = '/en/choose-rounds/' . self::NATIONALS;

    public function testAPlayerChoosesARoundSeesItOnTheEventAndGivesItBack(): void
    {
        $browser = self::createClient();
        $this->byRound(capacityOfRound: 5);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/events/czech-nationals-2024');
        self::assertSelectorTextContains('#registration', '1 round to choose from');

        $browser->request('GET', '/en/join-event/' . self::NATIONALS);
        self::assertResponseRedirects(self::CHOOSE);

        $crawler = $browser->request('GET', self::CHOOSE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-round-row="' . self::ROUND . '"]', '5 places left');
        self::assertSame(0, $this->people(), 'Opening the page registers nobody');

        // Nothing ticked: refused, told why
        $this->send($browser, $crawler, []);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-round-refusal]', 'at least one round');

        $this->send($browser, $crawler, ['rounds' => [self::ROUND]]);
        self::assertResponseRedirects('/en/events/czech-nationals-2024#registration', 303);
        $browser->followRedirect();
        self::assertSelectorExists('#registration [data-my-round="reserved"]');

        $crawler = $browser->request('GET', self::CHOOSE);
        self::assertSelectorExists('[data-round-row="' . self::ROUND . '"] input[type="checkbox"][checked]');
        $this->send($browser, $crawler, ['had' => [self::ROUND]]);
        self::assertResponseRedirects();
        $browser->followRedirect();
        self::assertSelectorNotExists('#registration [data-my-round]');
    }

    public function testAForgedTokenAndAnEventWithoutTheChoiceChangeNothing(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', self::CHOOSE);
        self::assertResponseRedirects();
        $browser->request('GET', '/en/registrations-by-round/' . self::NATIONALS);
        self::assertResponseStatusCodeSame(404);

        $this->byRound();
        $browser->request('POST', self::CHOOSE, ['_token' => 'forged', 'rounds' => [self::ROUND]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->people());
    }

    public function testTheOrganiserSetsTheRoundsAndRunsThem(): void
    {
        $browser = self::createClient();
        $this->byRound(on: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $settings = '/en/manage-event-registration/' . self::NATIONALS;

        $crawler = $browser->request('GET', $settings);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href*="registrations-by-round"]');
        $form = $crawler->filter('form.mng-switched')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['competition_registration_form']);
        $values['competition_registration_form']['registrationByRound'] = '1';
        $values['round_places'] = [self::ROUND => '0'];
        $values['round_offered'] = [self::ROUND];
        $browser->request('POST', $settings, $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[name="round_places[' . self::ROUND . ']"].is-invalid');

        $values['round_places'] = [self::ROUND => '1'];
        $browser->request('POST', $settings, $values);
        self::assertResponseRedirects();
        $browser->followRedirect();
        self::assertInputValueSame('round_places[' . self::ROUND . ']', '1');

        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new ChooseRegistrationRounds(self::NATIONALS, PlayerFixture::PLAYER_REGULAR, [self::ROUND]));
        $bus->dispatch(new ChooseRegistrationRounds(self::NATIONALS, PlayerFixture::PLAYER_WITH_FAVORITES, [self::ROUND]));

        $browser->request('GET', '/en/registrations-by-round/' . self::NATIONALS);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-registration-round="' . self::ROUND . '"]', '1 / 1 spots taken');
        self::assertSelectorTextContains('[data-registration-round="' . self::ROUND . '"]', 'One person waiting');

        $page = '/en/registrations-by-round/' . self::NATIONALS . '/' . self::ROUND;
        $crawler = $browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-round-waitlist] [data-round-person]'));
        $browser->submit($crawler->filter('[data-round-placed] form')->form());
        self::assertResponseRedirects($page, 303);
        $crawler = $browser->followRedirect();
        self::assertSelectorTextContains('[data-round-placed]', 'Paid');
        $browser->submit($crawler->filter('[data-round-waitlist] form')->form());
        $crawler = $browser->followRedirect();
        self::assertCount(2, $crawler->filter('[data-round-placed] [data-round-person]'));

        // Here for the round, of the round's people
        $browser->request('GET', '/en/event-check-in/' . self::NATIONALS);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-check-in-round="' . self::ROUND . '"]');
        self::assertSelectorTextContains('[data-check-in-progress]', '0 of 2');

        // Somebody else's event stays closed
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', $page);
        self::assertResponseStatusCodeSame(403);
    }

    private function byRound(null|int $capacityOfRound = null, bool $on = true): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::NATIONALS,
            registrationManaged: true,
            capacity: null,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: null,
            roundChoice: new RoundChoiceSettings($on, places: [new RoundPlaces(self::ROUND, $capacityOfRound, false)]),
        ));
    }

    /**
     * @param array<string, list<string>> $values
     */
    private function send(KernelBrowser $browser, Crawler $page, array $values): void
    {
        $browser->request('POST', self::CHOOSE, ['_token' => (string) $page->filter('.rr-page input[name="_token"]')->attr('value')] + $values);
    }

    private function people(): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ?', [self::NATIONALS]);
    }
}

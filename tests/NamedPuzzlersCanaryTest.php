<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Events\RegistrationPlacesChanged;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Whom somebody named when they registered stands on the page of whoever wrote it and in the organisers' sheet, and nowhere else: no
 * public page, no other participant's, no e-mail, no API (docs/features/competitions-management/registration.md "Own questions"). Which
 * account a name was picked from is told to nobody. One person hears of it, of their own name alone: whoever was picked for a pair or
 * team, by the bell and on "Your registration" ("Named as a teammate") - as if nobody had named them wherever they may not know.
 */
final class NamedPuzzlersCanaryTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string TYPED = 'Wilhelmina Canary';
    private const string NAMED = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testANameStaysWithWhoeverWroteItAndTheOrganisers(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $database = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $database->executeStatement("UPDATE competition SET date_from = '2026-12-13', date_to = NULL WHERE id = ?", [self::EVENT]);
        $bus->dispatch(new ChangeCompetitionRegistrationSettings(competitionId: self::EVENT, registrationManaged: true, capacity: null, registrationOpensAt: null, registrationClosesAt: null, timezone: 'Europe/Prague', entryFeeText: null, paymentInstructions: null, roundChoice: new RoundChoiceSettings(false, places: []), withoutAccount: true));
        $question = Uuid::uuid7();
        $bus->dispatch(new AddRegistrationQuestion(self::EVENT, $question, RegistrationQuestionKind::People, new RegistrationQuestionDraft('Who with?', maxPeople: 2)));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $bells = $database->fetchOne('SELECT COUNT(*) FROM notification');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $token = $browser->request('GET', '/en/join-event/' . self::EVENT)->filter('[data-registration-confirm] form input[name="_token"]')->attr('value');
        $browser->request('POST', '/en/join-event/' . self::EVENT, ['_token' => $token, 'self_join' => '1', 'own' => [$question->toString() => ['asked' => '1', 'people' => [1 => self::TYPED, 2 => PlayerFixture::PLAYER_WITH_STRIPE_NAME], 'players' => [2 => self::NAMED]]]]);
        self::assertResponseRedirects();

        foreach (self::getMailerMessages() as $mail) {
            self::assertInstanceOf(TemplatedEmail::class, $mail);
            $this->assertNamesNobody($mail->getHtmlBody() . $mail->getTextBody() . $mail->getSubject(), 'the e-mail');
        }

        self::assertSame($bells, $database->fetchOne('SELECT COUNT(*) FROM notification'));
        self::assertSame(self::NAMED, $database->fetchOne('SELECT player_id FROM competition_registration_named_puzzler WHERE name = ?', [PlayerFixture::PLAYER_WITH_STRIPE_NAME]), 'No canary: the account is not kept');

        // Whoever wrote it, and the organisers - neither learns of the account
        $mine = $this->page($browser, '/en/my-registration/' . self::EVENT);
        self::assertStringContainsString(self::TYPED, $mine);
        self::assertStringNotContainsString(self::NAMED, $mine);
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $sheet = $this->page($browser, '/en/participants-sheet-api/' . self::EVENT . '/state');
        self::assertStringContainsString(self::TYPED, $sheet);
        self::assertStringNotContainsString(self::NAMED, $sheet);

        // Another participant, the person named, somebody without an account
        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, self::NAMED, null] as $viewer) {
            $browser->getCookieJar()->clear();

            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach (
                [
                '/en/events/czech-nationals-2024',
                '/en/events',
                '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR,
                ...($viewer !== null ? ['/en/my-registration/' . self::EVENT, '/en/join-event/' . self::EVENT, '/en/notifications', '/en/hub'] : ['/en/register-without-account/' . self::EVENT]),
                ] as $url
            ) {
                $this->assertNamesNobody($this->page($browser, $url), $url . ' for ' . ($viewer ?? 'a guest'));
            }
        }

        $token = PatTestHelper::createToken($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        foreach (['/api/v1/competitions', '/api/v1/competitions/' . self::EVENT] as $url) {
            $browser->request('GET', $url, server: ['HTTP_AUTHORIZATION' => 'Token ' . $token]);
            self::assertResponseIsSuccessful($url);
            $this->assertNamesNobody((string) $browser->getResponse()->getContent(), $url);
        }
    }

    public function testWhoeverIsNamedForAPairReadsWhoItWasAndNothingElse(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $database = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $database->executeStatement("UPDATE competition SET date_from = '2026-12-13', date_to = NULL WHERE id = ?", [self::EVENT]);
        $database->executeStatement("UPDATE competition_round SET category = 'team' WHERE id = ?", [CompetitionRoundFixture::ROUND_CZECH_FINAL]);
        $bus->dispatch(new ChangeCompetitionRegistrationSettings(competitionId: self::EVENT, registrationManaged: true, capacity: null, registrationOpensAt: null, registrationClosesAt: null, timezone: 'Europe/Prague', entryFeeText: null, paymentInstructions: null, roundChoice: new RoundChoiceSettings(false, places: []), withoutAccount: true));
        $question = Uuid::uuid7();
        $bus->dispatch(new AddRegistrationQuestion(self::EVENT, $question, RegistrationQuestionKind::PairOrTeam, new RegistrationQuestionDraft(asksTeamName: true, asksPeople: true, roundIds: [CompetitionRoundFixture::ROUND_CZECH_FINAL])));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $sentOn = $this->answerTo($browser, self::NAMED);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $token = $browser->request('GET', '/en/join-event/' . self::EVENT)->filter('[data-registration-confirm] form input[name="_token"]')->attr('value');
        $browser->request('POST', '/en/join-event/' . self::EVENT, ['_token' => $token, 'self_join' => '1', 'own' => [$question->toString() => ['asked' => '1', 'text' => 'Canary Club', 'people' => [1 => self::TYPED, 2 => PlayerFixture::PLAYER_WITH_STRIPE_NAME], 'players' => [2 => self::NAMED]]]]);
        self::assertResponseRedirects();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $bus->dispatch(new Envelope(new RegistrationPlacesChanged(self::EVENT), [new ReceivedStamp('async')]));

        // Anybody else is sent on, as whoever nobody named
        self::assertSame($sentOn, $this->answerTo($browser, PlayerFixture::PLAYER_WITH_FAVORITES));

        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, self::NAMED);
        $bell = $this->page($browser, '/en/notifications');
        $this->assertNamesNobody($bell, 'the bell');
        $row = $browser->getCrawler()->filter('[data-type="NamedAsTeammate"]');
        self::assertCount(1, $row);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME . ' named you as a teammate', $row->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, $row->outerHtml());
        self::assertSame('/en/my-registration/' . self::EVENT, $row->filter('.ntf-sentence')->attr('href'));

        // Not registered yet: who it was, the way to register, "This is not me"
        $mine = $this->page($browser, '/en/my-registration/' . self::EVENT);
        $this->assertNamesNobody($mine, 'the page of whoever is named');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, $mine);
        self::assertSelectorTextContains('[data-named-as-teammate="1"]', PlayerFixture::PLAYER_REGULAR_NAME . ' named you as a teammate');
        self::assertSelectorTextContains('[data-named-as-teammate]', 'You still have to register yourself.');
        self::assertSelectorExists('[data-registration-card="open"] [data-registration-action]');

        // From another site nothing happens
        $browser->request('POST', '/en/my-registration/' . self::EVENT . '/not-me', ['participant' => $database->fetchOne('SELECT id FROM competition_participant WHERE competition_id = ? AND player_id = ?', [self::EVENT, PlayerFixture::PLAYER_REGULAR])]);
        self::assertResponseStatusCodeSame(303);
        $browser->followRedirect();
        // Where the button they pressed was
        self::assertSelectorExists('[data-named-as-teammate][tabindex="-1"][autofocus]');
        $browser->submit($browser->getCrawler()->filter('[data-not-me]')->form());
        self::assertResponseStatusCodeSame(303);

        // Once more on an event that is hidden meanwhile: a sentence, no page that is not found
        $database->executeStatement('UPDATE competition SET is_draft = true WHERE id = ?', [self::EVENT]);
        $browser->request('POST', '/en/my-registration/' . self::EVENT . '/not-me');
        self::assertResponseRedirects('/en/events', 303);
        $database->executeStatement('UPDATE competition SET is_draft = false WHERE id = ?', [self::EVENT]);

        // Closed again as if nobody had named them; the organisers read the name still
        self::assertSame($sentOn, $this->answerTo($browser, self::NAMED));
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $this->page($browser, '/en/participants-sheet-api/' . self::EVENT . '/state'));
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $asker = $this->page($browser, '/en/my-registration/' . self::EVENT);
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $asker);
        self::assertStringNotContainsString('not me', $asker);
    }

    /**
     * @return array{int, null|string}
     */
    private function answerTo(KernelBrowser $browser, string $viewer): array
    {
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, $viewer);
        $browser->request('GET', '/en/my-registration/' . self::EVENT);

        return [$browser->getResponse()->getStatusCode(), $browser->getResponse()->headers->get('Location')];
    }

    private function assertNamesNobody(string $content, string $where): void
    {
        self::assertStringNotContainsString(self::TYPED, $content, $where . ' tells whom somebody named');
        self::assertStringNotContainsString('Canary', $content, $where . ' tells whom somebody named');
    }

    private function page(KernelBrowser $browser, string $url): string
    {
        $browser->request('GET', $url);

        // Not theirs: the page leads away
        if ($browser->getResponse()->isRedirect()) {
            $browser->followRedirect();
        }

        self::assertResponseIsSuccessful($url);

        return (string) $browser->getResponse()->getContent();
    }
}

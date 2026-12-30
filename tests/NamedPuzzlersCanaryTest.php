<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Somebody named in a registration hears nothing of it and cannot say "This is not me" yet. So the name stands on the page of whoever
 * wrote it and in the organisers' sheet, and nowhere else: no public page, no other participant's, no e-mail, no API, no bell
 * (docs/features/competitions-management/registration.md "Own questions"). Which account it was picked from is told to nobody.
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

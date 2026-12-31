<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ParticipantsSheet;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\AnswerRemindersRefusalUrl;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Asking by e-mail" (docs/features/competitions-management/registration.md): `participants_sheet_ask_for_answers` for the event's
 * organisers, and `answer_reminders_refuse`, the person's "No more reminders from this event".
 */
final class ParticipantsSheetAskForAnswersTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;

    private KernelBrowser $browser;
    private Connection $database;
    private string $person;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        $this->person = Uuid::uuid7()->toString();
        $this->database->executeStatement('UPDATE competition SET registration_has_own_questions = true, registration_managed = true, date_to = NULL, date_from = ' . TestClock::SQL_TODAY . ' + 30 WHERE id = ?', [self::EVENT]);
        $this->database->insert('competition_participant', ['id' => $this->person, 'competition_id' => self::EVENT, 'name' => 'Robin Reed', 'source' => 'imported', 'player_id' => PlayerFixture::PLAYER_WITH_FAVORITES, 'connected_at' => '2026-10-01 10:00:00']);
        $this->database->insert('competition_registration_question', ['id' => Uuid::uuid7()->toString(), 'competition_id' => self::EVENT, 'kind' => 'short_text', 'label' => 'Club', 'position' => 0, 'created_at' => '2026-10-01 10:00:00']);
    }

    public function testTheOrganisersAskAndNobodyElse(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->press([$this->person]);
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->press([$this->person], 'https://elsewhere.example');
        self::assertResponseStatusCodeSame(403);

        foreach ([[], [42], 'x'] as $nobody) {
            $this->press($nobody);
            self::assertResponseStatusCodeSame(400);
        }

        self::assertSame(0, $this->asked());
        self::assertSame(['sent' => 1], $this->press([$this->person, Uuid::uuid7()->toString(), 'not an id']));
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame(1, $this->asked());
        self::assertSame(['sent' => 0], $this->press([$this->person]));

        $this->database->executeStatement('UPDATE competition SET date_from = ' . TestClock::SQL_TODAY . ' - 1 WHERE id = ?', [self::EVENT]);
        self::assertSame(['error' => 'not_available', 'message' => "The answers can't be changed any more, so nobody can be asked."], $this->press([$this->person]));
        self::assertResponseStatusCodeSame(409);
    }

    public function testNoMoreRemindersFromTheLinkInTheEMail(): void
    {
        $url = self::getContainer()->get(AnswerRemindersRefusalUrl::class)->forParticipant($this->person, 'en');
        $refused = fn (): mixed => $this->database->fetchOne('SELECT answer_reminders_refused_at IS NOT NULL FROM competition_participant WHERE id = ?', [$this->person]);

        $this->browser->request('GET', str_replace('_hash=', '_hash=x', $url));
        self::assertResponseStatusCodeSame(404);

        // A mail scanner opens the link: nothing is refused yet, and nobody is named
        $page = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'No more reminders from this event?');
        self::assertStringNotContainsString('Robin Reed', (string) $this->browser->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertSelectorTextContains('main', 'After that');
        self::assertFalse($refused());

        $this->browser->submit($page->filter('[data-testid="answer-reminders-refuse-form"]')->form());
        self::assertResponseStatusCodeSame(303);
        $this->browser->followRedirect();
        self::assertSelectorExists('[data-testid="answer-reminders-refused"]');
        self::assertTrue($refused());

        $this->browser->request('POST', $url, ['List-Unsubscribe' => 'One-Click']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('Unsubscribed.', $this->browser->getResponse()->getContent());
    }

    /**
     * @return array<string, mixed>
     */
    private function press(mixed $participants, string $origin = 'http://localhost'): array
    {
        $this->browser->request('POST', '/en/participants-sheet-api/' . self::EVENT . '/ask-for-answers', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => $origin,
            'HTTP_REFERER' => $origin . '/',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode(['participants' => $participants], JSON_THROW_ON_ERROR));

        /** @var array<string, mixed> $json */
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $json;
    }

    private function asked(): mixed
    {
        return $this->database->fetchOne('SELECT answer_reminders FROM competition_participant WHERE id = ?', [$this->person]);
    }
}

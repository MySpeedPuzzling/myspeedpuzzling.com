<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ParticipantsSheet;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * `participants_sheet_changed_answers` (docs/features/competitions-management/registration.md "Own questions"): an organiser looks at the
 * answers people have changed. The organisers only, only at an event with questions, and never emptied by looking.
 */
final class ParticipantsSheetChangedAnswersTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string STATE = '/en/participants-sheet-api/' . self::EVENT . '/state';

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheOrganisersLookAndNobodyElse(): void
    {
        [$participant, $question] = $this->changedAnswer();

        // Somebody signed in who does not organise it, then nobody signed in
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->look();
        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString($participant, (string) $this->browser->getResponse()->getContent());

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::assertSame(['hasStart' => false, 'list' => []], $this->stateOf());

        // The start: what changed before it is nothing new
        $this->look('https://elsewhere.example');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['hasStart' => true, 'list' => []], $this->look());
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));

        $at = TestClock::now()->modify('-1 hour');
        $this->database->executeStatement('UPDATE competition_registration_look SET shown_since = :day, looked_at = :day', ['day' => $at->modify('-1 day')->format('Y-m-d H:i:s')]);
        $this->database->executeStatement('UPDATE competition_registration_change SET changed_at = :at', ['at' => $at->format('Y-m-d H:i:s')]);
        $changed = ['hasStart' => true, 'list' => [['personId' => $participant, 'questionId' => $question, 'at' => $at->format(\DateTimeInterface::ATOM)]]];
        self::assertSame($changed, $this->stateOf());
        self::assertSame($changed, $this->look(), 'Looking empties nothing');
        self::assertSame($changed, $this->stateOf(), 'Nor does a reload');
    }

    public function testWhoeverLeavesTheOrganisersReadsItNoMore(): void
    {
        [$participant] = $this->changedAnswer();
        $member = ['competition_id' => self::EVENT, 'player_id' => PlayerFixture::PLAYER_REGULAR];
        $this->database->insert('competition_maintainer', $member);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->look();
        self::assertResponseIsSuccessful();

        $this->database->delete('competition_maintainer', $member);

        foreach (['the list' => fn (): mixed => $this->look(), 'the sheet' => fn (): mixed => $this->browser->request('GET', self::STATE)] as $what => $read) {
            $read();
            self::assertResponseStatusCodeSame(403, $what);
            self::assertStringNotContainsString($participant, (string) $this->browser->getResponse()->getContent());
        }
    }

    public function testAnEventWithoutQuestionsHasNoneOfIt(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::assertNull($this->stateOf());
        self::assertSame(['error' => 'no_own_questions'], $this->look());
        self::assertResponseStatusCodeSame(409);
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM competition_registration_look'));
    }

    /**
     * @return array{string, string} the participant and the question
     */
    private function changedAnswer(): array
    {
        $at = TestClock::now()->modify('-2 days')->format('Y-m-d H:i:s');
        $ids = array_map(static fn (): string => Uuid::uuid7()->toString(), range(1, 3));
        $this->database->executeStatement('UPDATE competition SET registration_has_own_questions = true WHERE id = ?', [self::EVENT]);
        $this->database->insert('competition_participant', ['id' => $ids[0], 'competition_id' => self::EVENT, 'name' => 'Robin Reed', 'source' => 'imported']);
        $this->database->insert('competition_registration_question', ['id' => $ids[1], 'competition_id' => self::EVENT, 'kind' => 'short_text', 'label' => 'Club', 'position' => 0, 'created_at' => $at]);
        $this->database->insert('competition_registration_change', ['id' => $ids[2], 'participant_id' => $ids[0], 'question_id' => $ids[1], 'changed_at' => $at]);

        return [$ids[0], $ids[1]];
    }

    private function stateOf(): mixed
    {
        $this->browser->request('GET', self::STATE);
        self::assertResponseIsSuccessful();

        return $this->json()['changedAnswers'] ?? null;
    }

    private function look(string $origin = 'http://localhost'): mixed
    {
        $this->browser->request('POST', '/en/participants-sheet-api/' . self::EVENT . '/changed-answers', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => $origin,
            'HTTP_REFERER' => $origin . '/',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: '{}');
        $answer = $this->json();

        return $answer['changedAnswers'] ?? $answer;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        /** @var array<string, mixed> $json */
        $json = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $json;
    }
}

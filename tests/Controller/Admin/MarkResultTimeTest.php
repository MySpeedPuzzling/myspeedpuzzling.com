<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\EscalateModerationItem;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SuspiciousTimesFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\EscalationSubject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Needs verification" on a result's own window (docs/features/suspicious-time-review.md "On the result itself")
 */
final class MarkResultTimeTest extends WebTestCase
{
    private const array FRAME = ['HTTP_TURBO_FRAME' => 'modal-frame'];
    private const string MODERATOR = PlayerFixture::PLAYER_WITH_FAVORITES;

    public function testAModeratorMarksATimeTheScanDidNotRaise(): void
    {
        $browser = $this->signedInModerator();
        $result = $this->resultWindow($browser, SuspiciousTimesFixture::TIME_GROUP_SOLO);
        $link = $result->filter('[data-testid="result-needs-verification"]');
        self::assertSame('modal-frame', $link->attr('data-turbo-frame'));
        self::assertSame('Needs verification', $link->text());

        $window = $browser->request('GET', (string) $link->attr('href'), server: self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('25:00', $window->text());
        self::assertSame('by Gina Group', $window->filter('[data-testid="whose-time"]')->text());
        $browser->submit($window->selectButton('Needs verification')->form(['mark_result_time_form[note]' => ' Is an hour missing? ']), serverParameters: self::FRAME);

        // Back on the result, which says it
        self::assertResponseRedirects('/en/result/' . SuspiciousTimesFixture::TIME_GROUP_SOLO, 303);
        $result = $this->resultWindow($browser, SuspiciousTimesFixture::TIME_GROUP_SOLO);
        self::assertStringContainsString('Verification needed', $result->text());
        self::assertCount(0, $result->filter('[data-testid="result-needs-verification"]'));

        $decision = $this->connection()->fetchAssociative(
            "SELECT t.suspicious, c.status, c.origin, c.moderator_note, d.decided_by_id, d.snapshot->>'via_internal_api' AS via_internal_api
             FROM puzzle_solving_time t
             JOIN suspicious_time_case c ON c.time_id = t.id
             JOIN suspicious_time_decision d ON d.case_id = c.id AND d.decision = 'marked'
             WHERE t.id = :id",
            ['id' => SuspiciousTimesFixture::TIME_GROUP_SOLO],
        );
        self::assertSame([
            'suspicious' => true,
            'status' => 'marked',
            'origin' => 'moderator',
            'moderator_note' => 'Is an hour missing?',
            'decided_by_id' => self::MODERATOR,
            // A person's work, it earns karma like the queue
            'via_internal_api' => null,
        ], $decision);
    }

    public function testTheWindowSaysWhatTheScanTellsThePlayer(): void
    {
        $browser = $this->signedInModerator();

        $window = $browser->request('GET', $this->path(SuspiciousTimesFixture::TIME_STEADY_FAST), server: self::FRAME);

        self::assertStringContainsString('The scan raised this time too. The player also reads:', $window->text());
        self::assertGreaterThan(0, $window->filter('.modal-body ul li')->count());
    }

    /**
     * Named like on the queue's card: a private member of somebody else's pair is for admins only
     */
    public function testAPairIsNamedLikeOnTheQueuesCard(): void
    {
        $browser = $this->signedInModerator();
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => SuspiciousTimesFixture::PLAYER_FLAGGED]);

        $window = $browser->request('GET', $this->path(SuspiciousTimesFixture::TIME_PARTNERS_PAIR), server: self::FRAME);
        self::assertSame('Pair: Pat Partner, Private player', $window->filter('[data-testid="whose-time"]')->text());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $window = $browser->request('GET', $this->path(SuspiciousTimesFixture::TIME_PARTNERS_PAIR), server: self::FRAME);
        self::assertSame('Pair: Pat Partner, Fay Flagged', $window->filter('[data-testid="whose-time"]')->text());
    }

    public function testOnlyWhoDecidesAboutTimesSeesItAndNotOnATimeOfTheirOwn(): void
    {
        $browser = self::createClient();
        self::assertCount(0, $this->resultWindow($browser, SuspiciousTimesFixture::TIME_GROUP_SOLO)->filter('[data-testid="result-needs-verification"]'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $this->resultWindow($browser, SuspiciousTimesFixture::TIME_GROUP_SOLO)->filter('[data-testid="result-needs-verification"]'));
        $browser->request('GET', $this->path(SuspiciousTimesFixture::TIME_GROUP_SOLO), server: self::FRAME);
        self::assertResponseStatusCodeSame(403);

        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET player_id = :me WHERE id = :id', ['me' => PlayerFixture::PLAYER_ADMIN, 'id' => SuspiciousTimesFixture::TIME_GROUP_SOLO]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::assertCount(0, $this->resultWindow($browser, SuspiciousTimesFixture::TIME_GROUP_SOLO)->filter('[data-testid="result-needs-verification"]'));
    }

    /**
     * Also when the player lets this moderator see their private profile - the result opens, the line is not there
     */
    public function testAPrivatePlayersTimeIsForAdminsOnly(): void
    {
        $browser = $this->signedInModerator();
        self::assertCount(0, $this->resultWindow($browser, PuzzleSolvingTimeFixture::TIME_02)->filter('[data-testid="result-needs-verification"]'));
        $browser->request('GET', $this->path(PuzzleSolvingTimeFixture::TIME_02), server: self::FRAME);
        self::assertResponseStatusCodeSame(404);

        // Went private while the window was open
        $window = $browser->request('GET', $this->path(SuspiciousTimesFixture::TIME_GROUP_SOLO), server: self::FRAME);
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => SuspiciousTimesFixture::PLAYER_GROUP]);
        $browser->submit($window->selectButton('Needs verification')->form(), serverParameters: self::FRAME);
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($this->isMarked(SuspiciousTimesFixture::TIME_GROUP_SOLO));
    }

    public function testAResultChangedMeanwhileIsNotMarked(): void
    {
        $browser = $this->signedInModerator();
        $window = $browser->request('GET', $this->path(SuspiciousTimesFixture::TIME_GROUP_SOLO), server: self::FRAME);
        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = 5100 WHERE id = :id', ['id' => SuspiciousTimesFixture::TIME_GROUP_SOLO]);

        $window = $browser->submit($window->selectButton('Needs verification')->form(), serverParameters: self::FRAME);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This result changed meanwhile - nothing was saved.', $window->text());
        self::assertFalse($this->isMarked(SuspiciousTimesFixture::TIME_GROUP_SOLO));
    }

    public function testACasePassedToTheTeamWaitsForAnAdmin(): void
    {
        $browser = $this->signedInModerator();
        $window = $browser->request('GET', $this->path(SuspiciousTimesFixture::TIME_STEADY_FAST), server: self::FRAME);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EscalateModerationItem(
            Uuid::uuid7()->toString(),
            EscalationSubject::TimeCase,
            SuspiciousTimesFixture::CASE_PENDING_FAST,
            self::MODERATOR,
            null,
        ));

        $window = $browser->submit($window->selectButton('Needs verification')->form(), serverParameters: self::FRAME);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('only an admin decides it now', $window->text());
        self::assertFalse($this->isMarked(SuspiciousTimesFixture::TIME_STEADY_FAST));
    }

    public function testTheFullPageWorksToo(): void
    {
        $browser = $this->signedInModerator();
        $page = $browser->request('GET', $this->path(SuspiciousTimesFixture::TIME_GROUP_SOLO));
        self::assertSame('Needs verification', $page->filter('h1')->text());

        $browser->submit($page->selectButton('Needs verification')->form(['mark_result_time_form[note]' => str_repeat('a', 1001)]));
        self::assertResponseStatusCodeSame(422);

        $browser->submit($page->selectButton('Needs verification')->form(['mark_result_time_form[note]' => '']));
        self::assertResponseRedirects('/en/result/' . SuspiciousTimesFixture::TIME_GROUP_SOLO, 303);
        self::assertTrue($this->isMarked(SuspiciousTimesFixture::TIME_GROUP_SOLO));
    }

    private function signedInModerator(): KernelBrowser
    {
        $browser = self::createClient();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(self::MODERATOR));
        TestingLogin::asPlayer($browser, self::MODERATOR);

        return $browser;
    }

    private function resultWindow(KernelBrowser $browser, string $timeId): Crawler
    {
        $crawler = $browser->request('GET', '/en/result/' . $timeId, server: self::FRAME);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function path(string $timeId): string
    {
        return '/admin/time-verification/result/' . $timeId;
    }

    private function isMarked(string $timeId): bool
    {
        return (bool) $this->connection()->fetchOne('SELECT suspicious FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

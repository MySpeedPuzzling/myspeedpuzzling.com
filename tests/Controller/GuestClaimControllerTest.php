<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The whole journey of "that guest was me" (docs/features/pairs-and-teams/guest-claims.md): found from Pairs & teams,
 * asked from the preview, confirmed by the member from their notifications.
 */
final class GuestClaimControllerTest extends WebTestCase
{
    public function testThePlayerAsksAndTheMemberConfirms(): void
    {
        $browser = self::createClient();
        // Sarah saved a pair with "Michael"; Michael Johnson saved the same solve himself, 3 seconds apart
        $this->addTime(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, ['Michael'], '01:00:00');
        $ownCopy = $this->addTime(PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, [], '01:00:03');

        // 1. Found from Pairs & teams
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/pairs-and-teams');
        $crawler = $browser->click($crawler->filter('[data-testid="guest-claims-entry"]')->link());
        $this->assertResponseIsSuccessful();
        $candidates = $crawler->filter('[data-testid="guest-claims-candidates"]');
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME . ' saved results with “Michael”', $candidates->text());
        self::assertStringContainsString('you saved 1 of them too', $candidates->text());

        // 2. The preview says who confirms and what happens to the copy
        $crawler = $browser->click($candidates->selectLink('See the results')->link());
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[data-player-card$="/' . PlayerFixture::PLAYER_WITH_STRIPE . '"]'));
        self::assertStringContainsString('has to confirm it', $crawler->filter('[data-testid="guest-claim-confirm-note"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="guest-doubles"] li'));
        self::assertCount(1, $crawler->filter('[data-testid="guest-claim-results"] tbody tr'));

        $browser->submit($crawler->selectButton('Ask ' . PlayerFixture::PLAYER_WITH_STRIPE_NAME . ' to confirm')->form());
        $this->assertResponseRedirects('/en/pairs-and-teams/find-me');
        $crawler = $browser->followRedirect();
        self::assertStringContainsString('Waiting for a yes', $crawler->filter('body')->text());
        self::assertCount(1, $crawler->filter('[data-testid="guest-claims-pending"] .card'));

        // 3. The member finds it in the notifications and confirms
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/en/notifications');
        $this->assertSelectorTextContains('body', PlayerFixture::PLAYER_WITH_FAVORITES_NAME . ' says they are “Michael”');
        $crawler = $browser->click($crawler->filter('a[href*="/pairs-and-teams/guest-link/"]')->link());
        $this->assertResponseIsSuccessful();
        $browser->submit($crawler->selectButton('Yes, it\'s ' . PlayerFixture::PLAYER_WITH_FAVORITES_NAME)->form());
        $this->assertResponseRedirects('/en/pairs-and-teams');

        // The solve is there once: Sarah's pair with Michael in it
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = :id', ['id' => $ownCopy]));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM puzzling_team_member WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]));

        // 4. Michael hears about it
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/notifications');
        $this->assertSelectorTextContains('body', 'confirmed you are “Michael”');
    }

    public function testAnUnfinishedResultIsNotCalledRelax(): void
    {
        $browser = self::createClient();
        $timeId = $this->addTime(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, ['Michael'], '01:00:00');
        self::getContainer()->get(Connection::class)->update('puzzle_solving_time', ['seconds_to_solve' => null, 'pieces_placed' => 412, 'time_limit_seconds' => 5400], ['id' => $timeId]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $row = $browser->request('GET', '/en/pairs-and-teams/find-me/' . PlayerFixture::PLAYER_WITH_STRIPE . '?guest=g:michael')->filter('[data-testid="guest-claim-results"] tbody tr');

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('412', $row->filter('[data-testid="unfinished-result"]')->text());
        self::assertSame("Time limit 90\u{00A0}min", $row->filter('[data-testid="unfinished-result-limit"]')->text());
        self::assertStringNotContainsString('Relax', $row->text());
    }

    public function testARelayResultShowsTheTeamsTotal(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $relayId = Uuid::uuid7()->toString();
        $database->insert('relay_result', ['id' => $relayId, 'seconds' => 7384, 'created_at' => '2026-01-01 10:00:00']);

        foreach (['01:00:00', '01:03:04'] as $time) {
            $timeId = $this->addTime(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, ['Michael'], $time);
            $database->update('puzzle_solving_time', ['seconds_to_solve' => null, 'relay_result_id' => $relayId], ['id' => $timeId]);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $page = $browser->request('GET', '/en/pairs-and-teams/find-me/' . PlayerFixture::PLAYER_WITH_STRIPE . '?guest=g:michael');
        $relays = $page->filter('[data-testid="guest-claim-results"] [data-testid="relay-result"]');

        $this->assertResponseIsSuccessful();
        self::assertCount(2, $relays);
        self::assertStringContainsString('2 puzzles · total 02:03:04', $relays->first()->text());
        self::assertStringNotContainsString('Relax', $relays->text());

        // On a phone the total stands among the row's facts, not in three lines beside the puzzle's name
        self::assertCount(2, $relays->filter('.result-row-wide'));
        self::assertCount(2, $page->filter('[data-testid="guest-claim-results"] .result-row-labels .result-row-phone.result-row-relay'));
    }

    public function testThePlayerCannotAnswerTheirOwnClaimNorSeeAPrivatePersonsGuests(): void
    {
        $browser = self::createClient();
        $this->addTime(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, ['Michael'], '01:00:00');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/pairs-and-teams/find-me/' . PlayerFixture::PLAYER_WITH_STRIPE . '?guest=' . urlencode('g:michael'));
        $browser->submit($crawler->selectButton('Ask ' . PlayerFixture::PLAYER_WITH_STRIPE_NAME . ' to confirm')->form());

        $requestId = $this->value('SELECT id FROM guest_link_request');
        $browser->request('GET', '/en/pairs-and-teams/guest-link/' . $requestId);
        $this->assertResponseStatusCodeSame(404);

        // A private player's guests are nobody's business: the page and the ask are not found - for John, who is not on
        // her allow list (Michael is: PrivateProfileViewerFixture)
        $this->addTime(PlayerFixture::PLAYER_PRIVATE_USER_ID, ['John'], '01:30:00');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/pairs-and-teams/find-me/' . PlayerFixture::PLAYER_PRIVATE . '?guest=' . urlencode('g:john'));
        $this->assertResponseStatusCodeSame(404);
        $crawler = $browser->request('GET', '/en/pairs-and-teams/find-me');
        self::assertStringNotContainsString('“John”', $crawler->filter('[data-testid="guest-claims-candidates"]')->text());
    }

    /**
     * @param array<string> $groupPlayers
     */
    private function addTime(string $userId, array $groupPlayers, string $time): string
    {
        $timeId = Uuid::uuid7();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: $userId,
            puzzleId: PuzzleFixture::PUZZLE_1500_01,
            competitionId: null,
            time: $time,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $groupPlayers,
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        ));

        return $timeId->toString();
    }

    /**
     * @param array<string, string> $parameters
     */
    private function number(string $sql, array $parameters = []): int
    {
        $value = self::getContainer()->get(Connection::class)->fetchOne($sql, $parameters);
        assert(is_int($value));

        return $value;
    }

    private function value(string $sql): string
    {
        $value = self::getContainer()->get(Connection::class)->fetchOne($sql);
        assert(is_string($value));

        return $value;
    }
}

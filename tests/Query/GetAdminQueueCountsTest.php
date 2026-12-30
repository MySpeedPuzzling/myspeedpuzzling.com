<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Query\GetAdminQueueCounts;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionSeries;
use SpeedPuzzling\Web\Query\GetDuplicatePuzzleSignals;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetOAuth2ClientRequests;
use SpeedPuzzling\Web\Query\GetOrganizations;
use SpeedPuzzling\Web\Query\GetPuzzleApprovals;
use SpeedPuzzling\Web\Query\GetPuzzleBoxChanges;
use SpeedPuzzling\Web\Query\GetPuzzleBoxSuggestions;
use SpeedPuzzling\Web\Query\GetPuzzleChangeRequests;
use SpeedPuzzling\Web\Query\GetPuzzleMergeReviewQueue;
use SpeedPuzzling\Web\Query\GetSuspiciousTimeQueue;
use SpeedPuzzling\Web\Query\GetArtistClaims;
use SpeedPuzzling\Web\Message\ApproveArtistClaim;
use SpeedPuzzling\Web\Message\ClaimArtist;
use SpeedPuzzling\Web\Message\RequestArtistPage;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Results\AdminQueueCounts;
use SpeedPuzzling\Web\Results\OAuth2ClientRequestOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OAuth2ClientRequestStatus;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The backlog badges of the shield menu must say what each queue's own page says - one statement for all of them.
 */
final class GetAdminQueueCountsTest extends WebTestCase
{
    public function testEveryCountIsTheQueuesOwnCountForAnAdmin(): void
    {
        self::bootKernel();
        $counts = self::getContainer()->get(GetAdminQueueCounts::class)->forViewer(isAdmin: true);

        self::assertEquals($this->expected(isAdmin: true), $counts);
    }

    /**
     * docs/features/organizations/README.md: a pending organization counts, a draft never - not even one waiting for
     * approval (Cedar Grove, Willow Creek); publishing one submits it
     */
    public function testCompetitionApprovalsCountOrganizationsButNoDrafts(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $query = self::getContainer()->get(GetAdminQueueCounts::class);
        $before = $query->forViewer(isAdmin: true)->competitionApprovals;

        self::assertNotNull($before);

        // The Maple organization and its series wait for approval; Cedar and Willow are drafts
        $database->executeStatement('UPDATE organization SET approved_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OrganizationFixture::ORGANIZATION_MAPLE_PENDING]);
        self::assertSame($before - 1, $query->forViewer(isAdmin: true)->competitionApprovals);

        $database->executeStatement('UPDATE organization SET is_draft = false WHERE id = :id', ['id' => OrganizationFixture::ORGANIZATION_CEDAR_PENDING_DRAFT]);
        $database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT]);
        self::assertSame($before + 1, $query->forViewer(isAdmin: true)->competitionApprovals);

        $database->executeStatement('UPDATE competition_series SET is_draft = true WHERE id = :id', ['id' => OrganizationFixture::SERIES_MAPLE_PENDING]);
        self::assertSame($before, $query->forViewer(isAdmin: true)->competitionApprovals);
    }

    public function testAModeratorGetsTheirQueuesOnlyAndNoAdminCounts(): void
    {
        self::bootKernel();
        $counts = self::getContainer()->get(GetAdminQueueCounts::class)->forViewer(isAdmin: false);

        self::assertEquals($this->expected(isAdmin: false), $counts);
        self::assertNull($counts->competitionApprovals);
        self::assertNull($counts->oauth2Requests);
        self::assertNull($counts->duplicatePuzzleSignals);
        self::assertNull($counts->artistClaims);
    }

    /**
     * docs/features/artists/README.md "P6": claims and requests of artist pages waiting for an admin
     */
    public function testArtistClaimsCountTheWaitingOnes(): void
    {
        self::bootKernel();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $query = self::getContainer()->get(GetAdminQueueCounts::class);
        self::assertSame(0, $query->forViewer(isAdmin: true)->artistClaims);

        $claimId = Uuid::uuid7()->toString();
        $bus->dispatch(new ClaimArtist($claimId, PlayerFixture::PLAYER_REGULAR, ArtistFixture::ARTIST_CLARA, 'I painted it.', null));
        $bus->dispatch(new RequestArtistPage(Uuid::uuid7()->toString(), PlayerFixture::PLAYER_REGULAR, 'Iris Charcoal', 'Me.', null));
        self::assertSame(2, $query->forViewer(isAdmin: true)->artistClaims);

        $bus->dispatch(new ApproveArtistClaim($claimId, PlayerFixture::PLAYER_ADMIN));
        self::assertSame(1, $query->forViewer(isAdmin: true)->artistClaims);
    }

    public function testTheKeyMenuShowsTheBacklogToAnAdmin(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $counts = self::getContainer()->get(GetAdminQueueCounts::class)->forViewer(isAdmin: true);

        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();

        $badges = [
            'change-requests' => $counts->changeRequests,
            'merge-requests' => $counts->mergeRequests,
            'puzzle-approvals' => $counts->puzzleApprovals,
            'puzzle-boxes' => $counts->puzzleBoxes,
            'time-verification' => $counts->timeVerification,
            'competition-approvals' => $counts->competitionApprovals,
            'oauth2-requests' => $counts->oauth2Requests,
            'duplicate-puzzle-signals' => $counts->duplicatePuzzleSignals,
            'escalations' => $counts->escalations,
            'artist-claims' => $counts->artistClaims,
        ];
        // The fixtures leave something waiting in some queues and nothing in others - both colours are checked
        self::assertNotEmpty(array_filter($badges, static fn (null|int $count): bool => $count > 0));
        self::assertNotEmpty(array_filter($badges, static fn (null|int $count): bool => $count === 0));

        foreach ($badges as $key => $count) {
            $badge = $crawler->filter("[data-testid=\"queue-count-{$key}\"]");

            // Every queue shows its count - an empty one a green zero, a backlog in warning colour
            self::assertCount(1, $badge, $key);
            self::assertSame((string) $count, trim($badge->text()), $key);
            self::assertStringContainsString($count > 0 ? 'bg-warning' : 'bg-success', (string) $badge->attr('class'), $key);
        }
    }

    public function testAModeratorSeesTheirBadgesButNoAdminOnes(): void
    {
        $browser = self::createClient();
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();

        foreach (['competition-approvals', 'oauth2-requests', 'duplicate-puzzle-signals', 'escalations', 'artist-claims'] as $key) {
            self::assertCount(0, $crawler->filter("[data-testid=\"queue-count-{$key}\"]"), $key);
        }
    }

    public function testNobodyElsePaysForTheCounts(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid^="queue-count-"]'));
    }

    private function expected(bool $isAdmin): AdminQueueCounts
    {
        $container = self::getContainer();

        // Events, series and organizations waiting for approval - never drafts (docs/features/organizations/README.md)
        $competitionApprovals = count($container->get(GetCompetitionEvents::class)->allUnapproved())
            + count($container->get(GetCompetitionSeries::class)->allUnapproved())
            + count($container->get(GetOrganizations::class)->allUnapproved());
        $oauth2Requests = count(array_filter(
            $container->get(GetOAuth2ClientRequests::class)->all(),
            static fn (OAuth2ClientRequestOverview $request): bool => $request->status === OAuth2ClientRequestStatus::Pending->value,
        ));

        return new AdminQueueCounts(
            changeRequests: $container->get(GetPuzzleChangeRequests::class)->countByStatus(includeSecret: $isAdmin)['pending'],
            mergeRequests: $container->get(GetPuzzleMergeReviewQueue::class)->countPending(),
            puzzleApprovals: $container->get(GetPuzzleApprovals::class)->countPending(),
            puzzleBoxes: $container->get(GetPuzzleBoxSuggestions::class)->countPending() + $container->get(GetPuzzleBoxChanges::class)->countPending(),
            timeVerification: $container->get(GetSuspiciousTimeQueue::class)->countPending($isAdmin),
            competitionApprovals: $isAdmin ? $competitionApprovals : null,
            oauth2Requests: $isAdmin ? $oauth2Requests : null,
            duplicatePuzzleSignals: $isAdmin ? $container->get(GetDuplicatePuzzleSignals::class)->openCountsByStrength()['strong'] : null,
            escalations: $isAdmin ? $container->get(GetModerationEscalations::class)->countWaitingForTeam() : null,
            artistClaims: $isAdmin ? $container->get(GetArtistClaims::class)->countPending() : null,
        );
    }
}

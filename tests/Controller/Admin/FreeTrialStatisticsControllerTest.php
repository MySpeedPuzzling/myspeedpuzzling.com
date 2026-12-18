<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StoreSubscription;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\StoreBilling\StoreSnapshots;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class FreeTrialStatisticsControllerTest extends WebTestCase
{
    /**
     * One render, every block: web trials in each outcome, an iPhone trial still running, an Android trial that turned
     * paid, one that lapsed, and a sandbox, a marked-as-test and a pending one that must not count.
     */
    public function testAdminSeesWhatBecameOfWebAndAppTrials(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $container = $browser->getContainer();

        $container->get(Connection::class)->executeStatement(
            "INSERT INTO membership (id, player_id, created_at, granted_until, trial_started_at, trial_ends_at, trial_source, trial_converted_at, stripe_subscription_id) VALUES
                ('018d0000-0000-0000-0000-0000000000c1', :subscribed, " . TestClock::SQL_NOW . " - INTERVAL '20 days', " . TestClock::SQL_NOW . " - INTERVAL '10 days', " . TestClock::SQL_NOW . " - INTERVAL '20 days', " . TestClock::SQL_NOW . " - INTERVAL '10 days', 'membership_page', " . TestClock::SQL_NOW . " - INTERVAL '5 days', 'sub_test_trial'),
                ('018d0000-0000-0000-0000-0000000000c2', :running, " . TestClock::SQL_NOW . " - INTERVAL '2 days', " . TestClock::SQL_NOW . " + INTERVAL '8 days', " . TestClock::SQL_NOW . " - INTERVAL '2 days', " . TestClock::SQL_NOW . " + INTERVAL '8 days', 'offer_modal', NULL, NULL),
                ('018d0000-0000-0000-0000-0000000000c3', :ended, " . TestClock::SQL_NOW . " - INTERVAL '40 days', " . TestClock::SQL_NOW . " - INTERVAL '30 days', " . TestClock::SQL_NOW . " - INTERVAL '40 days', " . TestClock::SQL_NOW . " - INTERVAL '30 days', 'offer_modal', NULL, NULL)",
            ['subscribed' => PlayerFixture::PLAYER_REGULAR, 'running' => PlayerFixture::PLAYER_PRIVATE, 'ended' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        $container->get(Connection::class)->executeStatement(
            "INSERT INTO player_modal_impression (id, player_id, modal, displayed_at, seen_at) VALUES
                ('018d0000-0000-0000-0000-0000000000b1', :first, 'free_trial_offer', " . TestClock::SQL_NOW . ", " . TestClock::SQL_NOW . "),
                ('018d0000-0000-0000-0000-0000000000b2', :second, 'free_trial_offer', " . TestClock::SQL_NOW . ", NULL)",
            ['first' => PlayerFixture::PLAYER_REGULAR, 'second' => PlayerFixture::PLAYER_PRIVATE],
        );

        $entityManager = $container->get(EntityManagerInterface::class);
        $trialStart = TestClock::now()->modify('-3 days');
        $entityManager->persist(new StoreSubscription(Uuid::uuid7(), StoreKind::AppStore, 'apple-trial', TestClock::now(), StoreSnapshots::make(storeKey: 'apple-trial', offerPhase: 'free_trial', startedAt: $trialStart)));
        $turnedPaid = new StoreSubscription(Uuid::uuid7(), StoreKind::GooglePlay, 'google-trial', TestClock::now(), StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'google-trial', offerPhase: 'free_trial', startedAt: $trialStart));
        $turnedPaid->applySnapshot(StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'google-trial', expiresAt: TestClock::now()->modify('+1 month'), startedAt: $trialStart), TestClock::now());
        $entityManager->persist($turnedPaid);
        // Cancelled during the trial and lapsed - even with no offer phase reported any more it never ran past the trial
        $trialEnd = TestClock::now()->modify('-1 hour');
        $lapsed = new StoreSubscription(Uuid::uuid7(), StoreKind::GooglePlay, 'google-lapsed', TestClock::now()->modify('-8 days'), StoreSnapshots::make(store: StoreKind::GooglePlay, storeKey: 'google-lapsed', expiresAt: $trialEnd, offerPhase: 'free_trial', startedAt: $trialStart));
        $lapsed->applySnapshot(StoreSnapshots::make(state: StoreSubscriptionState::Expired, store: StoreKind::GooglePlay, storeKey: 'google-lapsed', expiresAt: $trialEnd, startedAt: $trialStart), TestClock::now());
        $entityManager->persist($lapsed);
        // A real purchase an admin marked as a test (Store subscriptions page) - not a trial either
        $markedAsTest = new StoreSubscription(Uuid::uuid7(), StoreKind::AppStore, 'apple-marked-test', TestClock::now(), StoreSnapshots::make(storeKey: 'apple-marked-test', offerPhase: 'free_trial', startedAt: $trialStart));
        $markedAsTest->markAsTest(TestClock::now());
        $entityManager->persist($markedAsTest);
        // A purchase still pending never had access - no trial yet
        $entityManager->persist(new StoreSubscription(Uuid::uuid7(), StoreKind::AppStore, 'apple-pending', TestClock::now(), StoreSnapshots::make(state: StoreSubscriptionState::Pending, storeKey: 'apple-pending', offerPhase: 'free_trial', startedAt: $trialStart)));
        $entityManager->persist(new StoreSubscription(Uuid::uuid7(), StoreKind::AppStore, 'apple-sandbox', TestClock::now(), StoreSnapshots::make(storeKey: 'apple-sandbox', environment: StoreEnvironment::Sandbox, offerPhase: 'free_trial', startedAt: $trialStart)));
        $entityManager->flush();

        $crawler = $browser->request('GET', '/admin/free-trial');

        $this->assertResponseIsSuccessful();

        // Funnel: 3 web + 3 app trials (sandbox, marked as a test and pending left out); rate = 2 subscribed of 4 decided
        $tile = static fn (string $key): string => $crawler->filter('[data-testid="tile-' . $key . '"] [data-testid="tile-value"]')->text();
        self::assertSame('6', $tile('started'));
        self::assertSame('2', $tile('in-trial'));
        self::assertSame('2', $tile('subscribed'));
        self::assertSame('2', $tile('ended'));
        self::assertSame('50.0 %', $tile('rate'));
        self::assertStringContainsString('2 of them still subscribed today', $crawler->filter('[data-testid="tile-subscribed"]')->text());

        // Columns: Started, In trial, Subscribed, Ended, Rate
        $cells = static fn (Crawler $row): array => $row->filter('td')->each(static fn (Crawler $cell): string => trim($cell->text()));
        $months = $crawler->filter('[data-testid="free-trial-months"] tbody tr');
        self::assertSame('2026-10', $months->eq(0)->attr('data-month'), 'newest month first');
        self::assertSame(['Oct 2026', '4', '2', '1', '1', '50.0 %'], $cells($months->eq(0)));
        self::assertSame(['Sep 2026', '2', '0', '1', '1', '50.0 %'], $cells($months->eq(1)));

        $platforms = $crawler->filter('[data-testid="free-trial-platforms"]');
        self::assertSame(['3', '1', '1', '1', '50.0 %'], array_slice($cells($platforms->filter('tr[data-platform="web"]')), 1));
        self::assertSame(['1', '1', '0', '0', '-'], array_slice($cells($platforms->filter('tr[data-platform="app_store"]')), 1));
        self::assertSame(['2', '0', '1', '1', '50.0 %'], array_slice($cells($platforms->filter('tr[data-platform="google_play"]')), 1));
        self::assertSame('2', $cells($platforms->filter('tr[data-place="offer_modal"]'))[1]);
        self::assertStringContainsString('shown to 2 players', $platforms->filter('tr[data-place="offer_modal"]')->text());

        $offerModal = $crawler->filter('[data-testid="announcement-modals"] tr[data-modal="free_trial_offer"] td');
        self::assertSame('Free trial offer', $offerModal->eq(0)->text());
        self::assertSame('2', $offerModal->eq(1)->text());
        self::assertSame('50 %', $offerModal->eq(2)->text());
    }

    public function testPlayersHaveNoBusinessHere(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/admin/free-trial');

        $this->assertResponseStatusCodeSame(403);
    }
}

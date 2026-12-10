<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\ConsoleCommands\AwardSantaClausConsoleCommand;
use SpeedPuzzling\Web\Events\GiftVouchersPurchased;
use SpeedPuzzling\Web\Message\AwardSantaClaus;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\RecordGiftVoucherPurchase;
use SpeedPuzzling\Web\MessageHandler\AwardSantaClausHandler;
use SpeedPuzzling\Web\MessageHandler\AwardSantaClausWhenGiftVouchersPurchased;
use SpeedPuzzling\Web\MessageHandler\RecalculateBadgesForPlayerHandler;
use SpeedPuzzling\Web\Repository\VoucherPurchaseRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\BadgeTier;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Santa Claus (docs/features/badges.md "Santa Claus"): a gift voucher bought in December - in the buyer's time zone -
 * earns the single-tier achievement once, dated at the payment, unrevealed; the evaluation never takes it away.
 */
final class AwardSantaClausHandlerTest extends KernelTestCase
{
    private const string BUYER = PlayerFixture::PLAYER_REGULAR;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private EntityManagerInterface $entityManager;
    private int $purchases = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->buyerLivesIn('Europe/Prague', 'cz');
    }

    public function testAPurchaseInDecemberEarnsItDatedAtThePaymentAndUnrevealed(): void
    {
        $this->purchase('2026-12-10 10:00:00');

        $rows = $this->santaRows();
        self::assertCount(1, $rows);
        self::assertNull($rows[0]['tier']);
        self::assertSame('2026-12-10 10:00:00', $rows[0]['earned_at']);
        self::assertNull($rows[0]['revealed_at']);
    }

    public function testAPurchaseOutsideDecemberEarnsNothing(): void
    {
        $this->purchase('2026-11-20 10:00:00');
        $this->purchase('2027-01-02 10:00:00');

        self::assertCount(0, $this->santaRows());
    }

    public function testDecemberIsTheBuyersOwnDecember(): void
    {
        // 30 Nov 23:30 UTC = 1 Dec 00:30 in Prague
        $this->purchase('2026-11-30 23:30:00');
        self::assertCount(1, $this->santaRows());
    }

    public function testTheLastEveningOfDecemberCountsWestOfUtc(): void
    {
        $this->buyerLivesIn('America/New_York', 'us');

        // 1 Jan 03:00 UTC = 31 Dec 22:00 in New York
        $this->purchase('2027-01-01 03:00:00');
        self::assertCount(1, $this->santaRows());
    }

    public function testWithoutATimeZoneTheCountryDecides(): void
    {
        $this->buyerLivesIn(null, 'cz');

        // 31 Dec 23:30 UTC = 1 Jan 00:30 in Prague: too late
        $this->purchase('2026-12-31 23:30:00');
        self::assertCount(0, $this->santaRows());
    }

    public function testItIsEarnedOnceForEver(): void
    {
        $this->purchase('2026-12-10 10:00:00');
        $this->purchase('2026-12-20 10:00:00');
        $this->purchase('2027-12-05 10:00:00');

        $rows = $this->santaRows();
        self::assertCount(1, $rows);
        self::assertSame('2026-12-10 10:00:00', $rows[0]['earned_at']);
    }

    public function testARefundedPurchaseEarnsNothing(): void
    {
        $purchaseId = $this->purchase('2026-12-10 10:00:00', award: false);
        $this->database->executeStatement('UPDATE voucher_purchase SET refunded_at = :at WHERE id = :id', [
            'at' => '2026-12-11 10:00:00',
            'id' => $purchaseId,
        ]);
        $this->entityManager->clear();

        $this->award($purchaseId);

        self::assertCount(0, $this->santaRows());
    }

    public function testTheEvaluationKeepsItAndCountsItsPoints(): void
    {
        $this->purchase('2026-12-10 10:00:00');

        (self::getContainer()->get(RecalculateBadgesForPlayerHandler::class))(new RecalculateBadgesForPlayer(self::BUYER));
        $this->entityManager->flush();

        self::assertCount(1, $this->santaRows());

        $expected = 0;
        foreach ($this->database->fetchFirstColumn('SELECT tier FROM badge WHERE player_id = :id', ['id' => self::BUYER]) as $tier) {
            $expected += is_numeric($tier) ? BadgeTier::from((int) $tier)->points() : BadgeTier::SINGLE_TIER_POINTS;
        }

        $points = $this->database->fetchOne('SELECT achievement_points FROM player WHERE id = :id', ['id' => self::BUYER]);
        self::assertTrue(is_numeric($points));
        self::assertSame($expected, (int) $points);
    }

    public function testTheOneOffCommandAwardsThePurchasesMadeBeforeItExisted(): void
    {
        $this->purchase('2026-12-09 18:00:00', award: false);
        self::assertCount(0, $this->santaRows());

        $tester = new CommandTester(self::getContainer()->get(AwardSantaClausConsoleCommand::class));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $this->runQueuedAwards();
        self::assertCount(1, $this->santaRows());

        // A re-run adds nothing
        $tester->execute([]);
        $this->runQueuedAwards();
        self::assertCount(1, $this->santaRows());
    }

    public function testTheBuyersVoucherEmailNeverWaitsForTheAward(): void
    {
        $purchaseId = $this->purchase('2026-12-10 10:00:00', award: false);
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();

        $purchase = self::getContainer()->get(VoucherPurchaseRepository::class)->get($purchaseId);
        (self::getContainer()->get(AwardSantaClausWhenGiftVouchersPurchased::class))(new GiftVouchersPurchased($purchase->id));

        // The event's handler only queues the award: nothing it does can fail the event (and roll back the e-mail)
        $queued = array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent());
        self::assertEquals([new AwardSantaClaus($purchaseId)], $queued);
        self::assertCount(0, $this->santaRows());
    }

    private function buyerLivesIn(null|string $timezone, string $country): void
    {
        $this->database->executeStatement('UPDATE player SET timezone = :timezone, country = :country WHERE id = :id', [
            'timezone' => $timezone,
            'country' => $country,
            'id' => self::BUYER,
        ]);
        $this->entityManager->clear();
    }

    private function purchase(string $paidAtUtc, bool $award = true): string
    {
        $this->purchases++;
        $sessionId = 'cs_test_santa_' . $this->purchases;
        $this->messageBus->dispatch(new RecordGiftVoucherPurchase(
            checkoutSessionId: $sessionId,
            paymentIntentId: 'pi_test_santa_' . $this->purchases,
            playerId: self::BUYER,
            months: 3,
            quantity: 1,
            amountTotal: 1800,
            currency: 'eur',
            locale: 'en',
            paidAt: new DateTimeImmutable($paidAtUtc),
        ));

        $purchase = self::getContainer()->get(VoucherPurchaseRepository::class)->findByCheckoutSessionId($sessionId);
        self::assertNotNull($purchase);
        $purchaseId = $purchase->id->toString();

        if ($award) {
            $this->award($purchaseId);
        }

        return $purchaseId;
    }

    /**
     * Both are routed async: the event's handler runs here and queues AwardSantaClaus (in memory in tests), whose
     * handler runs here too
     */
    private function award(string $purchaseId): void
    {
        $purchase = self::getContainer()->get(VoucherPurchaseRepository::class)->get($purchaseId);
        (self::getContainer()->get(AwardSantaClausWhenGiftVouchersPurchased::class))(new GiftVouchersPurchased($purchase->id));
        $this->runQueuedAwards();
    }

    private function runQueuedAwards(): void
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $handler = self::getContainer()->get(AwardSantaClausHandler::class);

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof AwardSantaClaus) {
                $handler($message);
                $this->entityManager->flush();
            }
        }

        $transport->reset();
        $this->entityManager->clear();
    }

    /**
     * @return list<array{tier: null|int, earned_at: string, revealed_at: null|string}>
     */
    private function santaRows(): array
    {
        /** @var list<array{tier: null|int, earned_at: string, revealed_at: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            "SELECT tier, earned_at, revealed_at FROM badge WHERE player_id = :id AND type = 'santa_claus'",
            ['id' => self::BUYER],
        );

        return $rows;
    }
}

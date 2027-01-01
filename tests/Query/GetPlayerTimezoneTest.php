<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerTimezone;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The clock of the player a page is about is asked for by several parts of the page (docs/features/player-timezone.md)
 */
final class GetPlayerTimezoneTest extends KernelTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;

    private GetPlayerTimezone $zones;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->zones = self::getContainer()->get(GetPlayerTimezone::class);
    }

    public function testARequestReadsItOnceAndTheNextOneAnew(): void
    {
        $this->store('Pacific/Auckland');
        self::assertSame(['Pacific/Auckland', 'Pacific/Auckland', 1], $this->askedTwice());

        // The worker lives on, the request does not
        $this->store('America/Los_Angeles');
        $this->zones->reset();
        self::assertSame(['America/Los_Angeles', 'America/Los_Angeles', 1], $this->askedTwice());

        // "Nobody knows" is an answer too
        $this->store(null);
        $this->zones->reset();
        self::assertSame([null, null, 1], $this->askedTwice());
    }

    public function testAPageThatReadThePlayerAsksNothingAndItsProfileDoesNotCarryTheZone(): void
    {
        foreach (['Pacific/Auckland', null] as $zone) {
            $this->store($zone);
            $this->zones->reset();
            self::assertNull(self::getContainer()->get(GetPlayerProfile::class)->byId(self::PLAYER)->timezone, 'Private');
            self::assertSame([$zone, $zone, 0], $this->askedTwice());
        }
    }

    private function store(null|string $zone): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET timezone = :zone, country = NULL WHERE id = :id', ['zone' => $zone, 'id' => self::PLAYER]);
    }

    /**
     * @return array{null|string, null|string, int} both answers and what they cost
     */
    private function askedTwice(): array
    {
        $statements = self::getContainer()->get('doctrine.debug_data_holder');
        $statements->reset();
        $answers = [$this->zones->of(self::PLAYER)?->getName(), $this->zones->of(strtoupper(self::PLAYER))?->getName()];

        return [...$answers, count($statements->getData()['default'] ?? [])];
    }
}

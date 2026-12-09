<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Exceptions\PrivateOwnerMustConfirmPuzzledPublicPage;
use SpeedPuzzling\Web\Message\ChangePuzzledPublicPage;
use SpeedPuzzling\Web\Query\GetPuzzledPublicPage;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * ChangePuzzledPublicPage (docs/features/puzzled-2026.md "The public page"): off by default, the owner turns it on and
 * off; a private owner only after the warning, and an owner who goes private after turning it on closes it until they
 * confirm (like a gallery shared by link).
 */
final class ChangePuzzledPublicPageHandlerTest extends KernelTestCase
{
    private Connection $database;
    private MessageBusInterface $bus;
    private GetPuzzledPublicPage $publicPage;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->database = $container->get(Connection::class);
        $this->bus = $container->get(MessageBusInterface::class);
        $this->publicPage = $container->get(GetPuzzledPublicPage::class);
    }

    public function testOffByDefaultThenOnAndOff(): void
    {
        $ownerId = $this->ownerWithAYear('pubonoff');

        self::assertFalse($this->isOpen($ownerId));
        self::assertFalse(self::getContainer()->get(GetYearRecap::class)->forOwner($ownerId, 2026)?->publicPageOpen);

        $this->bus->dispatch(new ChangePuzzledPublicPage($ownerId, 2026, enabled: true));
        self::assertTrue($this->isOpen($ownerId));
        self::assertTrue(self::getContainer()->get(GetYearRecap::class)->forOwner($ownerId, 2026)?->publicPageOpen);
        self::assertNotNull($this->column($ownerId, 'public_page_enabled_at'));

        // Turned on twice: nothing changes
        $this->bus->dispatch(new ChangePuzzledPublicPage($ownerId, 2026, enabled: true));
        self::assertTrue($this->isOpen($ownerId));

        $this->bus->dispatch(new ChangePuzzledPublicPage($ownerId, 2026, enabled: false));
        self::assertFalse($this->isOpen($ownerId));
        self::assertNull($this->column($ownerId, 'public_page_enabled_at'));
    }

    public function testAPrivateOwnerTurnsItOnOnlyAfterTheWarning(): void
    {
        $ownerId = $this->ownerWithAYear('pubprivate', private: true);

        try {
            $this->bus->dispatch(new ChangePuzzledPublicPage($ownerId, 2026, enabled: true));
            self::fail('A private owner opened the page without the warning.');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(PrivateOwnerMustConfirmPuzzledPublicPage::class, $exception->getPrevious());
        }

        self::assertFalse($this->isOpen($ownerId));
        self::assertFalse((bool) $this->column($ownerId, 'public_page_enabled'));

        $this->bus->dispatch(new ChangePuzzledPublicPage($ownerId, 2026, enabled: true, privateOwnerConfirmed: true));
        self::assertTrue($this->isOpen($ownerId));

        // Off forgets the confirmation: turning it on again asks again
        $this->bus->dispatch(new ChangePuzzledPublicPage($ownerId, 2026, enabled: false));
        self::assertFalse((bool) $this->column($ownerId, 'public_page_confirmed_while_private'));
        $this->expectException(HandlerFailedException::class);
        $this->bus->dispatch(new ChangePuzzledPublicPage($ownerId, 2026, enabled: true));
    }

    /**
     * Turned on while public, then the profile went private: the owner never saw the warning, so the page is closed
     * until they confirm it
     */
    public function testGoingPrivateClosesThePageUntilConfirmed(): void
    {
        $ownerId = $this->ownerWithAYear('pubwentprivate');
        $this->bus->dispatch(new ChangePuzzledPublicPage($ownerId, 2026, enabled: true));
        self::assertTrue($this->isOpen($ownerId));

        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => $ownerId]);
        // A later request: the owner is read afresh (the test's one entity manager still holds them as public)
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertFalse($this->isOpen($ownerId));
        self::assertFalse(self::getContainer()->get(GetYearRecap::class)->forOwner($ownerId, 2026)?->publicPageOpen);

        $this->bus->dispatch(new ChangePuzzledPublicPage($ownerId, 2026, enabled: true, privateOwnerConfirmed: true));
        self::assertTrue($this->isOpen($ownerId));
    }

    private function ownerWithAYear(string $code, bool $private = false): string
    {
        $ownerId = YearRecapSeeding::player($this->database, $code, private: $private);
        YearRecapSeeding::result($this->database, $ownerId, PuzzleFixture::PUZZLE_500_01, '2026-04-04 10:00:00');
        self::getContainer()->get(EnsureYearRecap::class)->ensure($ownerId, 2026);

        return $ownerId;
    }

    private function isOpen(string $ownerId): bool
    {
        // The handler only persists - the bus's transaction middleware flushed it, so a fresh read sees it
        return $this->publicPage->byPlayerId($ownerId, 2026, null)->isOpen ?? false;
    }

    private function column(string $ownerId, string $column): mixed
    {
        return $this->database->fetchOne("SELECT {$column} FROM player_year_recap WHERE player_id = :id AND year = 2026", ['id' => $ownerId]);
    }
}

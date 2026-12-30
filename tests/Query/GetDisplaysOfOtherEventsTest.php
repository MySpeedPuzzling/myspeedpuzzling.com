<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetDisplaysOfOtherEvents;
use SpeedPuzzling\Web\Results\DisplayOfAnotherEvent;
use SpeedPuzzling\Web\Results\DisplaysOfOtherEvents;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\CreatesCompetitionDisplays;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\DisplayKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * OrganizationFixture: PLAYER_WITH_STRIPE runs Riverbend (Lantern nights +22, the draft +36, +50 days; the open +60 days)
 * and the draft night of no organization (+25 days); PLAYER_WITH_FAVORITES is in Riverbend's team only.
 */
final class GetDisplaysOfOtherEventsTest extends KernelTestCase
{
    use CreatesCompetitionDisplays;

    private const string HERE = OrganizationFixture::EDITION_LANTERN_DRAFT;

    public function testASeriesListsTheNewestDisplayOfEachNameAndKindTheOwnSeriesFirst(): void
    {
        self::bootKernel();
        $this->display(OrganizationFixture::EDITION_LANTERN_1, 'Hall');
        $this->display(OrganizationFixture::EDITION_LANTERN_1, 'hall', DisplayKind::Overlay);
        // The last date has one of the three screens - the other two are found on the date before
        $this->display(OrganizationFixture::EDITION_LANTERN_1, 'Entrance');
        $this->display(OrganizationFixture::EDITION_LANTERN_2, 'Hall');
        $this->display(OrganizationFixture::COMPETITION_RIVERBEND_OPEN, 'Hall');
        $this->display(OrganizationFixture::COMPETITION_DRAFT_NIGHT, 'Hall');
        $this->display(self::HERE, 'Its own');
        // Two of the same name and kind in one event are two displays - their language tells them apart
        $this->display(OrganizationFixture::COMPETITION_RIVERBEND_OPEN, 'Hall', locale: 'de');

        $displays = $this->of(PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertSame([
            // The same series, then the same organization though its event is newer, then the others
            ['Lantern Night Two', 'Hall', DisplayKind::Screen],
            ['Lantern Night One', 'hall', DisplayKind::Overlay],
            ['Lantern Night One', 'Entrance', DisplayKind::Screen],
            ['Riverbend Spring Open', 'Hall', DisplayKind::Screen],
            ['Riverbend Spring Open', 'Hall', DisplayKind::Screen],
            ['Birchwood Puzzle Draft Night', 'Hall', DisplayKind::Screen],
        ], self::rows($displays->newest));
        self::assertSame([], $displays->more);

        self::assertSame(OrganizationFixture::SERIES_LANTERN_NIGHTS_NAME, $displays->newest[0]->seriesName);
        self::assertSame(['en', 'de'], array_column(array_slice($displays->newest, 3, 2), 'locale'));
        self::assertSame([false, false, false, false, false, true], array_column($displays->newest, 'isDraft'));
        self::assertCount(6, array_unique(array_column($displays->newest, 'copyId')));

        // In Riverbend's team: its events, not the other ones of the same person
        self::assertSame(
            ['Lantern Night Two', 'Lantern Night One', 'Lantern Night One', 'Riverbend Spring Open', 'Riverbend Spring Open'],
            array_column($this->of(PlayerFixture::PLAYER_WITH_FAVORITES)->newest, 'eventName'),
        );
        // An admin edits every event and is offered those of the same organization
        self::assertCount(5, $this->of(PlayerFixture::PLAYER_ADMIN, isAdmin: true)->newest);
        // Who runs no other event gets nothing
        self::assertSame([], $this->of(PlayerFixture::PLAYER_PRIVATE)->newest);
    }

    public function testMoreThanEightWaitBehindMoreDisplays(): void
    {
        self::bootKernel();

        for ($i = 1; $i <= 10; $i++) {
            $this->display(OrganizationFixture::EDITION_LANTERN_1, 'Screen ' . $i);
        }

        $displays = $this->of(PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertCount(GetDisplaysOfOtherEvents::NEWEST, $displays->newest);
        self::assertCount(2, $displays->more);
    }

    private function of(string $playerId, bool $isAdmin = false): DisplaysOfOtherEvents
    {
        return self::getContainer()->get(GetDisplaysOfOtherEvents::class)->forEvent(self::HERE, $playerId, $isAdmin);
    }

    private function display(string $competitionId, string $name, DisplayKind $kind = DisplayKind::Screen, string $locale = 'en'): void
    {
        $token = self::createDisplay($competitionId, kind: $kind);
        self::getContainer()->get(Connection::class)->update('competition_display', ['name' => $name, 'locale' => $locale], ['token' => $token]);
    }

    /**
     * @param list<DisplayOfAnotherEvent> $displays
     * @return list<array{string, string, DisplayKind}>
     */
    private static function rows(array $displays): array
    {
        return array_map(static fn (DisplayOfAnotherEvent $display): array => [$display->eventName, $display->name, $display->kind], $displays);
    }
}

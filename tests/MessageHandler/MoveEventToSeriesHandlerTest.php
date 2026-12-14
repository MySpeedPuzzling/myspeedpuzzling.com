<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionSlugTaken;
use SpeedPuzzling\Web\Exceptions\EditionAlreadyInSeries;
use SpeedPuzzling\Web\Exceptions\EditionNotMovableIntoDraft;
use SpeedPuzzling\Web\Exceptions\InvalidCompetitionSlug;
use SpeedPuzzling\Web\Exceptions\RejectedEventNotMovable;
use SpeedPuzzling\Web\Exceptions\RejectedSeriesTakesNoEvents;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddEdition;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\MoveEventToSeries;
use SpeedPuzzling\Web\Message\PublishEventIntoSeries;
use SpeedPuzzling\Web\Query\GetEventUrlRedirect;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\EventUrlPath;
use SpeedPuzzling\Web\Value\UnpublishBlocker;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/organizations/README.md "Restructuring tools": an edition moves to another series with its rounds; its
 * slug stays unless taken there; its place follows the new series where it was the old one's (P21); its old addresses
 * redirect; its visibility is the new series'. A one-time event becomes a date of a series the same way.
 */
final class MoveEventToSeriesHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private CompetitionRepository $competitionRepository;
    private GetEventUrlRedirect $getEventUrlRedirect;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->competitionRepository = self::getContainer()->get(CompetitionRepository::class);
        $this->getEventUrlRedirect = self::getContainer()->get(GetEventUrlRedirect::class);
    }

    public function testTheEditionMovesWithItsRoundsAndItsOldAddressesRedirect(): void
    {
        $roundId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddCompetitionRound(
            roundId: $roundId,
            competitionId: OrganizationFixture::EDITION_LANTERN_1,
            name: 'Night Round',
            minutesLimit: 60,
            startsAt: TestClock::now()->modify('+22 days 23:00'),
            timezone: 'America/New_York',
            badgeBackgroundColor: null,
            badgeTextColor: null,
        ));

        $this->move(OrganizationFixture::EDITION_LANTERN_1, OrganizationFixture::SERIES_RIVERBEND_VIRTUAL);

        $edition = $this->competitionRepository->get(OrganizationFixture::EDITION_LANTERN_1);
        self::assertSame(OrganizationFixture::SERIES_RIVERBEND_VIRTUAL, $edition->series?->id->toString());
        self::assertSame('lantern-night-one', $edition->slug);
        // Its place was its old series' - it takes the new series' (online, no place)
        self::assertTrue($edition->isOnline);
        self::assertNull($edition->location);

        self::assertSame(
            ['route' => 'edition_detail', 'params' => ['seriesSlug' => OrganizationFixture::SERIES_RIVERBEND_VIRTUAL_SLUG, 'editionSlug' => 'lantern-night-one']],
            $this->getEventUrlRedirect->target(EventUrlPath::edition(OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG, 'lantern-night-one')),
        );
        self::assertSame(
            ['route' => 'edition_round_results', 'params' => ['seriesSlug' => OrganizationFixture::SERIES_RIVERBEND_VIRTUAL_SLUG, 'editionSlug' => 'lantern-night-one', 'roundSlug' => 'night-round']],
            $this->getEventUrlRedirect->target(EventUrlPath::editionRound(OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG, 'lantern-night-one', 'night-round')),
        );

        // The round is still the edition's
        $roundCompetition = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT competition_id FROM competition_round WHERE id = :id',
            ['id' => $roundId->toString()],
        );
        self::assertSame(OrganizationFixture::EDITION_LANTERN_1, $roundCompetition);
    }

    public function testAPlaceChangedForTheEditionStays(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE competition SET location = 'Riverbend Library' WHERE id = :id", ['id' => OrganizationFixture::EDITION_LANTERN_2]);

        $this->move(OrganizationFixture::EDITION_LANTERN_2, OrganizationFixture::SERIES_HARBOR_CLUB_MEETS);

        $edition = $this->competitionRepository->get(OrganizationFixture::EDITION_LANTERN_2);
        self::assertSame('Riverbend Library', $edition->location);
        // The country was the old series' - it follows the new one
        self::assertSame('ie', $edition->locationCountryCode);
    }

    public function testASlugTakenInTheTargetNeedsANewOne(): void
    {
        $this->messageBus->dispatch(new AddEdition(
            competitionId: Uuid::uuid7(),
            seriesId: OrganizationFixture::SERIES_RIVERBEND_VIRTUAL,
            name: 'Lantern Night One',
            dateFrom: null,
            dateTo: null,
            registrationLink: null,
            resultsLink: null,
            slug: 'lantern-night-one',
        ));

        try {
            $this->move(OrganizationFixture::EDITION_LANTERN_1, OrganizationFixture::SERIES_RIVERBEND_VIRTUAL);
            self::fail('A taken slug must be refused');
        } catch (CompetitionSlugTaken) {
            self::assertSame(OrganizationFixture::SERIES_LANTERN_NIGHTS, $this->competitionRepository->get(OrganizationFixture::EDITION_LANTERN_1)->series?->id->toString());
        }

        $this->move(OrganizationFixture::EDITION_LANTERN_1, OrganizationFixture::SERIES_RIVERBEND_VIRTUAL, 'lantern-night-one-online');

        $edition = $this->competitionRepository->get(OrganizationFixture::EDITION_LANTERN_1);
        self::assertSame('lantern-night-one-online', $edition->slug);
        self::assertSame(
            ['route' => 'edition_detail', 'params' => ['seriesSlug' => OrganizationFixture::SERIES_RIVERBEND_VIRTUAL_SLUG, 'editionSlug' => 'lantern-night-one-online']],
            $this->getEventUrlRedirect->target(EventUrlPath::edition(OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG, 'lantern-night-one')),
        );
    }

    public function testAnInvalidNewSlugIsRefused(): void
    {
        $this->expectException(InvalidCompetitionSlug::class);

        $this->move(OrganizationFixture::EDITION_LANTERN_1, OrganizationFixture::SERIES_RIVERBEND_VIRTUAL, 'Not A Slug');
    }

    public function testVisibilityFollowsTheTargetSeries(): void
    {
        $isPubliclyVisible = self::getContainer()->get(IsCompetitionPubliclyVisible::class);
        self::assertTrue($isPubliclyVisible->check(OrganizationFixture::EDITION_LANTERN_1));

        $this->move(OrganizationFixture::EDITION_LANTERN_1, OrganizationFixture::SERIES_QUIET_PINES_DRAFT);

        self::assertFalse($isPubliclyVisible->check(OrganizationFixture::EDITION_LANTERN_1));
    }

    public function testADraftSeriesTakesNoEditionPeopleJoined(): void
    {
        $this->messageBus->dispatch(new JoinCompetition(OrganizationFixture::EDITION_LANTERN_2, PlayerFixture::PLAYER_REGULAR));

        try {
            $this->move(OrganizationFixture::EDITION_LANTERN_2, OrganizationFixture::SERIES_QUIET_PINES_DRAFT);
            self::fail('A draft series must not take an edition somebody joined');
        } catch (EditionNotMovableIntoDraft $exception) {
            self::assertSame([UnpublishBlocker::Participants], $exception->blockers);
        }

        self::assertSame(OrganizationFixture::SERIES_LANTERN_NIGHTS, $this->competitionRepository->get(OrganizationFixture::EDITION_LANTERN_2)->series?->id->toString());
    }

    public function testAOneTimeEventBecomesADateOfTheSeriesWithItsFollowersAndOldAddress(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $event = OrganizationFixture::COMPETITION_RIVERBEND_OPEN;
        $target = OrganizationFixture::SERIES_LANTERN_NIGHTS;

        // PLAYER_REGULAR follows both the event and the series, PLAYER_ADMIN only the event
        $connection->executeStatement('DELETE FROM followed_competition WHERE competition_id = :event OR series_id = :series', ['event' => $event, 'series' => $target]);
        $this->follow(PlayerFixture::PLAYER_REGULAR, competitionId: $event);
        $this->follow(PlayerFixture::PLAYER_REGULAR, seriesId: $target);
        $this->follow(PlayerFixture::PLAYER_ADMIN, competitionId: $event);

        $this->move($event, $target);

        $edition = $this->competitionRepository->get($event);
        self::assertSame($target, $edition->series?->id->toString());
        self::assertSame(OrganizationFixture::COMPETITION_RIVERBEND_OPEN_SLUG, $edition->slug);
        self::assertSame(OrganizationFixture::COMPETITION_RIVERBEND_OPEN_NAME, $edition->name);
        // Its own place stays, the organization and the approval are the series'
        self::assertSame('Riverbend', $edition->location);
        self::assertNull($edition->organization);
        self::assertNull($edition->approvedAt);
        self::assertTrue($edition->isPubliclyVisible());

        self::assertSame(
            ['route' => 'edition_detail', 'params' => ['seriesSlug' => OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG, 'editionSlug' => OrganizationFixture::COMPETITION_RIVERBEND_OPEN_SLUG]],
            $this->getEventUrlRedirect->target(EventUrlPath::event(OrganizationFixture::COMPETITION_RIVERBEND_OPEN_SLUG)),
        );

        // Both follow the series now, once each
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM followed_competition WHERE competition_id = :id', ['id' => $event]));
        self::assertEqualsCanonicalizing(
            [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN],
            $connection->fetchFirstColumn('SELECT player_id::text FROM followed_competition WHERE series_id = :id', ['id' => $target]),
        );
    }

    public function testADraftStaysADraftInAPublicSeries(): void
    {
        $this->move(OrganizationFixture::COMPETITION_DRAFT_NIGHT, OrganizationFixture::SERIES_LANTERN_NIGHTS);

        $edition = $this->competitionRepository->get(OrganizationFixture::COMPETITION_DRAFT_NIGHT);
        self::assertTrue($edition->isDraft);
        self::assertFalse($edition->isPubliclyVisible());
    }

    public function testPublishingIntoASeriesMovesAndPublishesInOneStep(): void
    {
        // The event has its own pending approval - the series is approved, so no admin waits for it
        $this->messageBus->dispatch(new PublishEventIntoSeries(
            competitionId: OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT,
            targetSeriesId: OrganizationFixture::SERIES_LANTERN_NIGHTS,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
        ));
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();

        $edition = $this->competitionRepository->get(OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT);
        self::assertSame(OrganizationFixture::SERIES_LANTERN_NIGHTS, $edition->series?->id->toString());
        self::assertFalse($edition->isDraft);
        self::assertTrue($edition->isPubliclyVisible());
    }

    public function testAPendingEventBecomesPublicInAnApprovedSeries(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET approved_at = NULL WHERE id = :id',
            ['id' => OrganizationFixture::COMPETITION_RIVERBEND_OPEN],
        );
        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
        self::assertFalse($this->competitionRepository->get(OrganizationFixture::COMPETITION_RIVERBEND_OPEN)->isPubliclyVisible());

        $this->move(OrganizationFixture::COMPETITION_RIVERBEND_OPEN, OrganizationFixture::SERIES_LANTERN_NIGHTS);

        self::assertTrue($this->competitionRepository->get(OrganizationFixture::COMPETITION_RIVERBEND_OPEN)->isPubliclyVisible());
    }

    public function testAnInPersonEventInAnOnlineSeriesTakesItsFormatAndPlace(): void
    {
        $this->move(OrganizationFixture::COMPETITION_RIVERBEND_OPEN, OrganizationFixture::SERIES_RIVERBEND_VIRTUAL);

        $edition = $this->competitionRepository->get(OrganizationFixture::COMPETITION_RIVERBEND_OPEN);
        self::assertTrue($edition->isOnline);
        self::assertNull($edition->location);
        self::assertSame($edition->series?->locationCountryCode, $edition->locationCountryCode);
    }

    public function testARejectedSeriesTakesNoEvents(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_series SET approved_at = NULL, rejected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => OrganizationFixture::SERIES_LANTERN_NIGHTS],
        );
        $this->expectException(RejectedSeriesTakesNoEvents::class);

        $this->move(OrganizationFixture::COMPETITION_RIVERBEND_OPEN, OrganizationFixture::SERIES_LANTERN_NIGHTS);
    }

    public function testARejectedEventIsRefused(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition SET approved_at = NULL, rejected_at = " . TestClock::SQL_NOW . ", rejection_reason = 'Not an event' WHERE id = :id",
            ['id' => OrganizationFixture::COMPETITION_RIVERBEND_OPEN],
        );

        $this->expectException(RejectedEventNotMovable::class);

        $this->move(OrganizationFixture::COMPETITION_RIVERBEND_OPEN, OrganizationFixture::SERIES_LANTERN_NIGHTS);
    }

    public function testAPublicEventPeopleJoinedIsNotHiddenInASeriesWaitingForApproval(): void
    {
        $this->messageBus->dispatch(new JoinCompetition(OrganizationFixture::COMPETITION_RIVERBEND_OPEN, PlayerFixture::PLAYER_REGULAR));

        $this->expectException(EditionNotMovableIntoDraft::class);

        $this->move(OrganizationFixture::COMPETITION_RIVERBEND_OPEN, OrganizationFixture::SERIES_MAPLE_PENDING);
    }

    public function testTheSeriesItIsInAlreadyIsRefused(): void
    {
        $this->expectException(EditionAlreadyInSeries::class);

        $this->move(OrganizationFixture::EDITION_LANTERN_1, OrganizationFixture::SERIES_LANTERN_NIGHTS);
    }

    private function follow(string $playerId, null|string $competitionId = null, null|string $seriesId = null): void
    {
        self::getContainer()->get(Connection::class)->insert('followed_competition', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => $playerId,
            'competition_id' => $competitionId,
            'series_id' => $seriesId,
            'created_at' => TestClock::now()->format('Y-m-d H:i:s'),
        ]);
    }

    private function move(string $competitionId, string $seriesId, null|string $newSlug = null): void
    {
        $this->messageBus->dispatch(new MoveEventToSeries(
            competitionId: $competitionId,
            targetSeriesId: $seriesId,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            newSlug: $newSlug,
        ));

        self::getContainer()->get('doctrine.orm.entity_manager')->clear();
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Competition;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddEdition;
use SpeedPuzzling\Web\Message\EditCompetition;
use SpeedPuzzling\Web\Message\EditCompetitionSeries;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Value\UsState;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The US state of an event or a series (docs/features/us-states.md): saved only with the US as the country, dropped
 * when the country changes, taken over by a new edition from its series.
 */
final class CompetitionUsStateTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
    }

    public function testAnEventKeepsItsStateOnlyInTheUs(): void
    {
        $this->messageBus->dispatch($this->editCompetition('us', 'US-WI'));
        self::assertSame(UsState::WI, $this->competitionState());

        // Saved again with the state: unchanged
        $this->messageBus->dispatch($this->editCompetition('us', 'wi'));
        self::assertSame(UsState::WI, $this->competitionState());

        $this->messageBus->dispatch($this->editCompetition('ca', 'US-WI'));
        self::assertNull($this->competitionState());
        self::assertNull($this->competitionRow()->locationSubdivisionCode);
    }

    public function testAnUnknownStateIsNotSaved(): void
    {
        $this->messageBus->dispatch($this->editCompetition('us', 'US-XX'));

        self::assertNull($this->competitionState());
    }

    public function testANewEditionTakesItsSeriesState(): void
    {
        $this->messageBus->dispatch($this->editSeries('us', 'US-CO'));

        $series = self::getContainer()->get(CompetitionSeriesRepository::class)->get(CompetitionSeriesFixture::SERIES_EJJ);
        self::assertSame(UsState::CO, $series->locationState());

        $editionId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddEdition(
            competitionId: $editionId,
            seriesId: CompetitionSeriesFixture::SERIES_EJJ,
            name: 'Denver night',
            dateFrom: new DateTimeImmutable('2027-01-15'),
            dateTo: new DateTimeImmutable('2027-01-15'),
            registrationLink: null,
            resultsLink: null,
        ));

        $edition = self::getContainer()->get(CompetitionRepository::class)->get($editionId->toString());
        self::assertSame(UsState::CO, $edition->locationState());

        $this->messageBus->dispatch($this->editSeries('cz', 'US-CO'));
        self::assertNull(self::getContainer()->get(CompetitionSeriesRepository::class)->get(CompetitionSeriesFixture::SERIES_EJJ)->locationState());
    }

    private function editCompetition(string $country, null|string $state): EditCompetition
    {
        $competition = $this->competitionRow();

        return new EditCompetition(
            competitionId: CompetitionFixture::COMPETITION_UNAPPROVED,
            name: $competition->name,
            shortcut: $competition->shortcut,
            description: $competition->description,
            link: $competition->link,
            registrationLink: $competition->registrationLink,
            resultsLink: $competition->resultsLink,
            location: 'Madison, WI',
            locationCountryCode: $country,
            subdivisionCode: $state,
            dateFrom: $competition->dateFrom,
            dateTo: $competition->dateTo,
            isOnline: false,
            logo: null,
            maintainerIds: [],
            eligibility: null,
            eventTypes: null,
        );
    }

    private function editSeries(string $country, null|string $state): EditCompetitionSeries
    {
        $series = self::getContainer()->get(CompetitionSeriesRepository::class)->get(CompetitionSeriesFixture::SERIES_EJJ);

        return new EditCompetitionSeries(
            seriesId: CompetitionSeriesFixture::SERIES_EJJ,
            name: $series->name,
            shortcut: $series->shortcut,
            description: $series->description,
            link: $series->link,
            isOnline: false,
            location: 'Denver',
            locationCountryCode: $country,
            subdivisionCode: $state,
            logo: null,
            maintainerIds: [],
            eligibility: null,
            schedule: null,
            eventTypes: null,
        );
    }

    private function competitionState(): null|UsState
    {
        return $this->competitionRow()->locationState();
    }

    private function competitionRow(): Competition
    {
        $repository = self::getContainer()->get(CompetitionRepository::class);

        return $repository->get(CompetitionFixture::COMPETITION_UNAPPROVED);
    }
}

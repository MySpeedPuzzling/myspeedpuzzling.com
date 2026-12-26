<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\ReadsRoundAutomaticReveal;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Messenger\MessageBusInterface;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * An organiser in Wisconsin picks America/Chicago and types the local start - the round must keep
 * both: the edit form shows the same zone and the same time, saving it again moves nothing,
 * and the stored instant is the real start.
 */
final class CompetitionRoundTimezoneTest extends WebTestCase
{
    use ReadsRoundAutomaticReveal;

    public function testMultiDayEventRoundRoundTripsInChosenTimezone(): void
    {
        $browser = self::createClient();
        $this->moveEventToUnitedStates(singleDay: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $this->assertResponseIsSuccessful();

        // Only zones that can be printed later
        $offered = array_filter($browser->getCrawler()->filter('select[name="competition_round_form[timezone]"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value')));
        self::assertSame([], array_values(array_diff($offered, TimezoneIdentifier::all())));
        self::assertGreaterThan(400, count($offered));

        $browser->submitForm('Add round', [
            'competition_round_form[name]' => 'Chicago Solo',
            'competition_round_form[minutesLimit]' => '90',
            'competition_round_form[startsAt]' => '24.10.2026 10:05',
            'competition_round_form[timezone]' => 'America/Chicago',
        ]);
        $this->assertResponseRedirects();

        $round = $this->roundNamed('Chicago Solo');
        // 10:05 in Chicago (CDT, UTC-5) is 15:05 UTC
        self::assertSame('2026-10-24T15:05:00+00:00', $this->utc($round->startsAt));
        $roundId = $round->id->toString();

        $this->assertEditFormShows($browser, $roundId, 'competition_round_form[startsAt]', '24.10.2026 10:05');

        // Saving the untouched form must not move the round
        $browser->submitForm('Save changes');
        $this->assertResponseRedirects();
        self::assertSame('2026-10-24T15:05:00+00:00', $this->utc($this->roundNamed('Chicago Solo')->startsAt));

        $this->assertEditFormShows($browser, $roundId, 'competition_round_form[startsAt]', '24.10.2026 10:05');
    }

    /**
     * A round whose stored zone the list does not have: one ICU may not know yet is read in the zone of the same clock,
     * an old name in the country's own as ever. Its pages open, and saving another field is not refused and moves nothing.
     */
    public function testARoundWithAStoredZoneTheListDoesNotHaveIsShownAndSaved(): void
    {
        $browser = self::createClient();
        $this->moveEventToUnitedStates(singleDay: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $browser->submitForm('Add round', [
            'competition_round_form[name]' => 'Old zone Solo',
            'competition_round_form[minutesLimit]' => '90',
            'competition_round_form[startsAt]' => '24.10.2026 10:05',
            'competition_round_form[timezone]' => 'America/Chicago',
        ]);
        $this->assertResponseRedirects();
        $round = $this->roundNamed('Old zone Solo');
        $minutes = 90;

        foreach (['America/Coyhaique', 'America/Ciudad_Juarez', 'US/Eastern'] as $stored) {
            self::getContainer()->get(Connection::class)->executeStatement(
                'UPDATE competition_round SET timezone = :zone WHERE id = :id',
                ['zone' => $stored, 'id' => $round->id->toString()],
            );
            $shown = TimezoneIdentifier::known($stored) ?? 'America/New_York';

            $browser->request('GET', '/en/manage-event-rounds/' . CompetitionFixture::COMPETITION_UNAPPROVED);
            $this->assertResponseIsSuccessful();

            $crawler = $browser->request('GET', '/en/edit-event-round/' . $round->id->toString());
            $this->assertResponseIsSuccessful();
            self::assertSame($shown, $this->selectedTimezone($crawler), $stored);

            $browser->submitForm('Save changes', ['competition_round_form[minutesLimit]' => (string) ++$minutes]);
            $this->assertResponseRedirects();

            $saved = $this->roundNamed('Old zone Solo');
            self::assertSame($minutes, $saved->minutesLimit);
            self::assertSame($shown, $saved->displayTimezone());
            self::assertSame('2026-10-24T15:05:00+00:00', $this->utc($saved->startsAt), $stored);
        }
    }

    public function testSingleDayEventRoundRoundTripsInChosenTimezone(): void
    {
        $browser = self::createClient();
        $eventDate = $this->moveEventToUnitedStates(singleDay: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $this->assertResponseIsSuccessful();

        $browser->submitForm('Add round', [
            'competition_round_form[name]' => 'Team Relay',
            'competition_round_form[minutesLimit]' => '120',
            'competition_round_form[startsAtTime]' => '08:05',
            'competition_round_form[timezone]' => 'America/Chicago',
        ]);
        $this->assertResponseRedirects();

        $expected = (new DateTimeImmutable($eventDate . ' 08:05', new DateTimeZone('America/Chicago')))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('c');

        $round = $this->roundNamed('Team Relay');
        self::assertSame($expected, $this->utc($round->startsAt));
        $roundId = $round->id->toString();

        $crawler = $this->assertEditFormShows($browser, $roundId, 'competition_round_form[startsAtTime]', '08:05');
        self::assertSame('field', $crawler->filter('input[name="competition_round_form[startsAtTime]"]')->attr('data-start-time-hint-target'));
        self::assertSame('24-hour format, Central Time (Chicago)', trim($crawler->filter('[data-start-time-hint-help] .start-time-hint-desk')->text()));
        self::assertNotNull($crawler->filter('[data-start-time-hint-target="alert"]')->attr('hidden'));

        $browser->submitForm('Save changes');
        $this->assertResponseRedirects();
        self::assertSame($expected, $this->utc($this->roundNamed('Team Relay')->startsAt));

        $this->assertEditFormShows($browser, $roundId, 'competition_round_form[startsAtTime]', '08:05');
    }

    public function testNewRoundPreselectsTheTimezoneOfTheEventsOtherRounds(): void
    {
        $browser = self::createClient();
        $this->moveEventToUnitedStates(singleDay: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        // No round yet: the country's default zone
        self::assertSame('America/New_York', $this->selectedTimezone($crawler));
        // Named under the start with the 24-hour format, renamed when the zone field changes (start_time_hint_controller.js)
        self::assertSame('24-hour format, Eastern Time (New York)', trim($crawler->filter('[data-start-time-hint-help] .start-time-hint-desk')->text()));
        self::assertSame('#competition_round_form_timezone', $crawler->filter('[data-controller="start-time-hint"]')->attr('data-start-time-hint-zone-select-value'));
        self::assertSame('field', $crawler->filter('input[name="competition_round_form[startsAt]"]')->attr('data-start-time-hint-target'));
        self::assertNotNull($crawler->filter('[data-start-time-hint-target="alert"]')->attr('hidden'));

        $browser->submitForm('Add round', [
            'competition_round_form[name]' => 'Chicago Solo',
            'competition_round_form[minutesLimit]' => '90',
            'competition_round_form[startsAt]' => '24.10.2026 10:05',
            'competition_round_form[timezone]' => 'America/Chicago',
        ]);
        $this->assertResponseRedirects();

        $crawler = $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        self::assertSame('America/Chicago', $this->selectedTimezone($crawler));
    }

    public function testRoundTimeIsShownInTheRoundsTimezone(): void
    {
        $browser = self::createClient();
        $this->moveEventToUnitedStates(singleDay: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $browser->submitForm('Add round', [
            'competition_round_form[name]' => 'Chicago Solo',
            'competition_round_form[minutesLimit]' => '90',
            'competition_round_form[startsAt]' => '24.10.2026 10:05',
            'competition_round_form[timezone]' => 'America/Chicago',
        ]);
        $this->assertResponseRedirects();

        $crawler = $browser->followRedirect();
        $this->assertResponseIsSuccessful();
        // The rounds page writes the day and the time in the page's language, never a
        // European "24.10.2026" (read as the 10th of a 24th month - or 08.12 as August 12)
        $line = self::normalizedSpaces($crawler->filter('[data-round]')->first()->text());
        self::assertStringContainsString('24 Oct', $line);
        self::assertStringContainsString('10:05', $line);
        self::assertSame('Chicago Time', $crawler->filter('[data-round-zone]')->text());
        self::assertStringNotContainsString('24.10.2026', $line);

        $crawler = $browser->request('GET', '/sprava-kol-udalosti/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $this->assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/24 .+ 10:05 /u', self::normalizedSpaces($crawler->filter('[data-round]')->first()->text()));
    }

    /**
     * ICU writes narrow and no-break spaces ("10:05\u{202F}AM") - compared as plain spaces
     */
    private static function normalizedSpaces(string $text): string
    {
        return (string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $text);
    }

    public function testRoundOnAnotherLocalDayOfASingleDayEventKeepsItsDate(): void
    {
        $browser = self::createClient();
        $eventDate = $this->moveEventToUnitedStates(singleDay: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // An evening round the day after the event's day (in Chicago) - like an online edition across zones
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, CompetitionFixture::COMPETITION_UNAPPROVED);
        self::assertNotNull($competition);
        $startsAt = new DateTimeImmutable($eventDate . ' 19:30', new DateTimeZone('America/Chicago'))->modify('+1 day');
        $round = new CompetitionRound(
            id: Uuid::uuid7(),
            competition: $competition,
            name: 'Next Day Round',
            minutesLimit: 60,
            startsAt: $startsAt->setTimezone(new DateTimeZone('UTC')),
            timezone: 'America/Chicago',
        );
        $entityManager->persist($round);
        $entityManager->flush();

        $crawler = $browser->request('GET', '/en/edit-event-round/' . $round->id->toString());
        $this->assertResponseIsSuccessful();
        // The full date and time, not the event day's time-only field - an untouched save must not move it a day
        self::assertCount(0, $crawler->filter('input[name="competition_round_form[startsAtTime]"]'));
        self::assertSame($startsAt->format('d.m.Y H:i'), $crawler->filter('input[name="competition_round_form[startsAt]"]')->attr('value'));

        $browser->submitForm('Save changes');
        $this->assertResponseRedirects();
        self::assertSame($this->utc($startsAt), $this->utc($this->roundNamed('Next Day Round')->startsAt));
    }

    public function testTimeSkippedOrRepeatedByADaylightSavingChangeIsRefused(): void
    {
        $browser = self::createClient();
        $this->moveEventToUnitedStates(singleDay: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // 2:30 on 8 March 2026 does not exist in Chicago, 1:30 on 1 November 2026 happens twice, 31 February never
        foreach (['08.03.2026 02:30', '01.11.2026 01:30', '31.02.2026 25:70'] as $impossible) {
            $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
            $crawler = $browser->submitForm('Add round', [
                'competition_round_form[name]' => 'Impossible ' . $impossible,
                'competition_round_form[minutesLimit]' => '60',
                'competition_round_form[startsAt]' => $impossible,
                'competition_round_form[timezone]' => 'America/Chicago',
            ]);
            $this->assertResponseStatusCodeSame(422, $impossible);

            // A night start shown again carries its "24-hour format?" alert at once, in the round's zone
            if ($impossible === '08.03.2026 02:30') {
                $alert = $crawler->filter('[data-start-time-hint-target="alert"]');
                self::assertNull($alert->attr('hidden'));
                self::assertSame('Starting at 2:30 in the early hours? Times are in 24-hour format and in Central Time (Chicago). For 2:30 PM, enter 14:30.', trim($alert->filter('.start-time-hint-desk')->text()));
                self::assertSame('24-hour format, Central Time (Chicago)', trim($crawler->filter('[data-start-time-hint-help] .start-time-hint-desk')->text()));
            }
        }

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertNull($entityManager->getRepository(CompetitionRound::class)->findOneBy(['name' => 'Impossible 08.03.2026 02:30']));
    }

    public function testMovingTheRoundIntoThePastNeedsAnExplicitYesToRevealItsSecretPuzzles(): void
    {
        $browser = self::createClient();
        $this->moveEventToUnitedStates(singleDay: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/add-event-round/' . CompetitionFixture::COMPETITION_UNAPPROVED);
        $browser->submitForm('Add round', [
            'competition_round_form[name]' => 'Secret Round',
            'competition_round_form[minutesLimit]' => '90',
            'competition_round_form[startsAt]' => '24.10.2030 10:05',
            'competition_round_form[timezone]' => 'America/Chicago',
        ]);
        $roundId = $this->roundNamed('Secret Round')->id->toString();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: Uuid::uuid7(),
            roundId: $roundId,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: 'Secret Puzzle Charlie',
            piecesCount: 500,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            hideMode: PuzzleHideMode::Entirely,
            shownAutomaticRevealAt: self::automaticRevealOf($roundId),
        ));

        $yesterday = TestClock::now()->setTimezone(new DateTimeZone('America/Chicago'))->modify('-1 day')->format('d.m.Y H:i');

        $browser->request('GET', '/en/edit-event-round/' . $roundId);
        $browser->submitForm('Save changes', ['competition_round_form[startsAt]' => $yesterday]);
        $this->assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Secret Puzzle Charlie', (string) $browser->getResponse()->getContent());
        self::assertSame('2030-10-24T15:05:00+00:00', $this->utc($this->roundNamed('Secret Round')->startsAt));

        // A yes for another list than the one shown does not count
        $browser->submitForm('Save changes', [
            'competition_round_form[startsAt]' => $yesterday,
            'competition_round_form[confirmReveal]' => '1',
            'confirm_reveal_hash' => 'tampered',
        ]);
        $this->assertResponseStatusCodeSame(422);
        self::assertSame('2030-10-24T15:05:00+00:00', $this->utc($this->roundNamed('Secret Round')->startsAt));

        $browser->submitForm('Save changes', [
            'competition_round_form[startsAt]' => $yesterday,
            'competition_round_form[confirmReveal]' => '1',
        ]);
        $this->assertResponseRedirects();
        self::assertNotSame('2030-10-24T15:05:00+00:00', $this->utc($this->roundNamed('Secret Round')->startsAt));
    }

    private function assertEditFormShows(KernelBrowser $browser, string $roundId, string $timeField, string $expectedTime): \Symfony\Component\DomCrawler\Crawler
    {
        $crawler = $browser->request('GET', '/en/edit-event-round/' . $roundId);
        $this->assertResponseIsSuccessful();

        self::assertSame('America/Chicago', $this->selectedTimezone($crawler));
        self::assertSame($expectedTime, $crawler->filter('input[name="' . $timeField . '"]')->attr('value'));

        return $crawler;
    }

    private function selectedTimezone(\Symfony\Component\DomCrawler\Crawler $crawler): null|string
    {
        return $crawler->filter('select[name="competition_round_form[timezone]"] option[selected]')->attr('value');
    }

    /**
     * @return string The event's (single) day, Y-m-d
     */
    private function moveEventToUnitedStates(bool $singleDay): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, CompetitionFixture::COMPETITION_UNAPPROVED);
        self::assertNotNull($competition);
        self::assertNotNull($competition->dateFrom);

        $competition->locationCountryCode = 'us';
        $competition->location = 'Madison, WI';

        if ($singleDay) {
            // The event form stores a day as its midnight
            $competition->dateFrom = new DateTimeImmutable($competition->dateFrom->format('Y-m-d'));
            $competition->dateTo = $competition->dateFrom;
        }

        $entityManager->flush();
        $entityManager->clear();

        return $competition->dateFrom->format('Y-m-d');
    }

    private function roundNamed(string $name): CompetitionRound
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $round = $entityManager->getRepository(CompetitionRound::class)->findOneBy([
            'name' => $name,
            'competition' => CompetitionFixture::COMPETITION_UNAPPROVED,
        ]);
        self::assertNotNull($round);

        return $round;
    }

    private function utc(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format('c');
    }
}

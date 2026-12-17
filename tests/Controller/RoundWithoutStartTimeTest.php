<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Services\OrganizerMoment;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A round of which only the day is known (CompetitionRound::$startTimeKnown = false, its start is noon of the day): its
 * organiser never reads a made-up 12:00, and saving its form makes the time known only when one was typed.
 */
final class RoundWithoutStartTimeTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_UNAPPROVED;

    public function testOrganiserPagesShowTheDayWithoutATime(): void
    {
        $browser = self::createClient();
        $round = $this->roundOfUnknownStart(singleDay: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/manage-event-rounds/' . self::EVENT);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-round="' . $round . '"]'));
        self::assertStringNotContainsString('12:00', $crawler->filter('[data-event-manage]')->text());
        // Nothing on the page has a time, so no zone is named
        self::assertCount(0, $crawler->filter('[data-round-start], [data-round-zone]'));

        $crawler = $browser->request('GET', '/en/manage-round-puzzles/' . $round);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-round-head]'));
        self::assertStringNotContainsString('12:00', $crawler->filter('[data-round-head]')->text());

        $crawler = $browser->request('GET', '/en/manage-event/' . self::EVENT);
        $this->assertResponseIsSuccessful();
        self::assertStringNotContainsString('12:00', $crawler->filter('[data-event-manage]')->text());

        $moment = self::getContainer()->get(OrganizerMoment::class);
        $noon = new DateTimeImmutable('2026-10-24 17:00', new DateTimeZone('UTC'));
        self::assertStringEndsWith('12:00 (Chicago Time)', $moment->format($noon, 'America/Chicago'));
        self::assertSame('Sat, 24 Oct 2026', $moment->format($noon, 'America/Chicago', timeKnown: false));
    }

    public function testAOneDayEventAsksForTheTimeAndMayBeSavedWithoutIt(): void
    {
        $browser = self::createClient();
        $roundId = $this->roundOfUnknownStart(singleDay: true);
        $startsAt = $this->round($roundId)->startsAt;
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/edit-event-round/' . $roundId);
        self::assertSame('', (string) $crawler->filter('input[name="competition_round_form[startsAtTime]"]')->attr('value'));
        self::assertSame('Only the day is known so far. Enter the time when you have it.', trim($crawler->filter('[data-start-unknown]')->text()));

        $this->save($browser, ['name' => 'Renamed']);
        $round = $this->round($roundId);
        self::assertSame('Renamed', $round->name);
        self::assertFalse($round->startTimeKnown);
        self::assertEquals($startsAt, $round->startsAt);

        // A typed noon is a known one
        $browser->request('GET', '/en/edit-event-round/' . $roundId);
        $this->save($browser, ['startsAtTime' => '12:00']);
        $round = $this->round($roundId);
        self::assertTrue($round->startTimeKnown);
        self::assertEquals($startsAt, $round->startsAt);

        // Known from now on: shown, and asked for
        $crawler = $browser->request('GET', '/en/edit-event-round/' . $roundId);
        self::assertSame('12:00', $crawler->filter('input[name="competition_round_form[startsAtTime]"]')->attr('value'));
        self::assertCount(0, $crawler->filter('[data-start-unknown]'));
        $browser->submitForm('Save changes', ['competition_round_form[startsAtTime]' => '']);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testAnotherDayOrZoneAloneDoesNotMakeUpATime(): void
    {
        $browser = self::createClient();
        $roundId = $this->roundOfUnknownStart(singleDay: false);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event-round/' . $roundId);
        $this->save($browser, ['name' => 'Renamed']);
        self::assertFalse($this->round($roundId)->startTimeKnown);

        $browser->request('GET', '/en/edit-event-round/' . $roundId);
        $this->save($browser, ['startsAt' => '25.10.2026 12:00', 'timezone' => 'America/New_York']);
        $round = $this->round($roundId);
        self::assertFalse($round->startTimeKnown);
        self::assertSame('2026-10-25 16:00', $round->startsAt->format('Y-m-d H:i'));

        $browser->request('GET', '/en/edit-event-round/' . $roundId);
        $this->save($browser, ['startsAt' => '25.10.2026 14:30']);
        $round = $this->round($roundId);
        self::assertTrue($round->startTimeKnown);
        self::assertSame('2026-10-25 18:30', $round->startsAt->format('Y-m-d H:i'));
    }

    /**
     * @param array<string, string> $fields
     */
    private function save(KernelBrowser $browser, array $fields): void
    {
        $values = [];

        foreach ($fields as $field => $value) {
            $values['competition_round_form[' . $field . ']'] = $value;
        }

        $browser->submitForm('Save changes', $values);
        $this->assertResponseRedirects();
    }

    private function roundOfUnknownStart(bool $singleDay): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, self::EVENT);
        self::assertNotNull($competition);
        $competition->dateFrom = new DateTimeImmutable('2026-10-24');
        $competition->dateTo = $singleDay ? $competition->dateFrom : new DateTimeImmutable('2026-10-26');

        $round = new CompetitionRound(
            id: Uuid::uuid7(),
            competition: $competition,
            name: 'Day only',
            minutesLimit: 90,
            startsAt: new DateTimeImmutable('2026-10-24 12:00', new DateTimeZone('America/Chicago'))->setTimezone(new DateTimeZone('UTC')),
            timezone: 'America/Chicago',
            startTimeKnown: false,
        );
        $entityManager->persist($round);
        $entityManager->flush();
        $entityManager->clear();

        return $round->id->toString();
    }

    private function round(string $roundId): CompetitionRound
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $round = $entityManager->find(CompetitionRound::class, $roundId);
        self::assertNotNull($round);

        return $round;
    }
}

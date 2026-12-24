<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Move the rounds too" on the edit event form (docs/features/competitions-management/README.md "Moving an event's
 * date"): offered (ticked) only while the event has rounds and none has begun; ticked + a new start date moves them.
 */
final class EditCompetitionMoveRoundsFieldTest extends WebTestCase
{
    private const string FIELD = 'input[type="checkbox"][name="competition_form[moveRoundsWithDate]"]';

    public function testAnEventWithoutRoundsIsNotAsked(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/edit-event/' . CompetitionFixture::COMPETITION_UNAPPROVED);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(self::FIELD);
        self::assertSelectorNotExists('[data-move-rounds-option], [data-rounds-stay]');
    }

    public function testAnEventWithResultsIsNotAsked(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/edit-event/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(self::FIELD);
        // Said once the start date changes (date_move_rounds_controller.js): why the rounds stay, and where they are moved
        self::assertSelectorExists('[data-rounds-stay="results"][hidden] a[href^="/en/manage-event-rounds/"]');
    }

    public function testTickedByDefaultItMovesTheRoundsWithTheNewStartDate(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $copyId = $this->copy($browser);
        $connection = self::getContainer()->get(Connection::class);
        $dateFrom = new DateTimeImmutable(self::text($connection->fetchOne('SELECT date_from FROM competition WHERE id = :id', ['id' => $copyId])));
        $before = $connection->fetchFirstColumn('SELECT starts_at FROM competition_round WHERE competition_id = :id ORDER BY starts_at', ['id' => $copyId]);

        $browser->request('GET', '/en/edit-event/' . $copyId);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists(self::FIELD . '[checked]');
        self::assertSelectorExists('[data-controller~="date-move-rounds"][data-date-move-rounds-original-value="' . $dateFrom->format('d.m.Y') . '"]');
        self::assertSelectorExists('[data-date-move-rounds-original-end-value="' . $dateFrom->format('d.m.Y') . '"] input[name="competition_form[dateTo]"][data-date-move-rounds-target="end"]');

        $newDay = $dateFrom->modify('+10 days')->format('d.m.Y');
        $browser->submitForm('Save changes', [
            'competition_form[dateFrom]' => $newDay,
            'competition_form[dateTo]' => $newDay,
        ]);

        self::assertResponseRedirects();
        $after = $connection->fetchFirstColumn('SELECT starts_at FROM competition_round WHERE competition_id = :id ORDER BY starts_at', ['id' => $copyId]);
        self::assertSame(
            array_map(static fn (mixed $start): string => (new DateTimeImmutable(self::text($start)))->modify('+10 days')->format('Y-m-d H:i'), $before),
            array_map(static fn (mixed $start): string => (new DateTimeImmutable(self::text($start)))->format('Y-m-d H:i'), $after),
        );
        self::assertStringContainsString(count($before) . ' rounds moved with the new start', $browser->followRedirect()->filter('[data-flash]')->text());
    }

    public function testUntickedTheRoundsStay(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $copyId = $this->copy($browser);
        $connection = self::getContainer()->get(Connection::class);
        $dateFrom = new DateTimeImmutable(self::text($connection->fetchOne('SELECT date_from FROM competition WHERE id = :id', ['id' => $copyId])));
        $before = $connection->fetchFirstColumn('SELECT starts_at FROM competition_round WHERE competition_id = :id ORDER BY starts_at', ['id' => $copyId]);

        $browser->request('GET', '/en/edit-event/' . $copyId);
        $form = $browser->getCrawler()->selectButton('Save changes')->form();
        $newDay = $dateFrom->modify('+10 days')->format('d.m.Y');
        $form['competition_form[dateFrom]'] = $newDay;
        $form['competition_form[dateTo]'] = $newDay;
        /** @var \Symfony\Component\DomCrawler\Field\ChoiceFormField $checkbox */
        $checkbox = $form['competition_form[moveRoundsWithDate]'];
        $checkbox->untick();
        $browser->submit($form);

        self::assertResponseRedirects();
        self::assertSame($before, $connection->fetchFirstColumn('SELECT starts_at FROM competition_round WHERE competition_id = :id ORDER BY starts_at', ['id' => $copyId]));
    }

    /**
     * A date of a series named by its day ("Add the next dates") is offered its name with the new day - the address stays
     */
    public function testANameThatEndsWithTheDayFollowsTheNewDate(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $connection = self::getContainer()->get(Connection::class);
        $id = OrganizationFixture::EDITION_LANTERN_2;
        $path = '/en/edit-event/' . $id;

        $browser->request('GET', $path);
        self::assertSelectorNotExists('[data-rename-with-date]');

        $day = new DateTimeImmutable(self::text($connection->fetchOne('SELECT date_from FROM competition WHERE id = :id', ['id' => $id])));
        $connection->executeStatement('UPDATE competition SET name = :name WHERE id = :id', ['id' => $id, 'name' => 'Lantern Night ' . $day->format('j F Y')]);
        $new = $day->modify('+7 days');
        $dates = ['competition_form[dateFrom]' => $new->format('d.m.Y'), 'competition_form[dateTo]' => $new->format('d.m.Y')];

        // The name the organiser typed is theirs
        $browser->request('GET', $path);
        self::assertSelectorExists('[data-rename-with-date] input[checked]');
        $browser->submitForm('Save changes', ['competition_form[name]' => 'Lantern Finale'] + $dates);
        self::assertSame(['name' => 'Lantern Finale', 'slug' => 'lantern-night-two'], $connection->fetchAssociative('SELECT name, slug FROM competition WHERE id = :id', ['id' => $id]));

        $connection->executeStatement('UPDATE competition SET name = :name WHERE id = :id', ['id' => $id, 'name' => 'Lantern Night ' . $new->format('j F Y')]);
        $browser->request('GET', $path);
        $browser->submitForm('Save changes', ['competition_form[dateFrom]' => $day->format('d.m.Y'), 'competition_form[dateTo]' => $day->format('d.m.Y')]);
        self::assertSame(['name' => 'Lantern Night ' . $day->format('j F Y'), 'slug' => 'lantern-night-two'], $connection->fetchAssociative('SELECT name, slug FROM competition WHERE id = :id', ['id' => $id]));
    }

    /**
     * A fresh draft copy of the Results Cup (5 rounds, nothing people did), made through "Duplicate" on its own date
     */
    private function copy(KernelBrowser $browser): string
    {
        $sourceFrom = new DateTimeImmutable(self::text(self::getContainer()->get(Connection::class)->fetchOne('SELECT date_from FROM competition WHERE id = :id', ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP])));
        $browser->request('POST', '/en/duplicate-event/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP, ['_token' => 'csrf-token', 'dateFrom' => $sourceFrom->format('Y-m-d'), 'name' => 'Results Cup'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(303);
        $location = (string) $browser->getResponse()->headers->get('Location');
        // A copy with rounds lands on its rounds page (DuplicateCompetitionController)
        self::assertMatchesRegularExpression('~^/en/manage-event-rounds/[0-9a-f-]{36}$~', $location);

        return substr($location, strlen('/en/manage-event-rounds/'));
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}

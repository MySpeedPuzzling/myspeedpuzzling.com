<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\EventWizard;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetCompetitionAdvancementSteps;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\AdvanceDistribution;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;

/**
 * The event creation wizard's several-rounds path (W5 + W7, docs/features/competitions-management/toolkit/
 * W-creation-wizard-research.md §3.1, §3.5, §3.6, §3.9): the entry's follow-up question, Basics without a round,
 * Structure (templates whose rounds the organiser schedules, schedule table, read-only once entries exist, the toolkit's
 * advancement steps and standings),
 * the Puzzles grid (secret switch, shared puzzles, a puzzle once per round, pick K) and Review.
 */
final class EventWizardSeveralRoundsTest extends WebTestCase
{
    private const string ORGANISER = PlayerFixture::PLAYER_REGULAR;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheEntryLeadsToBasicsOfTheSeveralRoundsPath(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        $crawler = $this->browser->request('GET', '/en/new-event');
        self::assertResponseIsSuccessful();
        // How the rounds are played is asked once, on Structure
        self::assertCount(0, $crawler->filter('input[name="structure"]'));

        $this->browser->request('GET', '/en/new-event?kind=several_rounds');
        self::assertStringStartsWith('/en/new-event/basics?path=several_rounds&draft=', (string) $this->browser->getResponse()->headers->get('Location'));

        // A link that names the answer still carries it there
        $this->browser->request('GET', '/en/new-event?kind=several_rounds&structure=every_round_counts');
        self::assertStringStartsWith('/en/new-event/basics?path=several_rounds&structure=every_round_counts&draft=', (string) $this->browser->getResponse()->headers->get('Location'));

        $crawler = $this->browser->request('GET', '/en/new-event/basics?path=several_rounds&structure=qualification');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-event-wizard-rail]');
        self::assertStringContainsString('Structure', $crawler->filter('[data-event-wizard-rail]')->text());
    }

    public function testBasicsCreatesTheDraftWithoutARoundAndTheDraftResumesAtStructure(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        // No start time on this path: every round's start is typed on Structure
        $this->browser->request('GET', '/en/new-event/basics?path=several_rounds&structure=every_round_counts');
        self::assertSelectorNotExists('input[name="event_wizard_basics_form[startTime]"]');

        $competitionId = $this->startDraft('every_round_counts');
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/structure?structure=every_round_counts', 303);
        self::assertSame(0, $this->roundsCount($competitionId));
        self::assertTrue($this->database()->fetchOne('SELECT is_draft FROM competition WHERE id = :id', ['id' => $competitionId]));

        // Resumed without the carried answer: still the several-rounds path, at its Structure step
        $this->browser->request('GET', '/en/new-event/' . $competitionId);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/structure');

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure?structure=every_round_counts');
        self::assertResponseIsSuccessful();
        self::assertSame('every_round_counts', $crawler->filter('input[name="event_wizard_structure[template]"][checked]')->attr('value'));
        // Only the chosen way's questions are shown
        self::assertSelectorNotExists('[data-event-wizard-categories][hidden]');
        self::assertCount(2, $crawler->filter('[data-event-wizard-stages][hidden], [data-event-wizard-challenges][hidden]'));
        // No first start, no gap: nothing is computed
        self::assertSelectorNotExists('input[name="event_wizard_structure[startTime]"]');
        self::assertSelectorNotExists('input[name="event_wizard_structure[everyMinutes]"]');
        self::assertSelectorNotExists('[data-event-wizard-starts]');
    }

    public function testQualificationCreatesTheStagesRoundsAtTheTypedStartsAndForTheToolkitTheirAdvancementSteps(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $competitionId = $this->startDraft('qualification');

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure?structure=qualification');
        self::assertSelectorExists('input[name="event_wizard_structure[stages][0][advance]"]');
        $crawler = $this->buildTemplate($crawler, []);
        self::assertResponseIsSuccessful();

        // The template's rounds, each with its own start: the day prefilled (a one-day event), the time empty
        $rows = $crawler->filter('[data-event-wizard-starts-row]');
        self::assertCount(7, $rows);
        self::assertSame('Group A', $crawler->filter('input[name="event_wizard_starts[rows][0][name]"]')->attr('value'));
        self::assertSame('2027-06-15', $crawler->filter('input[name="event_wizard_starts[rows][0][date]"]')->attr('value'));
        self::assertNull($crawler->filter('input[name="event_wizard_starts[rows][0][time]"]')->attr('value'));
        self::assertSame(0, $this->roundsCount($competitionId), 'Nothing is written before the starts are sent');

        $this->createRounds($crawler, ['09:00', '09:00', '11:30', '11:30', '14:00', '14:00', '17:45'], names: [6 => 'Grand final']);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzles', 303);

        $rounds = $this->rounds($competitionId);
        self::assertSame(['Group A', 'Group B', 'Group C', 'Group D', 'Semifinal 1', 'Semifinal 2', 'Grand final'], array_column($rounds, 'name'));
        self::assertSame(array_fill(0, 7, 'solo'), array_column($rounds, 'category'));
        // Exactly as typed, in Prague (UTC+2 in June)
        self::assertStringStartsWith('2027-06-15 07:00', $rounds[0]['starts_at']);
        self::assertStringStartsWith('2027-06-15 09:30', $rounds[2]['starts_at']);
        self::assertStringStartsWith('2027-06-15 15:45', $rounds[6]['starts_at']);
        self::assertSame(120, $rounds[6]['minutes_limit']);
        self::assertSame('Europe/Prague', $rounds[0]['timezone']);

        $steps = self::getContainer()->get(GetCompetitionAdvancementSteps::class)->ofCompetition($competitionId);
        self::assertCount(2, $steps);
        $ids = $this->roundIds($competitionId);
        self::assertSame(array_slice($ids, 0, 4), $steps[0]->settings->sourceRoundIds);
        self::assertSame(array_slice($ids, 4, 2), $steps[0]->settings->targetRoundIds);
        self::assertSame(AdvanceDistribution::Balanced, $steps[0]->settings->distribution);
        self::assertSame(10, $steps[0]->settings->qualifyCount);
        self::assertSame([$ids[6]], $steps[1]->settings->targetRoundIds);
        self::assertSame(AdvanceDistribution::Single, $steps[1]->settings->distribution);
        self::assertSame(15, $steps[1]->settings->qualifyCount);

        // Back on Structure: the schedule table, the template behind "Start again"
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        self::assertCount(7, $crawler->filter('[data-event-wizard-schedule-row]:not([data-event-wizard-schedule-row="new"])'));
        self::assertSelectorExists('[data-event-wizard-template-again]');
        self::assertStringContainsString('the best 10 of each round go on', $crawler->filter('[data-event-wizard-toolkit-summary]')->text());
    }

    public function testEveryRoundNeedsItsOwnStartWithinTheEventsDaysBeforeAnythingIsWritten(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        // Two days: the day is not prefilled - it is a choice
        $competitionId = $this->startDraft('every_round_counts', lastDay: '16.06.2027');

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure?structure=every_round_counts');
        $crawler = $this->buildTemplate($crawler, ['template' => 'every_round_counts', 'soloRounds' => '2', 'pairsRounds' => '1', 'teamsRounds' => '1']);
        self::assertCount(4, $crawler->filter('[data-event-wizard-starts-row]'));
        self::assertNull($crawler->filter('input[name="event_wizard_starts[rows][0][date]"]')->attr('value'));
        // The date picker offers only the event's days (the server checks them again)
        $dayOptions = json_decode((string) $crawler->filter('input[name="event_wizard_starts[rows][0][date]"]')->attr('data-datepicker-options'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($dayOptions);
        self::assertSame('Y-m-d', $dayOptions['dateFormat'] ?? null);
        self::assertSame('2027-06-15', $dayOptions['minDate'] ?? null);
        self::assertSame('2027-06-16', $dayOptions['maxDate'] ?? null);

        // Nothing typed: every row says so, nothing is created
        $form = $crawler->filter('form[name="event_wizard_starts"]')->form();
        $crawler = $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(4, $crawler->filter('[data-event-wizard-starts-error]'));
        // Every row says why, for the eyes too
        self::assertCount(4, $crawler->filter('[data-event-wizard-starts-row] [data-event-wizard-starts-error]:not(.visually-hidden):contains("Choose the day and type the time")'));
        self::assertCount(0, $crawler->filter('[data-event-wizard-starts-error] .visually-hidden'));
        self::assertSame(0, $this->roundsCount($competitionId));

        // One row's day outside the event, one without its time: said on those rows, still nothing created
        $form = $crawler->filter('form[name="event_wizard_starts"]')->form();
        self::fillStarts($form, [['2027-06-15', '10:00'], ['2027-06-17', '10:00'], ['2027-06-16', ''], ['2027-06-16', '12:00']]);
        $crawler = $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Choose the day and type the time', $crawler->filter('[data-event-wizard-starts-row="2"]')->text());
        self::assertCount(1, $crawler->filter('[data-event-wizard-starts-error]'));
        self::assertSame(0, $this->roundsCount($competitionId));

        $form = $crawler->filter('form[name="event_wizard_starts"]')->form();
        self::fillStarts($form, [['2027-06-15', '10:00'], ['2027-06-17', '10:00'], ['2027-06-16', '09:00'], ['2027-06-16', '05:45']]);
        $crawler = $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The event takes place from 2027-06-15 to 2027-06-16', $crawler->filter('[data-event-wizard-starts-row="1"]')->text());
        self::assertSame(0, $this->roundsCount($competitionId));
        // One help line under the rows; a row typed in the night shows its alert at once, the others none
        self::assertCount(1, $crawler->filter('form[name="event_wizard_starts"] [data-start-time-hint-help]'));
        self::assertStringStartsWith('24-hour format, ', trim($crawler->filter('form[name="event_wizard_starts"] [data-start-time-hint-help] .start-time-hint-desk')->text()));
        self::assertNotNull($crawler->filter('[data-event-wizard-starts-row="0"] [data-start-time-hint-target="alert"]')->attr('hidden'));
        $nightAlert = $crawler->filter('[data-event-wizard-starts-row="3"] [data-start-time-hint-target="alert"]');
        self::assertNull($nightAlert->attr('hidden'));
        self::assertStringStartsWith('Starting at 5:45 in the early hours? Times are in 24-hour format and in ', trim($nightAlert->filter('.start-time-hint-desk')->text()));
        self::assertStringEndsWith('For 5:45 PM, enter 17:45.', trim($nightAlert->filter('.start-time-hint-desk')->text()));

        $form = $crawler->filter('form[name="event_wizard_starts"]')->form();
        self::fillStarts($form, [['2027-06-15', '10:00'], ['2027-06-15', '13:00'], ['2027-06-16', '09:00'], ['2027-06-16', '12:00']]);
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzles', 303);

        $rounds = $this->rounds($competitionId);
        self::assertSame(['Solo 1', 'Pairs 1', 'Teams 1', 'Solo 2'], array_column($rounds, 'name'));
        self::assertStringStartsWith('2027-06-16 07:00', $rounds[2]['starts_at']);
        self::assertSame(4, $rounds[2]['team_size']);
    }

    public function testEveryRoundCountsAddsUpTheTimesPerCategoryForTheToolkit(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $competitionId = $this->startDraft('every_round_counts');

        // 18 rounds on one day: no "does not fit" any more - the organiser schedules them
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure?structure=every_round_counts');
        $crawler = $this->buildTemplate($crawler, ['template' => 'every_round_counts']);
        $times = array_map(static fn (int $index): string => sprintf('%02d:%02d', 8 + intdiv($index * 40, 60), ($index * 40) % 60), range(0, 17));
        $this->createRounds($crawler, $times);
        self::assertResponseRedirects();

        $rounds = $this->rounds($competitionId);
        self::assertCount(18, $rounds);
        // 08:40 Prague
        self::assertStringStartsWith('2027-06-15 06:40', $rounds[1]['starts_at']);
        self::assertSame(['Solo 1', 'Pairs 1', 'Teams 1', 'Solo 2'], array_slice(array_column($rounds, 'name'), 0, 4));
        self::assertSame(4, $rounds[2]['team_size']);

        /** @var list<array{name: string, category: string, published_at: null|string, round_ids: string}> $standings */
        $standings = $this->database()->fetchAllAssociative('SELECT name, category, published_at, round_ids FROM competition_standing WHERE competition_id = :id ORDER BY name', ['id' => $competitionId]);
        self::assertCount(3, $standings);
        self::assertSame(['duo', 'solo', 'team'], array_column($standings, 'category'));
        // Never published by the wizard
        self::assertSame([null, null, null], array_column($standings, 'published_at'));
        $soloIds = array_column(array_filter($rounds, static fn (array $round): bool => $round['category'] === 'solo'), 'id');
        self::assertSame($soloIds, json_decode($standings[1]['round_ids'], true));
        // The rules untouched: today's standing (spws-wizard.md)
        self::assertSame(
            [['unfinished_penalty_seconds_per_piece' => 0, 'order_rule' => 'finished_rounds_first', 'missing_rule' => 'incomplete', 'penalise_finished_missing' => false]],
            $this->database()->fetchAllAssociative('SELECT DISTINCT unfinished_penalty_seconds_per_piece, order_rule, missing_rule, penalise_finished_missing FROM competition_standing WHERE competition_id = :id', ['id' => $competitionId]),
        );
    }

    public function testExactlyOneRoundIsRefusedWith422(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft('qualification');

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        $this->buildTemplate($crawler, ['template' => 'every_round_counts', 'soloRounds' => '1', 'pairsRounds' => '0', 'teamsRounds' => '0']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorNotExists('[data-event-wizard-starts]');
        self::assertSame(0, $this->roundsCount($competitionId));
    }

    public function testStartingAgainFromATemplateReplacesTheRounds(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraftWithRounds([]);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        $crawler = $this->buildTemplate($crawler, ['template' => 'every_round_counts', 'soloRounds' => '2', 'pairsRounds' => '0', 'teamsRounds' => '0']);
        self::assertSelectorExists('[data-event-wizard-replace-warning]');
        self::assertSame('Replace all rounds', $crawler->filter('[data-event-wizard-create]')->text());
        self::assertSame(7, $this->roundsCount($competitionId));

        $this->createRounds($crawler, ['10:00', '15:00']);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzles', 303);
        self::assertSame(['Solo 1', 'Solo 2'], array_column($this->rounds($competitionId), 'name'));
    }

    public function testTheScheduleTableRenamesMovesRemovesAndAddsRounds(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraftWithRounds(['template' => 'every_round_counts', 'soloRounds' => '3', 'pairsRounds' => '0', 'teamsRounds' => '0']);
        $ids = $this->roundIds($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        $form = $crawler->filter('form[name="event_wizard_schedule"]')->form();
        $form['event_wizard_schedule[rows][' . $ids[0] . '][name]'] = 'Opening round';
        $form['event_wizard_schedule[rows][' . $ids[1] . '][start]'] = '2027-06-15T18:15';
        self::tick($form, 'event_wizard_schedule[rows][' . $ids[2] . '][remove]');
        $form['event_wizard_schedule[rows][new0][name]'] = 'Pairs bonus';
        $form['event_wizard_schedule[rows][new0][start]'] = '2027-06-15T20:00';
        $form['event_wizard_schedule[rows][new0][category]'] = 'duo';
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzles', 303);

        $rounds = $this->rounds($competitionId);
        self::assertSame(['Opening round', 'Solo 2', 'Pairs bonus'], array_column($rounds, 'name'));
        self::assertStringStartsWith('2027-06-15 16:15', $rounds[1]['starts_at']);
        self::assertSame('duo', $rounds[2]['category']);
        self::assertSame(90, $rounds[2]['minutes_limit']);

        // A new round outside the event's day: refused on its row
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        $form = $crawler->filter('form[name="event_wizard_schedule"]')->form();
        $form['event_wizard_schedule[rows][new0][name]'] = 'Late round';
        $form['event_wizard_schedule[rows][new0][start]'] = '2027-06-16T03:00';
        $crawler = $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The event takes place from 2027-06-15 to 2027-06-15', $crawler->filter('[data-event-wizard-schedule-row="new"]')->first()->text());
        // The table's help line once, the night start's alert on its own row (the saved 09:00-11:00 rounds have none)
        self::assertSame('24-hour format, Central European Time (Prague)', trim($crawler->filter('form[name="event_wizard_schedule"] [data-start-time-hint-help] .start-time-hint-desk')->text()));
        self::assertSame('Starting at 3:00 in the early hours? Times are in 24-hour format and in Central European Time (Prague). For 3 PM, enter 15:00.', trim($crawler->filter('[data-event-wizard-schedule-row="new"]')->first()->filter('[data-start-time-hint-target="alert"] .start-time-hint-desk')->text()));
        self::assertCount(1, $crawler->filter('form[name="event_wizard_schedule"] [data-start-time-hint-target="alert"]:not([hidden])'));
        self::assertSame(3, $this->roundsCount($competitionId));

        // Down to one round: refused, nothing changed
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        $form = $crawler->filter('form[name="event_wizard_schedule"]')->form();
        self::tick($form, 'event_wizard_schedule[rows][' . $rounds[1]['id'] . '][remove]');
        self::tick($form, 'event_wizard_schedule[rows][' . $rounds[2]['id'] . '][remove]');
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(3, $this->roundsCount($competitionId));
    }

    /**
     * A copied past event: only the day of its rounds is known. Saving the table keeps it so, a time typed makes it known.
     */
    public function testARoundOfWhichOnlyTheDayIsKnownIsNeverSaidToStartAtNoon(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraftWithRounds(['template' => 'every_round_counts', 'soloRounds' => '2', 'pairsRounds' => '0', 'teamsRounds' => '0']);
        $ids = $this->roundIds($competitionId);
        $this->database()->executeStatement("UPDATE competition_round SET start_time_known = false, starts_at = '2027-06-15 10:00:00' WHERE competition_id = :id", ['id' => $competitionId]);
        $known = fn (): array => $this->database()->fetchFirstColumn('SELECT start_time_known FROM competition_round WHERE competition_id = :id ORDER BY id', ['id' => $competitionId]);

        foreach (['puzzles', 'review'] as $step) {
            $page = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/' . $step)->filter('.wz')->text();
            self::assertStringContainsString('Tue, 15 Jun 2027', $page);
            self::assertStringNotContainsString('12:00', $page);
        }

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        self::assertCount(2, $crawler->filter('[data-start-unknown]'));
        $form = $crawler->filter('form[name="event_wizard_schedule"]')->form();
        $form['event_wizard_schedule[rows][' . $ids[0] . '][name]'] = 'Opening round';
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzles', 303);
        self::assertSame([false, false], $known());

        $form = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure')->filter('form[name="event_wizard_schedule"]')->form();
        $form['event_wizard_schedule[rows][' . $ids[0] . '][start]'] = '2027-06-15T09:30';
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzles', 303);
        self::assertSame([true, false], $known());
    }

    /**
     * A country with several clocks: Structure asks the zone the starts are typed in (Basics' list, the country's zones
     * first) on the start times and on the schedule table. An untouched re-save moves nothing - also a round given
     * another zone on its own page; a changed question moves every round to the same wall time there.
     */
    public function testAUsEventBuildsItsRoundsInTheTimeZoneTheOrganiserChose(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', '/en/new-event/basics');
        $us = (string) $crawler->filter('select[name="event_wizard_basics_form[locationCountryCode]"] option[data-icon="fi fi-us"]')->first()->attr('value');
        $competitionId = $this->startDraft('every_round_counts', overrides: ['locationCountryCode' => $us, 'location' => 'Library, Chicago']);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        $crawler = $this->buildTemplate($crawler, ['template' => 'every_round_counts', 'soloRounds' => '2', 'pairsRounds' => '0', 'teamsRounds' => '0']);
        $select = 'select[name="event_wizard_starts[timezone]"]';
        self::assertSame('America/New_York', $crawler->filter($select . ' option[selected]')->attr('value'), 'The country\'s default first');
        // Every row and the help line follow the zone question
        self::assertSame('24-hour format, Eastern Time (New York)', trim($crawler->filter('form[name="event_wizard_starts"] [data-start-time-hint-help] .start-time-hint-desk')->text()));
        self::assertSame(['#event_wizard_starts_timezone'], array_values(array_unique($crawler->filter('form[name="event_wizard_starts"] [data-controller="start-time-hint"]')->each(static fn (Crawler $hint): string => (string) $hint->attr('data-start-time-hint-zone-select-value')))));
        self::assertCount(3, $crawler->filter('form[name="event_wizard_starts"] [data-controller="start-time-hint"]'), 'Two rows + the help line');
        self::assertContains($crawler->filter($select . ' option')->first()->attr('value'), \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, 'US'));

        $form = $crawler->filter('form[name="event_wizard_starts"]')->form();
        $form['event_wizard_starts[rows][0][time]'] = '09:00';
        $form['event_wizard_starts[rows][1][time]'] = '10:30';
        $form['event_wizard_starts[timezone]'] = 'America/Chicago';
        $this->browser->submit($form);
        self::assertResponseRedirects();

        // 09:00 in Chicago in June (CDT, UTC-5) = 14:00 UTC
        $rounds = $this->rounds($competitionId);
        self::assertSame(['America/Chicago', 'America/Chicago'], array_column($rounds, 'timezone'));
        self::assertStringStartsWith('2027-06-15 14:00', $rounds[0]['starts_at']);
        self::assertStringStartsWith('2027-06-15 15:30', $rounds[1]['starts_at']);

        // The second round moved to Denver on its own page (the same instant): an untouched re-save keeps both zones
        $this->database()->executeStatement("UPDATE competition_round SET timezone = 'America/Denver' WHERE id = :id", ['id' => $rounds[1]['id']]);
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        $select = 'select[name="event_wizard_schedule[timezone]"]';
        self::assertSame('America/Chicago', $crawler->filter($select . ' option[selected]')->attr('value'), 'The zone of the event\'s rounds');
        self::assertSame('24-hour format, Central Time (Chicago)', trim($crawler->filter('form[name="event_wizard_schedule"] [data-start-time-hint-help] .start-time-hint-desk')->text()));
        // The Denver round's own row names its own zone - the zone it is saved in while the question stays
        self::assertSame('Mountain Time (Denver)', $crawler->filter('[data-event-wizard-schedule-row="' . $rounds[1]['id'] . '"]')->attr('data-start-time-hint-label-value'));
        self::assertSame('Central Time (Chicago)', $crawler->filter('[data-event-wizard-schedule-row="' . $rounds[0]['id'] . '"]')->attr('data-start-time-hint-label-value'));
        $form = $crawler->filter('form[name="event_wizard_schedule"]')->form();
        $form['event_wizard_schedule[rows][new0][name]'] = 'Bonus round';
        $form['event_wizard_schedule[rows][new0][start]'] = '2027-06-15T12:00';
        $this->browser->submit($form);
        self::assertResponseRedirects();

        $rounds = $this->rounds($competitionId);
        self::assertSame(['America/Chicago', 'America/Denver', 'America/Chicago'], array_column($rounds, 'timezone'));
        self::assertStringStartsWith('2027-06-15 14:00', $rounds[0]['starts_at']);
        self::assertStringStartsWith('2027-06-15 15:30', $rounds[1]['starts_at']);
        self::assertStringStartsWith('2027-06-15 17:00', $rounds[2]['starts_at'], 'A new round in the zone asked');

        // Another zone chosen: every round keeps its wall time there (PDT, UTC-7)
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        $form = $crawler->filter('form[name="event_wizard_schedule"]')->form();
        $form['event_wizard_schedule[timezone]'] = 'America/Los_Angeles';
        $this->browser->submit($form);
        self::assertResponseRedirects();

        $rounds = $this->rounds($competitionId);
        self::assertSame(array_fill(0, 3, 'America/Los_Angeles'), array_column($rounds, 'timezone'));
        self::assertStringStartsWith('2027-06-15 16:00', $rounds[0]['starts_at']);
        // Denver's 09:30 (shown on the table) is 09:30 in Los Angeles now
        self::assertStringStartsWith('2027-06-15 16:30', $rounds[1]['starts_at']);
        self::assertStringStartsWith('2027-06-15 19:00', $rounds[2]['starts_at']);
    }

    public function testAOneClockCountryIsNotAskedTheTimeZoneOnStructure(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft('every_round_counts');

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        $crawler = $this->buildTemplate($crawler, ['template' => 'every_round_counts', 'soloRounds' => '2', 'pairsRounds' => '0', 'teamsRounds' => '0']);
        self::assertCount(0, $crawler->filter('select[name="event_wizard_starts[timezone]"]'));
        self::assertCount(0, $crawler->filter('[data-event-wizard-timezone]'));
        self::assertSame('24-hour format, Central European Time (Prague)', trim($crawler->filter('form[name="event_wizard_starts"] [data-start-time-hint-help] .start-time-hint-desk')->text()));
        self::assertNull($crawler->filter('form[name="event_wizard_starts"] [data-controller="start-time-hint"]')->attr('data-start-time-hint-zone-select-value'));
        $this->createRounds($crawler, ['09:00', '10:00']);
        self::assertResponseRedirects();
        self::assertSame(['Europe/Prague', 'Europe/Prague'], array_column($this->rounds($competitionId), 'timezone'));

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        self::assertCount(0, $crawler->filter('select[name="event_wizard_schedule[timezone]"]'));
    }

    /**
     * A round added later in the schedule table joins the standing that adds up every round of its category
     * (StandingsJoiningNewRounds) - never one the organiser narrowed by hand, never a qualification step (offered).
     */
    public function testARoundAddedLaterJoinsTheStandingOfEveryRoundOfItsCategory(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $competitionId = $this->startDraft('every_round_counts');
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure?structure=every_round_counts');
        $crawler = $this->buildTemplate($crawler, ['template' => 'every_round_counts', 'soloRounds' => '2', 'pairsRounds' => '2', 'teamsRounds' => '0']);
        $this->createRounds($crawler, ['09:00', '10:00', '11:00', '12:00']);
        self::assertResponseRedirects();

        $rounds = $this->rounds($competitionId);
        $byCategory = static fn (array $rounds, string $category): array => array_column(array_filter($rounds, static fn (array $round): bool => $round['category'] === $category), 'id');
        $soloIds = $byCategory($rounds, 'solo');
        $pairsIds = $byCategory($rounds, 'duo');

        // The organiser narrowed the pairs standing to one round by hand: it no longer adds up every pairs round
        $this->database()->executeStatement(
            "UPDATE competition_standing SET round_ids = :ids WHERE competition_id = :id AND category = 'duo'",
            ['ids' => json_encode([$pairsIds[0]]), 'id' => $competitionId],
        );

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        // Said before saving: the solo standing takes new solo rounds, the narrowed pairs one nothing
        self::assertCount(1, $crawler->filter('[data-event-wizard-standing-joins]'));
        self::assertStringContainsString('new Solo rounds count in it', $crawler->filter('[data-event-wizard-standing-joins]')->text());
        self::assertSelectorNotExists('[data-event-wizard-steps-not-joined]');

        $form = $crawler->filter('form[name="event_wizard_schedule"]')->form();
        $form['event_wizard_schedule[rows][new0][name]'] = 'Solo 3';
        $form['event_wizard_schedule[rows][new0][start]'] = '2027-06-15T14:00';
        $form['event_wizard_schedule[rows][new1][name]'] = 'Pairs 3';
        $form['event_wizard_schedule[rows][new1][start]'] = '2027-06-15T15:00';
        $form['event_wizard_schedule[rows][new1][category]'] = 'duo';
        $this->browser->submit($form);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzles', 303);

        $newSolo = array_values(array_diff($byCategory($this->rounds($competitionId), 'solo'), $soloIds));
        self::assertCount(1, $newSolo);

        /** @var array<string, string> $standings category => round ids */
        $standings = array_column($this->database()->fetchAllAssociative('SELECT category, round_ids FROM competition_standing WHERE competition_id = :id', ['id' => $competitionId]), 'round_ids', 'category');
        self::assertSame([...$soloIds, $newSolo[0]], json_decode($standings['solo'], true));
        self::assertSame([$pairsIds[0]], json_decode($standings['duo'], true));
    }

    public function testStructureIsReadOnlyOnceARoundHasBegun(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraftWithRounds([]);
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        $form = $crawler->filter('form[name="event_wizard_schedule"]')->form();

        $this->database()->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped' WHERE id = (SELECT id FROM competition_round WHERE competition_id = :id ORDER BY starts_at LIMIT 1)",
            ['id' => $competitionId],
        );

        $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-event-wizard-structure-locked]');
        self::assertSelectorNotExists('form[name="event_wizard_schedule"]');

        // A page loaded before: refused, nothing removed
        $first = $this->roundIds($competitionId)[1];
        self::tick($form, 'event_wizard_schedule[rows][' . $first . '][remove]');
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(7, $this->roundsCount($competitionId));
    }

    public function testThePuzzlesGridAddsSecretPuzzlesRevealedAtTheStopwatchStartAndRowsForLater(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $competitionId = $this->startDraftWithRounds([]);
        $ids = $this->roundIds($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzles');
        self::assertResponseIsSuccessful();
        self::assertCount(7, $crawler->filter('[data-event-wizard-puzzles-row]'));
        self::assertSelectorExists('input[name="event_wizard_puzzles[revealMode]"][value="stopwatch"]');
        // Nothing secret yet: no round names its automatic reveal (the script follows every change - WizardSmallScriptsTest)
        self::assertCount(7, $crawler->filter('[data-event-wizard-puzzles-automatic-at][hidden]'));

        $this->submitGrid($crawler, [
            'secret' => '1',
            'revealMode' => 'stopwatch',
            // The rounds getting a stopwatch puzzle take the delay; a round without one keeps its own (0)
            'stopwatchRevealDelayMinutes' => '4',
        ], [
            $ids[0] => [[ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_01]],
            $ids[6] => [[ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_02]],
        ], overrides: [$ids[6] => 'public']);
        // The Extras step comes next (W6) - before Review on every competition path
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/extras', 303);

        $puzzles = $this->database()->fetchAllAssociative(
            'SELECT crp.round_id, crp.puzzle_id, crp.hide_until_round_starts, crp.reveal_mode, crp.reveal_at FROM competition_round_puzzle crp JOIN competition_round cr ON cr.id = crp.round_id WHERE cr.competition_id = :id ORDER BY cr.starts_at',
            ['id' => $competitionId],
        );
        self::assertCount(2, $puzzles);
        self::assertSame($ids[0], $puzzles[0]['round_id']);
        self::assertTrue($puzzles[0]['hide_until_round_starts']);
        self::assertSame('stopwatch', $puzzles[0]['reveal_mode']);
        self::assertNull($puzzles[0]['reveal_at']);
        // The row's override: not secret
        self::assertFalse($puzzles[1]['hide_until_round_starts']);
        self::assertSame(4, $this->database()->fetchOne('SELECT stopwatch_reveal_delay_minutes FROM competition_round WHERE id = :id', ['id' => $ids[0]]));
        self::assertSame(0, $this->database()->fetchOne('SELECT stopwatch_reveal_delay_minutes FROM competition_round WHERE id = :id', ['id' => $ids[6]]));

        // Five rounds left for later: resuming comes back to the grid - secret now, revealed automatically as offered
        // first, so every round names its automatic reveal
        $this->browser->request('GET', '/en/new-event/' . $competitionId);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/puzzles');
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzles');
        self::assertNotNull($crawler->filter('input[name="event_wizard_puzzles[secret]"]')->attr('checked'));
        self::assertCount(7, $crawler->filter('[data-event-wizard-puzzles-automatic-at]'));
        self::assertCount(0, $crawler->filter('[data-event-wizard-puzzles-automatic-at][hidden]'));

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertResponseIsSuccessful();
        self::assertCount(7, $crawler->filter('[data-event-wizard-review-round]'));
        self::assertStringContainsString('revealed 4 min after you start the stopwatch', $crawler->filter('[data-event-wizard-review-rounds]')->text());
        self::assertCount(5, $crawler->filter('[data-event-wizard-review-puzzle-later]'));
        self::assertCount(2, $crawler->filter('[data-event-wizard-review-advance]'));

        $this->browser->submit($crawler->filter('[data-event-wizard-publish]')->form(), ['action' => 'publish']);
        self::assertResponseRedirects('/en/new-event/' . $competitionId . '/done', 303);
        self::assertFalse($this->database()->fetchOne('SELECT is_draft FROM competition WHERE id = :id', ['id' => $competitionId]));
    }

    public function testTheSamePuzzleInTwoSoloRoundsIsSharedAndTheGridSaysSo(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraftWithRounds([]);
        $rounds = $this->rounds($competitionId);
        $ids = array_column($rounds, 'id');

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzles');
        // The stopwatch reveal is offered to every organiser (no toolkit flag)
        self::assertSelectorExists('input[name="event_wizard_puzzles[revealMode]"][value="stopwatch"]');

        // Rounds of one category may share a puzzle (shared-puzzles-and-divisions.md S2) - chosen on two rows of the grid
        $this->submitGrid($crawler, [], [
            $ids[0] => [[ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_01]],
            $ids[1] => [[ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_02]],
            $ids[2] => [[ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_01]],
        ]);
        self::assertResponseRedirects();
        self::assertSame(3, $this->puzzlesCount($competitionId));

        // The grid names the other round under each saved copy
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzles');
        self::assertStringContainsString('Same puzzle as ' . $rounds[2]['name'], $crawler->filter('#round-' . $ids[0] . ' [data-event-wizard-puzzles-shared]')->text());
        self::assertStringContainsString('Same puzzle as ' . $rounds[0]['name'], $crawler->filter('#round-' . $ids[2] . ' [data-event-wizard-puzzles-shared]')->text());
        self::assertCount(0, $crawler->filter('#round-' . $ids[1] . ' [data-event-wizard-puzzles-shared]'));

        // Still one copy per round: the puzzle again on a row that has it is a row error, nothing written
        $crawler = $this->submitGrid($crawler, [], [$ids[0] => [[ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_01]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This puzzle is already in ' . $rounds[0]['name'], $crawler->filter('#round-' . $ids[0])->text());

        // ...and so is the same puzzle twice on one row
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzles');
        $crawler = $this->submitGrid($crawler, [], [$ids[3] => [
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_03],
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_03],
        ]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This puzzle is already in ' . $rounds[3]['name'], $crawler->filter('#round-' . $ids[3])->text());
        self::assertSame(3, $this->puzzlesCount($competitionId));
    }

    public function testARowPicksTwoOfThreePuzzlesForTheToolkit(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $competitionId = $this->startDraftWithRounds([]);
        $ids = $this->roundIds($competitionId);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzles');
        $three = [
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_01],
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_02],
            [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, PuzzleFixture::PUZZLE_500_03],
        ];

        // K above the puzzles the round will have: refused up front, nothing written
        $this->submitGrid($crawler, [], [$ids[0] => $three], toSolve: [$ids[0] => '4']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->puzzlesCount($competitionId));

        // "Pick some of them" without how many
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzles');
        $crawler = $this->submitGrid($crawler, [], [$ids[0] => $three], toSolve: [$ids[0] => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Enter how many puzzles each competitor solves.', $crawler->filter('#round-' . $ids[0])->text());

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzles');
        $this->submitGrid($crawler, [], [$ids[0] => $three], toSolve: [$ids[0] => '2']);
        self::assertResponseRedirects();
        self::assertSame(3, $this->puzzlesCount($competitionId));

        $round = $this->database()->fetchAssociative('SELECT puzzle_format, puzzles_to_solve FROM competition_round WHERE id = :id', ['id' => $ids[0]]);
        self::assertIsArray($round);
        self::assertSame('pick', $round['puzzle_format']);
        self::assertSame(2, $round['puzzles_to_solve']);

        // Read back as the round edit form does: K < N is "Pick", the Review names it with the toolkit's words
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzles');
        self::assertSame('pick', $crawler->filter('input[name="event_wizard_puzzles[rows][' . $ids[0] . '][puzzleFormat]"][checked]')->attr('value'));

        // "Solve all 3": K = the round's puzzles, nobody types it
        $this->submitGrid($crawler, [], [], toSolve: [$ids[0] => 'all']);
        self::assertResponseRedirects();
        self::assertSame(3, $this->database()->fetchOne('SELECT puzzles_to_solve FROM competition_round WHERE id = :id', ['id' => $ids[0]]));

        $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertSelectorTextContains('body', 'Solve all 3 (order recorded)');
    }

    /**
     * spws-wizard.md: the Challenges template - the World Series shape in its rows (pairs 2 × 2 + 1, teams 2 × 2, solo
     * 5 × 1), rounds named after their challenges, one standing per category with the World Series rules, and the plan
     * travels to the Puzzles step: labels "Challenge k" and "Solve all 2" prefilled; a puzzle ticked "Unboxed"
     */
    public function testTheChallengesTemplateSetsUpTheWorldSeries(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $competitionId = $this->startDraft('challenges');

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure?structure=challenges');
        self::assertResponseIsSuccessful();
        self::assertCount(5, $crawler->filter('[data-event-wizard-challenge-row]:not([data-empty])'));
        $crawler = $this->buildTemplate($crawler, ['template' => 'challenges']);
        self::assertCount(10, $crawler->filter('[data-event-wizard-starts-row]'));
        self::assertCount(4, $crawler->filter('[data-event-wizard-back-to-back]'));

        $this->createRounds($crawler, array_map(static fn (int $index): string => sprintf('%02d:00', 8 + $index), range(0, 9)));
        self::assertResponseRedirects();
        $location = (string) $this->browser->getResponse()->headers->get('Location');
        self::assertStringContainsString('/puzzles?challenges', $location);

        $rounds = $this->rounds($competitionId);
        self::assertSame([
            'Pairs – Challenges 1 + 2', 'Pairs – Challenges 3 + 4', 'Pairs – Challenge 5',
            'Teams – Challenges 1 + 2', 'Teams – Challenges 3 + 4',
            'Solo – Challenge 1', 'Solo – Challenge 2', 'Solo – Challenge 3', 'Solo – Challenge 4', 'Solo – Challenge 5',
        ], array_column($rounds, 'name'));
        self::assertSame([90, 90, 60, 120, 150, 75, 75, 75, 75, 75], array_column($rounds, 'minutes_limit'));
        self::assertSame(4, $rounds[3]['team_size']);

        /** @var list<array{category: string, unfinished_penalty_seconds_per_piece: int, order_rule: string, missing_rule: string, penalise_finished_missing: bool}> $standings */
        $standings = $this->database()->fetchAllAssociative('SELECT category, unfinished_penalty_seconds_per_piece, order_rule, missing_rule, penalise_finished_missing FROM competition_standing WHERE competition_id = :id ORDER BY category', ['id' => $competitionId]);
        self::assertSame(['duo', 'solo', 'team'], array_column($standings, 'category'));
        foreach ($standings as $standing) {
            self::assertSame([5, 'total_only', 'as_zero_pieces', true], [
                $standing['unfinished_penalty_seconds_per_piece'],
                $standing['order_rule'],
                $standing['missing_rule'],
                $standing['penalise_finished_missing'],
            ]);
        }

        // The Puzzles step with the plan: the block's labels and "Solve all 2" prefilled
        $block = $rounds[1]['id'];
        $crawler = $this->browser->request('GET', $location);
        self::assertResponseIsSuccessful();
        self::assertSame('Challenge 3', $crawler->filter('input[name="event_wizard_puzzles[rows][' . $block . '][labels][0]"]')->attr('value'));
        self::assertSame('Challenge 4', $crawler->filter('input[name="event_wizard_puzzles[rows][' . $block . '][labels][1]"]')->attr('value'));
        self::assertSame('all', $crawler->filter('input[name="event_wizard_puzzles[rows][' . $block . '][puzzleFormat]"][checked]')->attr('value'));

        $form = $crawler->filter('form[name="event_wizard_puzzles"]')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['event_wizard_puzzles']);
        $grid = $values['event_wizard_puzzles'];
        self::assertIsArray($grid['rows']);
        self::assertIsArray($grid['rows'][$block]);
        $grid['rows'][$block]['puzzles'] = [
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'piecesCount' => ''],
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'piecesCount' => ''],
        ];
        $grid['rows'][$block]['labels'] = ['Challenge 3', 'Challenge 4', '', ''];
        $grid['rows'][$block]['unboxedSlots'] = [1 => '1'];
        $values['event_wizard_puzzles'] = $grid;
        $this->browser->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects();

        /** @var list<array{puzzle_id: string, label: string, position: int, unboxed: bool}> $saved */
        $saved = $this->database()->fetchAllAssociative('SELECT puzzle_id, label, position, unboxed FROM competition_round_puzzle WHERE round_id = :id ORDER BY position', ['id' => $block]);
        self::assertSame([
            [PuzzleFixture::PUZZLE_500_01, 'Challenge 3', 1, false],
            [PuzzleFixture::PUZZLE_500_02, 'Challenge 4', 2, true],
        ], array_map(static fn (array $row): array => array_values($row), $saved));
        $round = $this->database()->fetchAssociative('SELECT puzzle_format, puzzles_to_solve, unboxed FROM competition_round WHERE id = :id', ['id' => $block]);
        self::assertSame(['puzzle_format' => 'pick', 'puzzles_to_solve' => 2, 'unboxed' => false], $round);

        $this->browser->request('GET', '/en/new-event/' . $competitionId . '/review');
        self::assertSelectorTextContains('[data-event-wizard-review-unboxed]', 'Unboxed');
        self::assertSelectorTextContains('[data-event-wizard-review-label]', 'Challenge 3');
        self::assertSelectorExists('[data-event-wizard-review-standing-rules] [data-standing-rule-no-show]');
    }

    /**
     * spws-wizard.md package D: opened again without `?challenges` (Review → Edit puzzles, resume), a block "decided
     * later" still gets its "Challenge k" labels and "Solve all n" - read from the round's generated name, in any of the
     * wizard's languages; any other name gets nothing; a plain Continue writes nothing
     */
    public function testABlockDecidedLaterKeepsItsPlanWhenOpenedAgain(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $competitionId = $this->startDraft('challenges');
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure?structure=challenges');
        $crawler = $this->buildTemplate($crawler, ['template' => 'challenges']);
        $this->createRounds($crawler, array_map(static fn (int $index): string => sprintf('%02d:00', 8 + $index), range(0, 9)));
        self::assertResponseRedirects();

        $rounds = $this->rounds($competitionId);
        $block = $rounds[1]['id'];
        $single = $rounds[2]['id'];
        $czech = $rounds[3]['id'];
        $renamed = $rounds[4]['id'];
        // A draft created in Czech (a typed hyphen instead of the generated dash), and a round renamed by the organiser
        $this->database()->executeStatement('UPDATE competition_round SET name = :name WHERE id = :id', ['name' => 'Týmy - Výzvy 1 + 2', 'id' => $czech]);
        $this->database()->executeStatement('UPDATE competition_round SET name = :name WHERE id = :id', ['name' => 'Teams 2', 'id' => $renamed]);
        $before = $this->database()->fetchAllAssociative('SELECT id, puzzle_format, puzzles_to_solve FROM competition_round WHERE competition_id = :id ORDER BY id', ['id' => $competitionId]);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/puzzles');
        self::assertResponseIsSuccessful();
        $label = static fn (string $roundId, int $slot): null|string => $crawler->filter('input[name="event_wizard_puzzles[rows][' . $roundId . '][labels][' . $slot . ']"]')->attr('value');
        $format = static fn (string $roundId): null|string => $crawler->filter('input[name="event_wizard_puzzles[rows][' . $roundId . '][puzzleFormat]"][checked]')->attr('value');

        self::assertSame(['Challenge 3', 'Challenge 4'], [$label($block, 0), $label($block, 1)]);
        self::assertSame('all', $format($block));
        self::assertSame('Challenge 5', $label($single, 0));
        self::assertSame(['Challenge 1', 'Challenge 2'], [$label($czech, 0), $label($czech, 1)]);
        self::assertSame('all', $format($czech));
        self::assertNull($label($renamed, 0));
        self::assertNotSame('all', $format($renamed));
        // The plan read from names never rides on the form's action - it is read again every time
        self::assertStringNotContainsString('challenges', (string) $crawler->filter('form[name="event_wizard_puzzles"]')->attr('action'));

        // Continue with every block still "decided later": nothing written
        $this->browser->submit($crawler->filter('form[name="event_wizard_puzzles"]')->form());
        self::assertResponseRedirects();
        self::assertEquals(0, $this->database()->fetchOne('SELECT COUNT(*) FROM competition_round_puzzle crp JOIN competition_round cr ON cr.id = crp.round_id WHERE cr.competition_id = :id', ['id' => $competitionId]));
        self::assertSame($before, $this->database()->fetchAllAssociative('SELECT id, puzzle_format, puzzles_to_solve FROM competition_round WHERE competition_id = :id ORDER BY id', ['id' => $competitionId]));
    }

    /**
     * spws-wizard.md: "Overall standings" on Extras with the organiser's rules (untouched = today's standing)
     */
    public function testExtrasMakeTheOverallStandingsWithTheirRules(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $competitionId = $this->startDraftWithRounds([]);

        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/extras');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="event_wizard_extras_form"]')->form();
        self::tick($form, 'event_wizard_extras_form[standings]');
        $form['event_wizard_extras_form[standingRules][penaltySecondsPerPiece]'] = '7';
        $form['event_wizard_extras_form[standingRules][missingRule]'] = 'as_zero_pieces';
        $this->browser->submit($form);
        self::assertResponseRedirects();

        $standing = $this->database()->fetchAssociative('SELECT unfinished_penalty_seconds_per_piece, order_rule, missing_rule, penalise_finished_missing FROM competition_standing WHERE competition_id = :id', ['id' => $competitionId]);
        self::assertSame(['unfinished_penalty_seconds_per_piece' => 7, 'order_rule' => 'finished_rounds_first', 'missing_rule' => 'as_zero_pieces', 'penalise_finished_missing' => false], $standing);
    }

    public function testAnotherPlayerCannotOpenTheSteps(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $competitionId = $this->startDraft('qualification');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_PRIVATE);
        foreach (['structure', 'puzzles'] as $step) {
            $this->browser->request('GET', '/en/new-event/' . $competitionId . '/' . $step);
            self::assertResponseStatusCodeSame(403, $step);
        }
    }

    /**
     * Basics of a new several-rounds event (no start time on this path), submitted - the new event's id.
     */
    /**
     * @param array<string, string> $overrides field of the Basics form => value
     */
    private function startDraft(string $structure, null|string $lastDay = null, array $overrides = []): string
    {
        $before = $this->competitionIds();
        $crawler = $this->browser->request('GET', '/en/new-event/basics?path=several_rounds&structure=' . $structure);
        self::assertResponseIsSuccessful();

        $values = [
            'event_wizard_basics_form[name]' => 'Wizard Championship',
            'event_wizard_basics_form[isOnline]' => '0',
            'event_wizard_basics_form[location]' => 'Hall, Brno',
            'event_wizard_basics_form[dateFrom]' => '15.06.2027',
        ];

        if ($lastDay !== null) {
            $values['event_wizard_basics_form[multiDay]'] = '1';
            $values['event_wizard_basics_form[dateTo]'] = $lastDay;
        }

        foreach ($overrides as $field => $value) {
            $values['event_wizard_basics_form[' . $field . ']'] = $value;
        }

        $this->browser->submit($crawler->filter('form[name="event_wizard_basics_form"]')->form(), $values);

        $created = array_values(array_diff($this->competitionIds(), $before));
        self::assertCount(1, $created);

        return $created[0];
    }

    /**
     * A draft with the template's rounds (the qualification template's 7 rounds by default), started an hour apart
     *
     * @param array<string, string> $template
     */
    private function startDraftWithRounds(array $template): string
    {
        $competitionId = $this->startDraft('qualification');
        $crawler = $this->browser->request('GET', '/en/new-event/' . $competitionId . '/structure');
        $crawler = $this->buildTemplate($crawler, $template);
        $count = $crawler->filter('[data-event-wizard-starts-row]')->count();
        $this->createRounds($crawler, array_map(static fn (int $index): string => sprintf('%02d:00', 9 + $index), range(0, $count - 1)));
        self::assertResponseRedirects();

        return $competitionId;
    }

    /**
     * The template form (a GET form) sent - the page listing its rounds for their starts
     *
     * @param array<string, string> $values field => value of the template form
     */
    private function buildTemplate(Crawler $crawler, array $values): Crawler
    {
        $form = $crawler->filter('form[name="event_wizard_structure"]')->form();
        $prefixed = [];

        foreach ($values as $field => $value) {
            $prefixed['event_wizard_structure[' . $field . ']'] = $value;
        }

        return $this->browser->submit($form, $prefixed);
    }

    /**
     * The start times' form sent with each row's time (the prefilled day kept) and renamed rows
     *
     * @param list<string> $times
     * @param array<int, string> $names
     */
    private function createRounds(Crawler $crawler, array $times, array $names = []): Crawler
    {
        $form = $crawler->filter('form[name="event_wizard_starts"]')->form();

        foreach ($times as $index => $time) {
            $form['event_wizard_starts[rows][' . $index . '][time]'] = $time;
        }

        foreach ($names as $index => $name) {
            $form['event_wizard_starts[rows][' . $index . '][name]'] = $name;
        }

        return $this->browser->submit($form);
    }

    /**
     * @param list<array{string, string}> $starts [day, time] per row
     */
    private static function fillStarts(Form $form, array $starts): void
    {
        foreach ($starts as $index => [$date, $time]) {
            $form['event_wizard_starts[rows][' . $index . '][date]'] = $date;
            $form['event_wizard_starts[rows][' . $index . '][time]'] = $time;
        }
    }

    /**
     * The Puzzles grid submitted with the page's own values (its CSRF token, the automatic reveals it showed) plus:
     *
     * @param array<string, string> $top secret, revealMode, hideMode
     * @param array<string, list<array{string, string}>> $rows round id => [brand, puzzle] per picker
     * @param array<string, string> $overrides round id => the row's secret override
     * @param array<string, string> $toSolve round id => K
     */
    private function submitGrid(Crawler $crawler, array $top, array $rows, array $overrides = [], array $toSolve = []): Crawler
    {
        $form = $crawler->filter('form[name="event_wizard_puzzles"]')->form();
        $values = $form->getPhpValues();
        self::assertIsArray($values['event_wizard_puzzles']);
        $grid = $values['event_wizard_puzzles'];

        foreach ($top as $field => $value) {
            $grid[$field] = $value;
        }

        if (($top['secret'] ?? null) === null) {
            unset($grid['secret']);
        }

        self::assertIsArray($grid['rows']);
        foreach ($rows as $roundId => $pickers) {
            self::assertIsArray($grid['rows'][$roundId]);
            $row = $grid['rows'][$roundId];
            $slots = is_array($row['puzzles'] ?? null) ? $row['puzzles'] : [];
            foreach ($pickers as $index => [$brand, $puzzle]) {
                $slots[$index] = ['brand' => $brand, 'puzzle' => $puzzle, 'piecesCount' => ''];
            }
            $row['puzzles'] = $slots;
            $grid['rows'][$roundId] = $row;
        }

        foreach ($overrides as $roundId => $override) {
            self::assertIsArray($grid['rows'][$roundId]);
            $grid['rows'][$roundId]['override'] = $override;
        }

        foreach ($toSolve as $roundId => $count) {
            self::assertIsArray($grid['rows'][$roundId]);
            // The round edit form's three choices: 'all' = "Solve all N", a number = "Pick K"
            $grid['rows'][$roundId]['puzzleFormat'] = $count === 'all' ? 'all' : 'pick';
            $grid['rows'][$roundId]['puzzlesToSolve'] = $count === 'all' ? '' : $count;
        }

        $values['event_wizard_puzzles'] = $grid;

        return $this->browser->request('POST', $form->getUri(), $values);
    }

    /**
     * @return list<array{id: string, name: string, category: string, starts_at: string, minutes_limit: null|int, timezone: null|string, team_size: null|int}>
     */
    private function rounds(string $competitionId): array
    {
        /** @var list<array{id: string, name: string, category: string, starts_at: string, minutes_limit: null|int, timezone: null|string, team_size: null|int}> $rounds */
        $rounds = $this->database()->fetchAllAssociative(
            'SELECT id, name, category, starts_at, minutes_limit, timezone, team_size FROM competition_round WHERE competition_id = :id ORDER BY starts_at, id',
            ['id' => $competitionId],
        );

        return $rounds;
    }

    /**
     * @return list<string>
     */
    private function roundIds(string $competitionId): array
    {
        return array_column($this->rounds($competitionId), 'id');
    }

    private static function tick(Form $form, string $name): void
    {
        $field = $form[$name];
        self::assertInstanceOf(ChoiceFormField::class, $field);
        $field->tick();
    }

    /**
     * @return list<string>
     */
    private function competitionIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->database()->fetchFirstColumn('SELECT id::text FROM competition');

        return $ids;
    }

    private function roundsCount(string $competitionId): int
    {
        return count($this->rounds($competitionId));
    }

    private function puzzlesCount(string $competitionId): int
    {
        $count = $this->database()->fetchOne(
            'SELECT COUNT(*) FROM competition_round_puzzle crp JOIN competition_round cr ON cr.id = crp.round_id WHERE cr.competition_id = :id',
            ['id' => $competitionId],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

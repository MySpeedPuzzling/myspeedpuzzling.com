<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ColumnMapping;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A league roster through the pages (docs/features/leagues/roster-import.md): upload two exports, choose the division
 * and venue of the selected teams at once, confirm - the teams land in the league with their tickets and at the venue.
 * Made-up people only.
 */
final class LeagueRosterFlowTest extends WebTestCase
{
    private const string LEAGUE = LeagueFixture::LEAGUE_PAIRS;
    private const string IMPORT_URL = '/en/manage-league/' . self::LEAGUE . '/roster';
    private const string FIXTURES = __DIR__ . '/../../Services/ParticipantImport/Roster/fixtures/';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
    }

    protected function tearDown(): void
    {
        // The kept uploads count against the event's few at a time - never left behind for the next test
        self::getContainer()->get(Filesystem::class)->deleteDirectory('tmp-imports/league-' . self::LEAGUE);

        parent::tearDown();
    }

    public function testTheOrganiserUploadsChoosesAndConfirms(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        // Mid-season: the league has teams, so these late sign-ups join weeks 4 and 5 - the nights still to come
        LeagueFixture::reopenWeeks(self::getContainer()->get(Connection::class), 4, 5);

        $this->browser->request('GET', self::IMPORT_URL);
        self::assertSelectorNotExists('[data-league-wizard-back]', 'A published league has no setting up to go back to');

        $this->upload([$this->copy('tickets-export.csv'), $this->copy('questionnaire.csv')]);
        $location = (string) $this->browser->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^' . self::IMPORT_URL . '/[0-9a-f]{32}$#', $location);

        $crawler = $this->browser->request('GET', $location);
        $this->assertResponseIsSuccessful();
        $page = $crawler->filter('main')->text();
        self::assertStringNotContainsString('league_roster.', $page, 'Untranslated key');
        self::assertStringNotContainsString('555-01', $page);
        self::assertStringContainsString('questionnaire.csv', $crawler->filter('[data-roster-files]')->text());
        self::assertCount(7, $crawler->filter('[data-roster-team]'));
        $this->assertStashHoldsNo(['555-01', 'Checked In', 'Buyer Email']);

        // A title that says the division says which; one that does not is asked about first
        $types = $crawler->filter('[data-roster-ticket-types] li');
        self::assertStringContainsString('From the title: Competitive', $types->filter(sprintf('[data-roster-ticket-type="%s"]', ColumnMapping::ticketKey('Monday Night - Competitive')))->text());

        // The title names the division; a save of the page keeps it a suggestion, so the ticket type's choice still moves the team
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, $crawler->filter('[data-roster-team="1001"]')->attr('data-division'));
        $this->browser->submit($crawler->filter('#league-roster-choices')->form());
        $crawler = $this->browser->request('GET', $location);
        $form = $crawler->filter('#league-roster-choices')->form();
        $form['tickets[' . ColumnMapping::ticketKey('Monday Night - Competitive') . '][division]'] = LeagueFixture::LEAGUE_DIVISION_RELAXED;
        $this->browser->submit($form);
        $crawler = $this->browser->request('GET', $location);
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_RELAXED, $crawler->filter('[data-roster-team="1001"]')->attr('data-division'));

        // Every team: Competitive at venue A, by "Set for the selected"
        $form = $crawler->filter('#league-roster-choices button[name="apply_bulk"]')->form();
        $selected = $form->get('selected');
        foreach (is_array($selected) ? $selected : [$selected] as $checkbox) {
            self::assertInstanceOf(ChoiceFormField::class, $checkbox);
            $checkbox->tick();
        }
        $form['bulk[division]'] = LeagueFixture::LEAGUE_DIVISION_COMPETITIVE;
        $form['bulk[event]'] = LeagueFixture::VENUE_A;
        $this->browser->submit($form);
        self::assertResponseRedirects($location, 303);

        $crawler = $this->browser->request('GET', $location);
        self::assertCount(7, $crawler->filter('[data-roster-team][data-status="new"]'));
        self::assertCount(7, $crawler->filter('[data-roster-joins-from="4"]'));
        self::assertStringContainsString('Joins from Week 4', $crawler->filter('[data-roster-team="1001"]')->text());

        $this->browser->submit($crawler->filter('#league-roster-confirm')->form());
        self::assertResponseRedirects('/en/manage-league/' . self::LEAGUE . '/teams', 303);
        // Still being set up: the way back to the wizard stands there after the upload too
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE league SET published_at = NULL WHERE id = ?', [self::LEAGUE]);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('[data-flash="success"]', 'Done. New teams:');
        self::assertSelectorTextContains('[data-league-wizard-back]', 'Back to setting up');

        $database = self::getContainer()->get(Connection::class);
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, $database->fetchOne("SELECT e.division_id FROM league_entrant e INNER JOIN league_entrant_ticket t ON t.entrant_id = e.id WHERE t.league_id = ? AND t.external_id = '1004-2'", [self::LEAGUE]));
        self::assertSame('1001', $database->fetchOne("SELECT external_id FROM competition_participant WHERE competition_id = ? AND name = 'Avery Example'", [LeagueFixture::VENUE_A]));

        // The upload is used: its preview is gone
        $this->browser->request('GET', $location);
        self::assertResponseRedirects(self::IMPORT_URL, 303);
    }

    /**
     * A registration site's participant list uploaded alone: a roster - a choice per League value, the file's order, no
     * city, state or phone on the page or in the stash.
     */
    public function testAParticipantListUploadedAloneIsPreviewed(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->upload([$this->copy('participant-list.csv')]);
        $location = (string) $this->browser->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^' . self::IMPORT_URL . '/[0-9a-f]{32}$#', $location);

        $crawler = $this->browser->request('GET', $location);
        $this->assertResponseIsSuccessful();
        $page = $crawler->filter('main')->text();
        self::assertStringNotContainsString('league_roster.', $page, 'Untranslated key');
        self::assertStringContainsString('participant list', $crawler->filter('[data-roster-files]')->text());
        self::assertCount(4, $crawler->filter('[data-roster-team]'));
        self::assertStringContainsString('Avery Example', $crawler->filter('[data-roster-team]')->first()->text());

        foreach (['Monday - Team of 2-Open Competitive Division', 'Tuesdays - Team of 2- Development Division', 'Tuesdays - Team of 2 Open Competitive Division'] as $league) {
            self::assertCount(1, $crawler->filter('#league-roster-choices select[name="tickets[' . ColumnMapping::ticketKey($league) . '][division]"]'), $league);
        }

        // "Development Division" is none of the league's: asked about first, marked
        $first = $crawler->filter('[data-roster-ticket-types] li')->first();
        self::assertSame(ColumnMapping::ticketKey('Tuesdays - Team of 2- Development Division'), $first->attr('data-roster-ticket-type'));
        self::assertStringContainsString('division', (string) $first->attr('data-roster-type-missing'));
        self::assertStringContainsString('Choose a division', $first->filter('select')->first()->text());

        foreach (['555-02', 'Springfield', 'Illinois'] as $never) {
            self::assertStringNotContainsString($never, $page);
        }
        $this->assertStashHoldsNo(['555-02', 'Springfield', 'Shelbyville', 'Illinois', 'Wisconsin', 'Cell Phone']);
    }

    public function testAnUploadWithoutAFileIsToldInWords(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $this->browser->request('GET', self::IMPORT_URL);
        $this->browser->submit($page->filter('form.mng-card')->form());

        self::assertStringContainsString('Choose a file first.', (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString('upload.choose_file', (string) $this->browser->getResponse()->getContent());
    }

    public function testFilesItCannotTakeAreToldInWords(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $folder = sys_get_temp_dir();
        [$big, $empty, $picture] = [(string) tempnam($folder, 'roster-flow-'), (string) tempnam($folder, 'roster-flow-'), (string) tempnam($folder, 'roster-flow-')];
        file_put_contents($big, str_repeat("Avery Example,CZ\n", 350_000));
        file_put_contents($picture, (string) base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true));

        $this->upload([
            new UploadedFile($big, 'big.csv', 'text/csv', null, true),
            new UploadedFile($empty, 'empty.csv', 'text/csv', null, true),
            new UploadedFile($picture, 'picture.csv', 'text/csv', null, true),
            $this->copy('questionnaire.csv'),
        ]);

        self::assertResponseStatusCodeSame(422);
        $words = $this->browser->getCrawler()->filter('form.mng-card .invalid-feedback')->each(static fn (Crawler $error): string => $error->text());
        sort($words);
        self::assertSame([
            'Please upload an .xlsx workbook or a .csv, .tsv or .txt file.',
            'The file has no values.',
            'The file is too large – at most 5 MB.',
            'Upload at most 3 files at once.',
        ], $words);
    }

    public function testAFileNobodyRecognisesIsAnsweredOnThePage(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $notes = (string) tempnam(sys_get_temp_dir(), 'roster-flow-');
        file_put_contents($notes, "Name,Country\nAvery Example,CZ\n");

        $this->upload([new UploadedFile($notes, 'notes.csv', 'text/csv', null, true)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-controller~="organizer-landing"] [data-roster-errors][data-organizer-refused]', 'notes.csv');
    }

    public function testOnlyTheLeaguesOrganiserGetsThePage(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', self::IMPORT_URL);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param list<UploadedFile> $files
     */
    private function upload(array $files): void
    {
        $crawler = $this->browser->request('GET', self::IMPORT_URL);
        $this->assertResponseIsSuccessful();
        $tokenInput = $crawler->filter('form[action="' . self::IMPORT_URL . '"] input[name$="[_token]"]');
        $tokenName = (string) $tokenInput->attr('name');
        $formName = substr($tokenName, 0, (int) strpos($tokenName, '['));

        $this->browser->request('POST', self::IMPORT_URL, [$formName => ['_token' => $tokenInput->attr('value')]], [$formName => ['file' => $files]]);
    }

    private function copy(string $fixture): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'roster-flow-');
        copy(self::FIXTURES . $fixture, $path);

        return new UploadedFile($path, $fixture, 'text/csv', null, true);
    }

    /**
     * @param list<string> $values
     */
    private function assertStashHoldsNo(array $values): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);

        foreach ($filesystem->listContents('tmp-imports/league-' . self::LEAGUE, true)->filter(static fn (StorageAttributes $item): bool => $item->isFile()) as $file) {
            $content = $filesystem->read($file->path());

            foreach ($values as $value) {
                self::assertStringNotContainsString($value, $content, $file->path());
            }
        }
    }
}

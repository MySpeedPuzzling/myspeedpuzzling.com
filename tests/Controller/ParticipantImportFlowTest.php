<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportStash;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OwnIconFinder;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ColumnMapping;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundNameChoices;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The web flow of docs/features/competitions-management/participant-import-preview.md: preview (GET, state in the
 * URL) → confirm (POST, 303) / start over. Synthetic names only.
 */
final class ParticipantImportFlowTest extends WebTestCase
{
    private const string COMPETITION = CompetitionFixture::COMPETITION_WJPC_2024;
    private const string PARTICIPANTS_URL = '/en/participants-sheet/' . self::COMPETITION;

    /** "John Regular" is a participant of the event already (fixtures), "Alex Example" is new */
    private const string CSV = "Name,Country,Address,Rounds\nJohn Regular,cz,1 Sample Street,Final Round\nAlex Example,gb,2 Sample Street,Final Round\n";

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // The stash lives in the (in-memory) object storage of this kernel
        $this->browser->disableReboot();
    }

    public function testPreviewShowsTheMappingAndThePlan(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token));

        $this->assertResponseIsSuccessful();
        $response = $this->browser->getResponse();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('same-origin', $response->headers->get('Referrer-Policy'));
        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertStringNotContainsString('competition.participants.', $crawler->filter('main')->text(), 'Untranslated key');

        self::assertStringContainsString('participants.csv', $crawler->filter('turbo-frame#participant-import-preview')->text());
        self::assertSame('advance', $crawler->filter('turbo-frame#participant-import-preview')->attr('data-turbo-action'));

        // Detected mapping; the address column is visibly not imported
        self::assertSame('name', $this->selected($crawler, 'map[0]'));
        self::assertSame('country', $this->selected($crawler, 'map[1]'));
        self::assertSame('ignore', $this->selected($crawler, 'map[2]'));
        self::assertSame('round_names', $this->selected($crawler, 'map[3]'));
        self::assertStringContainsString('Not imported', $crawler->filter('#participant-import-columns tr[data-column="2"]')->text());
        self::assertStringContainsString('1 Sample Street', $crawler->filter('#participant-import-columns tr[data-column="2"]')->text());

        // CSV: encoding + separator selects
        self::assertCount(1, $crawler->filter('select[name="encoding"]'));
        self::assertCount(1, $crawler->filter('select[name="separator"]'));

        // Mode: "Update only" by default
        self::assertNotNull($crawler->filter('#participant-import-mode-update')->attr('checked'));

        // The plan
        self::assertCount(1, $crawler->filter('#participant-import-summary [data-import-action="new"]'));
        // The badge says what the number is (a "New: %count%" message lost its "New:" to the plural selector)
        self::assertSame('1 new', trim($crawler->filter('#participant-import-summary [data-import-action="new"]')->text()));
        // The row says it with the summary's plus
        self::assertCount(1, OwnIconFinder::find($crawler->filter('#participant-import-rows td:nth-child(2) .label-pill'), 'plus'));
        self::assertSame('1 unchanged', trim($crawler->filter('#participant-import-summary [data-import-action="unchanged"]')->text()));
        self::assertStringContainsString('Alex Example', $crawler->filter('#participant-import-rows')->text());
        self::assertStringContainsString('Country: United Kingdom', $crawler->filter('#participant-import-rows')->text());
        self::assertStringContainsString('On the site but not in the file – kept', $crawler->filter('#participant-import-removals')->text());

        // The confirm form carries the previewed state
        $form = $this->confirmForm($crawler);
        $values = $form->getPhpValues();
        self::assertSame('update', $values['mode']);
        self::assertSame(['name', 'country', 'ignore', 'round_names'], $values['map']);
        self::assertNotSame('', $values['fingerprint']);
        self::assertSame('_top', $crawler->filter('#participant-import-confirm form')->attr('data-turbo-frame'));
    }

    public function testMappingWithoutANameShowsNoPlan(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token));
        $form = $crawler->filter('#participant-import-form')->form();
        $form['map[0]'] = 'ignore';
        $crawler = $this->browser->submit($form);

        $this->assertResponseIsSuccessful();
        self::assertSame('ignore', $this->selected($crawler, 'map[0]'));
        self::assertStringContainsString('Choose the column with the participants', $crawler->filter('#participant-import-mapping-errors')->text());
        self::assertCount(0, $crawler->filter('#participant-import-plan'));
    }

    public function testAnotherEventsTokenIsNotFound(): void
    {
        $token = $this->stash(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->browser->request('GET', $this->previewUrl($token));

        $this->assertResponseStatusCodeSame(404);
    }

    public function testNonMaintainerIsForbidden(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', $this->previewUrl($token));

        $this->assertResponseStatusCodeSame(403);
    }

    public function testConfirmWithoutAValidTokenChangesNothing(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $form = $this->confirmForm($this->browser->request('GET', $this->previewUrl($token)));
        $form['_token'] = 'not-a-token';
        $this->browser->submit($form);

        $this->assertResponseStatusCodeSame(303);
        self::assertStringStartsWith($this->previewUrl($token) . '?', (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertSame(0, $this->participantsCalled('Alex Example'));

        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('The form expired', $crawler->filter('[data-flash="danger"]')->text());
        // Still the same preview, nothing applied
        self::assertCount(1, $crawler->filter('#participant-import-confirm form'));
    }

    public function testStalePreviewGoesBackToIt(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $form = $this->confirmForm($this->browser->request('GET', $this->previewUrl($token)));

        // Somebody else changes the event meanwhile
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, self::COMPETITION);
        self::assertNotNull($competition);
        $entityManager->persist(new CompetitionParticipant(Uuid::uuid7(), 'Casey Example', null, $competition));
        $entityManager->flush();

        $this->browser->submit($form);

        $this->assertResponseStatusCodeSame(303);
        self::assertStringStartsWith($this->previewUrl($token) . '?', (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertSame(0, $this->participantsCalled('Alex Example'));

        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('Something changed on the site since the preview', $crawler->filter('[data-flash="warning"]')->text());
        self::assertStringContainsString('Casey Example', $crawler->filter('#participant-import-removals')->text());
    }

    public function testConfirmImportsAndAnswersWithTheSummary(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $form = $this->confirmForm($this->browser->request('GET', $this->previewUrl($token)));
        $this->browser->submit($form);

        $this->assertResponseStatusCodeSame(303);
        $this->assertResponseRedirects(self::PARTICIPANTS_URL);
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('Import complete:', $crawler->filter('[data-flash="success"]')->text());

        // A second click on Confirm imports nothing again
        $this->browser->submit($form);
        $this->assertResponseStatusCodeSame(303);
        $this->assertResponseRedirects(self::PARTICIPANTS_URL);
    }

    /**
     * participant-linking.md §7.2: after the import the sheet says how many people may already have a profile, with the
     * way to the People tab's "Suggestions" - only when somebody may.
     */
    public function testTheSummarySaysWhoMayAlreadyHaveAProfile(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "INSERT INTO player (id, code, name, country, is_private, registered_at) VALUES (:id, 'ottavio1', 'Ottavio Flashcase', 'it', false, " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString()],
        );
        $token = $this->stash(self::COMPETITION, "Name,Country\nOttavio Flashcase,it\nAlex Example,gb\n");
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->browser->submit($this->confirmForm($this->browser->request('GET', $this->previewUrl($token))));

        $crawler = $this->browser->followRedirect();
        $flash = $crawler->filter('[data-link-suggestions-flash]');
        self::assertCount(1, $flash);
        // Ottavio at least (the event's list may hold other people a profile fits)
        self::assertMatchesRegularExpression('/^\\d+ (person|people) may already have a MySpeedPuzzling profile\\./', trim($flash->text()));
        self::assertStringContainsString('filter=suggestions', (string) $flash->filter('a')->attr('href'));
        self::assertStringContainsString('tab=people', (string) $flash->filter('a')->attr('href'));
    }

    public function testFullSyncNeedsTheCheckbox(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token) . '?mode=sync');

        $this->assertResponseIsSuccessful();
        self::assertNotNull($crawler->filter('#participant-import-mode-sync')->attr('checked'));
        // Participants of the event that are not in the file
        $removals = $crawler->filter('#participant-import-removals')->text();
        self::assertStringContainsString('Will be removed', $removals);
        self::assertStringContainsString('Jane Unconnected', $removals);
        self::assertCount(1, $crawler->filter('#participant-import-confirm input[name="confirm_removal"][required]'));
        self::assertStringNotContainsString('competition.participants.', $crawler->filter('main')->text(), 'Untranslated key');

        $form = $this->confirmForm($crawler);
        self::assertSame('sync', $form->getPhpValues()['mode']);

        // Without the box ticked (the browser would refuse; the server refuses too)
        $this->browser->submit($form);

        $this->assertResponseStatusCodeSame(303);
        self::assertStringStartsWith($this->previewUrl($token) . '?', (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->participantsCalled('Jane Unconnected'));
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('Please tick the box', $crawler->filter('[data-flash="danger"]')->text());
        self::assertNotNull($crawler->filter('#participant-import-mode-sync')->attr('checked'));

        $form = $this->confirmForm($crawler);
        /** @var \Symfony\Component\DomCrawler\Field\ChoiceFormField $checkbox */
        $checkbox = $form['confirm_removal'];
        $checkbox->tick();
        $this->browser->submit($form);

        $this->assertResponseStatusCodeSame(303);
        $this->assertResponseRedirects(self::PARTICIPANTS_URL);
    }

    public function testStartOverThrowsTheFileAway(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token));
        $form = $crawler->filter('form[action$="/' . $token . '/discard"]')->form();
        self::assertSame('_top', $crawler->filter('form[action$="/' . $token . '/discard"]')->attr('data-turbo-frame'));

        $this->browser->submit($form);

        $this->assertResponseStatusCodeSame(303);
        $this->assertResponseRedirects(self::PARTICIPANTS_URL);

        $this->browser->request('GET', $this->previewUrl($token));
        $this->assertResponseStatusCodeSame(404);
    }

    public function testConfirmOnAnAlreadyImportedFileSaysSo(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $form = $this->confirmForm($this->browser->request('GET', $this->previewUrl($token)));
        $this->browser->submit($form);
        $this->assertResponseRedirects(self::PARTICIPANTS_URL, 303);

        $this->browser->submit($form);
        $this->assertResponseRedirects(self::PARTICIPANTS_URL, 303);
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('This file was already imported.', $crawler->filter('[data-flash="info"]')->text());
        self::assertSame(1, $this->participantsCalled('Alex Example'));
    }

    public function testFullSyncSummaryTellsWhatItRemoved(): void
    {
        // Robin is in both rounds; the file lists the Final Round only
        $robin = $this->addParticipant('Robin Example');
        $this->addToRound($robin, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        $this->addToRound($robin, CompetitionRoundFixture::ROUND_WJPC_FINAL);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $token = $this->stash(self::COMPETITION, self::CSV . "Robin Example,cz,3 Sample Street,Final Round\n");
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $form = $this->confirmForm($this->browser->request('GET', $this->previewUrl($token) . '?mode=sync'));
        /** @var \Symfony\Component\DomCrawler\Field\ChoiceFormField $checkbox */
        $checkbox = $form['confirm_removal'];
        $checkbox->tick();
        $this->browser->submit($form);

        $this->assertResponseRedirects(self::PARTICIPANTS_URL, 303);
        $flash = $this->browser->followRedirect()->filter('[data-flash="success"]')->text();
        // Jane and the self-joined Michael; Robin's Qualification Round entry
        self::assertStringContainsString('2 removed', $flash);
        self::assertStringContainsString('Full sync also removed round entries: 1, pairs/teams left empty: 0.', $flash);
    }

    public function testALargeRemovalNeedsTheTypedNumber(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->addParticipant(sprintf('Leaving Example %d', $i));
        }
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token) . '?mode=sync');
        $label = $crawler->filter('label[for="participant-import-removed-count"]')->text();
        self::assertSame(1, preg_match('/\((\d+)\)/', $label, $match));
        // The twelve, Jane and the self-joined Michael
        self::assertSame('14', $match[1]);
        // The red button says it too
        self::assertSame('Import and remove 14 people', self::squash($crawler->filter('#participant-import-confirm-button.btn-delete')->text()));

        // A column not wanted stays not wanted through the refusal below
        $form = $crawler->filter('#participant-import-form')->form();
        $form['map[1]'] = 'ignore';
        $crawler = $this->browser->submit($form);

        foreach (['13', '14'] as $typed) {
            $form = $this->confirmForm($crawler);
            /** @var \Symfony\Component\DomCrawler\Field\ChoiceFormField $checkbox */
            $checkbox = $form['confirm_removal'];
            $checkbox->tick();
            $form['removed_count'] = $typed;
            $this->browser->submit($form);

            if ($typed === '13') {
                self::assertStringStartsWith($this->previewUrl($token) . '?', (string) $this->browser->getResponse()->headers->get('Location'));
                self::assertSame(1, $this->participantsCalled('Leaving Example 1'), 'Nothing written');
                $crawler = $this->browser->followRedirect();
                self::assertStringContainsString('The number you typed is not the number of people', $crawler->filter('[data-flash="danger"]')->text());
                self::assertSame('ignore', $this->selected($crawler, 'map[1]'));
                self::assertNotNull($crawler->filter('#participant-import-mode-sync')->attr('checked'));

                continue;
            }

            $this->assertResponseRedirects(self::PARTICIPANTS_URL, 303);
            self::assertSame(0, $this->participantsCalled('Leaving Example 1'));
        }
    }

    public function testNonMaintainerCannotConfirmNorDiscard(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['confirm', 'discard'] as $action) {
            $this->browser->request('POST', $this->previewUrl($token) . '/' . $action, ['_token' => 'whatever', 'mode' => 'update']);
            $this->assertResponseStatusCodeSame(403);
        }

        self::assertNotNull(self::getContainer()->get(ParticipantImportStash::class)->describe($token, self::COMPETITION));
        self::assertSame(0, $this->participantsCalled('Alex Example'));
    }

    public function testDiscardWithABadTokenThrowsNothingAway(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token));
        $form = $crawler->filter('form[action$="/' . $token . '/discard"]')->form();
        $form['_token'] = 'not-a-token';
        $this->browser->submit($form);

        $this->assertResponseRedirects(self::PARTICIPANTS_URL, 303);
        $this->browser->request('GET', $this->previewUrl($token));
        $this->assertResponseIsSuccessful();
    }

    public function testDiscardOfAnUnknownUploadClaimsNothing(): void
    {
        $token = $this->stash(self::COMPETITION);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token));
        $csrf = $crawler->filter('form[action$="/' . $token . '/discard"] input[name="_token"]')->attr('value');

        $this->browser->request('POST', $this->previewUrl(str_repeat('ab', 16)) . '/discard', ['_token' => $csrf]);

        $this->assertResponseRedirects(self::PARTICIPANTS_URL, 303);
        $crawler = $this->browser->followRedirect();
        self::assertStringNotContainsString('thrown away', $crawler->filter('main')->text());
        self::assertNotNull(self::getContainer()->get(ParticipantImportStash::class)->describe($token, self::COMPETITION));
    }

    public function testTheSheetWithTheNamesIsPreselected(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->setTitle('Info');
        $spreadsheet->getActiveSheet()->fromArray([['Event', 'Example Cup'], ['Venue', 'Sample Hall'], ['Contact', 'Organiser Example'], ['Fee', '10']]);
        $participants = $spreadsheet->createSheet();
        $participants->setTitle('Registrations');
        $participants->fromArray([['First name', 'Last name', 'Country'], ['Alex', 'Example', 'cz']]);

        $token = $this->stashXlsx($spreadsheet);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token));

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('Registrations', $crawler->filter('#participant-import-sheet option[selected]')->text());
        self::assertSame('first_name', $this->selected($crawler, 'map[0]'));

        // Another sheet: its own columns are read, the choices of the first one are not laid over them
        $form = $crawler->filter('#participant-import-form')->form();
        $form['sheet'] = '0';
        $crawler = $this->browser->submit($form);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('Info', $crawler->filter('#participant-import-sheet option[selected]')->text());
        self::assertCount(2, $crawler->filter('#participant-import-columns tbody tr'));
        self::assertNull($crawler->filter('select[name="map[0]"] option[value="first_name"]')->attr('selected'));

        // No sheet with a name column: the longest one
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->setTitle('Short');
        $spreadsheet->getActiveSheet()->fromArray([['Who', 'Where'], ['Alex Example', 'cz']]);
        $long = $spreadsheet->createSheet();
        $long->setTitle('Long');
        $long->fromArray([['Who', 'Where'], ['Alex Example', 'cz'], ['Bea Sample', 'de'], ['Cid Sample', 'at']]);

        $crawler = $this->browser->request('GET', $this->previewUrl($this->stashXlsx($spreadsheet)));
        self::assertStringContainsString('Long', $crawler->filter('#participant-import-sheet option[selected]')->text());
    }

    public function testATeamTheImportGivesReadsAsAChange(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, self::COMPETITION);
        self::assertNotNull($competition);
        $entityManager->persist(new CompetitionRound(Uuid::uuid7(), $competition, 'Pair Round', 60, TestClock::now()->modify('+40 days'), category: RoundCategory::Duo));
        $entityManager->flush();

        $token = $this->stash(self::COMPETITION, "Name,Rounds,Team: Pair Round\nAlex Example,Pair Round,Corner Crew\n");
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token));

        $this->assertResponseIsSuccessful();
        $team = $crawler->filter('#participant-import-rows tr[data-row="2"] [data-team-round="Pair Round"]');
        self::assertSame('Pair Round: → Corner Crew', preg_replace('/\s+/', ' ', trim($team->text())));
        self::assertCount(1, $team->filter('strong'));
    }

    /**
     * participant-linking.md §7.3: the Profile line names the profile ("→ #CODE · Name"), a kept link says who made it
     */
    public function testThePreviewNamesTheProfilesOfTheFile(): void
    {
        $csv = "Name,Code\nJane Unconnected,#admin\nJohn Regular,player1\nCasey Typo,#nobody7\nRobin One,#player4\nRobin Two,#player4\n";
        $token = $this->stash(self::COMPETITION, $csv);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token));

        $this->assertResponseIsSuccessful();
        self::assertSame('msp_player_id', $this->selected($crawler, 'map[1]'));
        self::assertStringNotContainsString('competition.participants.', $crawler->filter('main')->text(), 'Untranslated key');

        $jane = $crawler->filter('tr[data-row="2"]');
        self::assertSame('Profile: → #ADMIN · Admin User', self::squash($jane->filter('[data-import-profile="linked"]')->text()));
        // The msp_player_id change is the Profile line, not a UUID
        self::assertStringNotContainsString(PlayerFixture::PLAYER_ADMIN, $jane->text());
        self::assertStringContainsString('whose profile is called "Admin User"', $jane->text());

        self::assertSame('Profile: #PLAYER1 · John Doe', self::squash($crawler->filter('tr[data-row="3"] [data-import-profile="kept"]')->text()));
        self::assertStringContainsString('no MySpeedPuzzling player #nobody7', $crawler->filter('#participant-import-warnings')->text());
        self::assertStringContainsString('is in the file for different people (rows 5, 6)', $crawler->filter('#participant-import-warnings')->text());
        self::assertCount(0, $crawler->filter('tr[data-row="5"] [data-import-profile], tr[data-row="6"] [data-import-profile]'));
    }

    /**
     * Team rows (participant-import-preview.md "As built: team rows"): one block per team ticket, the ticket types'
     * rounds chosen on the preview and carried by the confirm
     */
    public function testTeamRowsAreOneBlockAndTicketTypesAreChosenOnThePreview(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, self::COMPETITION);
        self::assertNotNull($competition);
        $entityManager->persist(new CompetitionRound(Uuid::uuid7(), $competition, 'Relay Teams', 60, TestClock::now()->modify('+40 days'), category: RoundCategory::Team));
        $entityManager->flush();

        $csv = "Ticket type,Team name,Player 1 name,Player 2 name\nRelay Teams ticket,Corner Crew,Avery Example,Blake Sample\nVIP,,Casey Demo,\n";
        $token = $this->stash(self::COMPETITION, $csv);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token));

        $this->assertResponseIsSuccessful();
        self::assertStringNotContainsString('team_tickets.', $crawler->filter('main')->text(), 'Untranslated key');
        self::assertSame('ticket_type', $this->selected($crawler, 'map[0]'));
        self::assertSame('member_name', $this->selected($crawler, 'map[2]'));
        self::assertSame('member_name', $this->selected($crawler, 'map[3]'));

        // "VIP" names no round: the plan says so and cannot be confirmed
        $vip = 'tickets[' . ColumnMapping::ticketKey('VIP') . ']';
        self::assertSame('', $this->selected($crawler, $vip));
        self::assertCount(0, $crawler->filter('select[name="' . $vip . '"].is-invalid'), 'Not answered yet is no mistake');
        self::assertStringContainsString('Choose a round for the ticket type “VIP”', $crawler->filter('#participant-import-errors')->text());
        self::assertNotNull($crawler->filter('#participant-import-confirm button[type="submit"]')->attr('disabled'));

        // One block per team row: the team and its round once, its people below
        $block = $crawler->filter('#participant-import-rows tr[data-team-row="2"]');
        self::assertSame('2 Corner Crew · Relay Teams · 2 people', self::squash($block->text()));
        self::assertCount(2, $crawler->filter('#participant-import-rows tr[data-team-member-of="2"]'));
        self::assertStringContainsString('Member 2', $crawler->filter('#participant-import-rows tr[data-team-member-of="2"]')->eq(1)->text());

        $form = $crawler->filter('#participant-import-form')->form();
        $form[$vip] = ColumnMapping::TICKET_SKIP;
        $crawler = $this->browser->submit($form);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#participant-import-errors'));
        self::assertStringContainsString('the ticket type “VIP” is not imported', $crawler->filter('#participant-import-warnings')->text());

        $values = $this->confirmForm($crawler)->getPhpValues();
        self::assertIsArray($values['tickets']);
        self::assertSame(ColumnMapping::TICKET_SKIP, $values['tickets'][ColumnMapping::ticketKey('VIP')]);

        $crawler = $this->refusedAsStale($crawler);
        self::assertSame(ColumnMapping::TICKET_SKIP, $this->selected($crawler, $vip), 'A refusal keeps the choice');

        $this->browser->submit($this->confirmForm($crawler));
        $this->assertResponseRedirects(self::PARTICIPANTS_URL);

        $members = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM competition_participant_round cpr INNER JOIN competition_team ct ON ct.id = cpr.team_id WHERE ct.name = :team',
            ['team' => 'Corner Crew'],
        );
        self::assertIsNumeric($members);
        self::assertSame(2, (int) $members);
        self::assertSame(0, $this->participantsCalled('Casey Demo'));
    }

    /**
     * participant-import-preview.md "As built: round names the event does not have": the preview asks which round each
     * unknown round name means, Add is refused until every name has one (a round of another event is none), and the
     * button counts what goes into each round.
     */
    public function testRoundNamesTheEventHasNoRoundOfAreChosenOnThePreview(): void
    {
        $csv = "Name,Country,Rounds\nAvery Example,ca,Semifinal\nBlake Sample,ca,Final Round 1\n";
        $token = $this->stash(self::COMPETITION, $csv);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', $this->previewUrl($token));

        $this->assertResponseIsSuccessful();
        $semifinal = 'roundNames[' . RoundNameChoices::keyOf('Semifinal') . ']';
        $finalRound = 'roundNames[' . RoundNameChoices::keyOf('Final Round 1') . ']';
        self::assertStringNotContainsString('competition.participants.import.', $crawler->filter('main')->text(), 'Untranslated key');

        // "Final Round 1" differs from "Final Round" only by its number: preselected. "Semifinal": the organiser chooses
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_FINAL, $this->selected($crawler, $finalRound));
        self::assertSame('', $this->selected($crawler, $semifinal));
        self::assertCount(0, $crawler->filter('select[name="' . $semifinal . '"].is-invalid'), 'Not answered yet is no mistake');
        self::assertStringContainsString('Choose which round "Semifinal" (row 2) means', $crawler->filter('#participant-import-errors')->text());
        self::assertNotNull($crawler->filter('#participant-import-confirm button[type="submit"]')->attr('disabled'));

        // Confirming anyway - or with a round of another event slipped in - writes nothing
        $form = $this->confirmForm($crawler);
        $this->browser->submit($form);
        $this->assertResponseStatusCodeSame(303);
        $values = $form->getPhpValues();
        $values['roundNames'] = [RoundNameChoices::keyOf('Semifinal') => CompetitionRoundFixture::ROUND_CZECH_FINAL];
        $this->browser->request('POST', $form->getUri(), $values);
        $this->assertResponseStatusCodeSame(303);
        self::assertStringContainsString($this->previewUrl($token), (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertSame(0, $this->participantsCalled('Avery Example'));
        self::assertSame(0, $this->participantsCalled('Blake Sample'));

        // Chosen on the preview: Add says what goes where, and the confirm carries the choices
        $form = $crawler->filter('#participant-import-form')->form();
        $form[$semifinal] = CompetitionRoundFixture::ROUND_WJPC_FINAL;
        $crawler = $this->browser->submit($form);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#participant-import-errors'));
        self::assertSame('Add 2 · 1 round', self::squash($crawler->filter('#participant-import-confirm button[type="submit"]')->text()));
        self::assertSame('Into rounds: Final Round: 2 people', self::squash($crawler->filter('#participant-import-rounds')->text()));
        $confirmValues = $this->confirmForm($crawler)->getPhpValues();
        self::assertIsArray($confirmValues['roundNames']);
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_FINAL, $confirmValues['roundNames'][RoundNameChoices::keyOf('Semifinal')]);

        $crawler = $this->refusedAsStale($crawler);
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_FINAL, $this->selected($crawler, $semifinal), 'A refusal keeps the choice');

        $this->browser->submit($this->confirmForm($crawler));
        $this->assertResponseRedirects(self::PARTICIPANTS_URL);

        $entries = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT cp.name FROM competition_participant cp INNER JOIN competition_participant_round cpr ON cpr.participant_id = cp.id
             WHERE cpr.round_id = :round AND cp.name IN (:avery, :blake) ORDER BY cp.name',
            ['round' => CompetitionRoundFixture::ROUND_WJPC_FINAL, 'avery' => 'Avery Example', 'blake' => 'Blake Sample'],
        );
        self::assertSame(['Avery Example', 'Blake Sample'], $entries);
    }

    /**
     * The confirm button stands for the rows shown with it: never another sheet's, whatever is chosen above it.
     */
    public function testConfirmImportsOnlyTheSheetThatWasShown(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->setTitle('Registrations');
        $spreadsheet->getActiveSheet()->fromArray([['Name', 'Country'], ['Avery Example', 'ca'], ['Blake Example', 'ca']]);
        $waiting = $spreadsheet->createSheet();
        $waiting->setTitle('Waiting list');
        // The same columns, so the choices fit both sheets
        $waiting->fromArray([['Name', 'Country'], ['Casey Example', 'de']]);

        $token = $this->stashXlsx($spreadsheet);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $form = $this->confirmForm($this->browser->request('GET', $this->previewUrl($token) . '?sheet=0'));
        $this->browser->request('GET', $this->previewUrl($token) . '?sheet=1');

        // The other sheet's number with the plan of the first one: refused, nobody is imported
        $this->browser->request('POST', $form->getUri(), ['sheet' => '1'] + $form->getPhpValues());
        $this->assertResponseStatusCodeSame(303);
        self::assertStringContainsString('Something changed on the site since the preview', $this->browser->followRedirect()->filter('[data-flash="warning"]')->text());
        self::assertSame(0, $this->participantsCalled('Avery Example'));
        self::assertSame(0, $this->participantsCalled('Casey Example'));

        // The button as it was shown: the first sheet, although the second one was looked at later
        $this->browser->submit($form);
        $this->assertResponseRedirects(self::PARTICIPANTS_URL);
        self::assertSame(1, $this->participantsCalled('Avery Example'));
        self::assertSame(1, $this->participantsCalled('Blake Example'));
        self::assertSame(0, $this->participantsCalled('Casey Example'));
    }

    /**
     * Two organisers look at two files, the second one confirms a plan made before the first import.
     */
    public function testAFullSyncPlannedBeforeAnotherImportRemovesNobody(): void
    {
        $first = $this->stash(self::COMPETITION, "Name,Country\nAvery Example,ca\n");
        $second = $this->stash(self::COMPETITION, "Name,Country\nJohn Regular,cz\n");
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $firstForm = $this->confirmForm($this->browser->request('GET', $this->previewUrl($first)));
        $secondForm = $this->confirmForm($this->browser->request('GET', $this->previewUrl($second) . '?mode=sync'));
        self::assertSame('sync', $secondForm->getPhpValues()['mode']);
        self::assertArrayNotHasKey('confirm_removal', $secondForm->getPhpValues());

        $this->browser->submit($firstForm);
        $this->assertResponseRedirects(self::PARTICIPANTS_URL);

        $this->browser->request('POST', $secondForm->getUri(), ['confirm_removal' => '1', 'removed_count' => '2'] + $secondForm->getPhpValues());
        $this->assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('Something changed on the site since the preview', $crawler->filter('[data-flash="warning"]')->text());
        self::assertSame(1, $this->participantsCalled('Avery Example'));
        self::assertSame(1, $this->participantsCalled('Jane Unconnected'));

        // The new plan is shown, with the first import in it
        self::assertStringContainsString('Avery Example', $crawler->filter('#participant-import-removals')->text());
    }

    /**
     * Confirms what is no longer what the organiser saw: refused, back on the preview.
     */
    private function refusedAsStale(Crawler $crawler): Crawler
    {
        $form = $this->confirmForm($crawler);
        $this->browser->request('POST', $form->getUri(), ['fingerprint' => 'stale'] + $form->getPhpValues());
        $this->assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('Something changed on the site since the preview', $crawler->filter('[data-flash="warning"]')->text());

        return $crawler;
    }

    private static function squash(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function stash(string $competitionId, string $content = self::CSV): string
    {
        $path = tempnam(sys_get_temp_dir(), 'participant_import_test_');
        assert(is_string($path));
        file_put_contents($path, $content);

        $stashed = self::getContainer()->get(ParticipantImportStash::class)->keep(
            new UploadedFile($path, 'participants.csv', 'text/csv', null, true),
            $competitionId,
            PlayerFixture::PLAYER_ADMIN,
        );
        unlink($path);

        self::assertNotNull($stashed);

        return $stashed->token;
    }

    private function stashXlsx(Spreadsheet $spreadsheet): string
    {
        $path = tempnam(sys_get_temp_dir(), 'participant_import_test_');
        assert(is_string($path));
        (new XlsxWriter($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        $stashed = self::getContainer()->get(ParticipantImportStash::class)->keep(
            new UploadedFile($path, 'participants.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            self::COMPETITION,
            PlayerFixture::PLAYER_ADMIN,
        );
        unlink($path);

        self::assertNotNull($stashed);

        return $stashed->token;
    }

    private function addParticipant(string $name): CompetitionParticipant
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, self::COMPETITION);
        self::assertNotNull($competition);

        $participant = new CompetitionParticipant(Uuid::uuid7(), $name, 'cz', $competition);
        $entityManager->persist($participant);

        return $participant;
    }

    private function addToRound(CompetitionParticipant $participant, string $roundId): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $round = $entityManager->find(CompetitionRound::class, $roundId);
        self::assertNotNull($round);

        $entityManager->persist(new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round));
    }

    private function previewUrl(string $token, string $competitionId = self::COMPETITION): string
    {
        return '/en/import-event-participants/' . $competitionId . '/' . $token;
    }

    private function confirmForm(Crawler $crawler): Form
    {
        return $crawler->filter('#participant-import-confirm form')->form();
    }

    private function selected(Crawler $crawler, string $name): null|string
    {
        return $crawler->filter('select[name="' . $name . '"] option[selected]')->attr('value');
    }

    private function participantsCalled(string $name): int
    {
        /** @var int $count */
        $count = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM competition_participant WHERE competition_id = :competitionId AND name = :name AND deleted_at IS NULL',
            ['competitionId' => self::COMPETITION, 'name' => $name],
        );

        return $count;
    }
}

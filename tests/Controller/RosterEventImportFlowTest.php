<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\RosterUpload;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ColumnMapping;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A ticketing roster uploaded into a plain event (docs/features/leagues/roster-import.md "Into an event"): the exports
 * are joined at the upload, only the joined table is kept, the existing preview chooses the rounds of each ticket type
 * (several) and the confirm imports the teams with the captain carrying the ticket. Made-up people only.
 */
final class RosterEventImportFlowTest extends WebTestCase
{
    private const string COMPETITION = CompetitionFixture::COMPETITION_WJPC_2024;
    private const string MANAGE_URL = '/en/participants-sheet/' . self::COMPETITION;
    private const string IMPORT_URL = '/en/import-event-participants/' . self::COMPETITION;
    private const string FIXTURES = __DIR__ . '/../Services/ParticipantImport/Roster/fixtures/';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
    }

    protected function tearDown(): void
    {
        // The kept uploads count against the event's few at a time - never left behind for the next test
        self::getContainer()->get(Filesystem::class)->deleteDirectory('tmp-imports/' . self::COMPETITION);

        parent::tearDown();
    }

    public function testTwoExportsAreJoinedAndATicketMeansEveryNight(): void
    {
        $week1 = $this->addRound('Monday week 1', '+40 days');
        $week2 = $this->addRound('Monday week 2', '+47 days');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->upload([
            $this->copy('tickets-export.csv'),
            $this->copy('questionnaire.csv'),
        ]);

        $location = (string) $this->browser->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/en/import-event-participants/' . self::COMPETITION . '/[0-9a-f]{32}$#', $location);
        $crawler = $this->browser->request('GET', $location);
        $this->assertResponseIsSuccessful();

        $page = $crawler->filter('main')->text();
        self::assertStringNotContainsString('league_roster.', $page, 'Untranslated key');
        self::assertStringContainsString('tickets-export.csv', $crawler->filter('[data-roster-files]')->text());
        self::assertStringContainsString('1004', $crawler->filter('[data-roster-notes]')->text());
        // Phones, check-in statuses and buyer addresses never reach the page or the storage
        self::assertStringNotContainsString('555-01', $page);
        self::assertStringNotContainsString('Checked In', $page);
        $this->assertStashHoldsNo(['555-01', 'Checked In', 'Buyer Email']);

        // A ticket type without a round says so in words, nothing is red before somebody made a mistake
        $answers = $crawler->filter('[data-ticket-answer]');
        self::assertGreaterThan(0, $answers->count());
        self::assertCount($answers->count(), $crawler->filter('[data-ticket-answer="open"]'));
        self::assertSame('Choose a round…', trim($answers->first()->text()));
        self::assertCount(0, $crawler->filter('#participant-import-tickets .is-invalid, #participant-import-tickets [aria-invalid]'));

        // Every ticket type: both Monday rounds, the untitled one (only in the questionnaire) is skipped
        $tickets = [];
        foreach (['Monday Night - Competitive', 'Monday Night - Relaxed', 'Tuesday Night - Competitive'] as $title) {
            $tickets[ColumnMapping::ticketKey($title)] = [$week1, $week2];
        }
        $tickets[ColumnMapping::ticketKey('All tickets')] = [ColumnMapping::TICKET_SKIP];

        $crawler = $this->browser->request('GET', $location . '?' . http_build_query([...$this->state($crawler), 'tickets' => $tickets]));
        $this->assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-ticket="' . ColumnMapping::ticketKey('Monday Night - Competitive') . '"] input[type="checkbox"]:checked'));
        self::assertCount(0, $crawler->filter('[data-ticket-answer="open"]'), 'Every ticket type is answered');
        self::assertSame('Monday week 1, Monday week 2', trim($crawler->filter('[data-ticket="' . ColumnMapping::ticketKey('Monday Night - Competitive') . '"] [data-ticket-answer]')->text()));
        self::assertSame('Do not import', trim($crawler->filter('[data-ticket="' . ColumnMapping::ticketKey('All tickets') . '"] [data-ticket-answer]')->text()));

        $this->browser->submit($crawler->filter('#participant-import-confirm form')->form());
        $this->assertResponseRedirects(self::MANAGE_URL);

        $database = self::getContainer()->get(Connection::class);
        self::assertSame(
            ['1001', 'avery@example.com'],
            array_values((array) $database->fetchAssociative('SELECT external_id, email FROM competition_participant WHERE competition_id = ? AND name = ?', [self::COMPETITION, 'Avery Example'])),
        );
        // Corner Crew plays both nights; the questionnaire-only order was skipped
        self::assertSame(2, self::number($database->fetchOne("SELECT COUNT(*) FROM competition_team WHERE name = 'Corner Crew' AND round_id IN (?, ?)", [$week1, $week2])));
        self::assertSame(0, self::number($database->fetchOne("SELECT COUNT(*) FROM competition_participant WHERE competition_id = ? AND name = 'Finley Mock'", [self::COMPETITION])));
        $this->assertStashHoldsNo(['Avery Example']);
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : -1;
    }

    /**
     * Review 1: a single file goes the roster way only when it is a tickets or orders export beyond doubt
     * (RosterExportFormat::recognisedAlone()) - an ordinary list with an order number keeps today's path exactly.
     */
    public function testAPlainListWithAnOrderNumberKeepsTodaysPath(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $list = (string) tempnam(sys_get_temp_dir(), 'roster-flow-');
        file_put_contents($list, "Order #,First Name,Last Name,Team,Country\n1001,Avery,Example,Corner Crew,CZ\n");

        $this->upload([new UploadedFile($list, 'list.csv', 'text/csv', null, true)]);

        $crawler = $this->browser->request('GET', (string) $this->browser->getResponse()->headers->get('Location'));
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-roster-files]'), 'Not read as a roster');
        self::assertFalse(self::getContainer()->get(RosterUpload::class)->isRoster(new UploadedFile($list, 'list.csv', 'text/csv', null, true)));
        // Today's path keeps the uploaded file itself (the roster path keeps only the joined table)
        $this->assertStashHolds('Order #,First Name,Last Name,Team,Country');
    }

    public function testATicketsExportAloneIsReadAsARoster(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->upload([$this->copy('tickets-export.csv')]);

        $crawler = $this->browser->request('GET', (string) $this->browser->getResponse()->headers->get('Location'));
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-roster-files]'));
        $this->assertStashHoldsNo(['555-01']);
    }

    public function testAFileNobodyRecognisesNextToAnExportIsRefused(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $notes = (string) tempnam(sys_get_temp_dir(), 'roster-flow-');
        file_put_contents($notes, "Name,Country\nAvery Example,CZ\n");

        $this->upload([$this->copy('tickets-export.csv'), new UploadedFile($notes, 'notes.csv', 'text/csv', null, true)]);

        self::assertResponseRedirects(self::MANAGE_URL, 303);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('[data-flash="danger"]', 'notes.csv');
    }

    /**
     * @param list<UploadedFile> $files
     */
    private function upload(array $files): void
    {
        $crawler = $this->browser->request('GET', self::MANAGE_URL);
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
     * The preview's state as the confirm form carries it.
     *
     * @return array<mixed>
     */
    private function state(Crawler $crawler): array
    {
        $values = $crawler->filter('#participant-import-form')->form()->getPhpValues();
        unset($values['tickets']);

        return $values;
    }

    /**
     * @param list<string> $values
     */
    private function assertStashHoldsNo(array $values): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);
        $files = $filesystem->listContents('tmp-imports/' . self::COMPETITION, true)->filter(static fn (StorageAttributes $item): bool => $item->isFile());

        foreach ($files as $file) {
            $content = $filesystem->read($file->path());

            foreach ($values as $value) {
                self::assertStringNotContainsString($value, $content, $file->path());
            }
        }
    }

    private function assertStashHolds(string $value): void
    {
        $filesystem = self::getContainer()->get(Filesystem::class);
        $found = false;

        foreach ($filesystem->listContents('tmp-imports/' . self::COMPETITION, true) as $item) {
            $found = $found || ($item->isFile() && str_contains($filesystem->read($item->path()), $value));
        }

        self::assertTrue($found, 'The stash keeps the uploaded file');
    }

    private function addRound(string $name, string $when): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $competition = $entityManager->find(Competition::class, self::COMPETITION);
        self::assertNotNull($competition);

        $round = new CompetitionRound(Uuid::uuid7(), $competition, $name, 60, TestClock::now()->modify($when), category: RoundCategory::Duo);
        $entityManager->persist($round);
        $entityManager->flush();

        return $round->id->toString();
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\UnofficialResults;

use Doctrine\DBAL\Connection;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\ChangeOnlineVenueOpening;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Query\GetUnofficialRoundResults;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Services\ZonedDateTimeFormatter;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\UnofficialResults\UnofficialResultsScene;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Unofficial results on the pages (docs/features/online-competitions/venue-parts.md §5): "Send your time" on the venue
 * (the link, the form, a refusal answering 422, the browser's own list), the separate unranked section of the round's
 * results page, the hosts' section of the results desk, the export (rows only when there are accepted ones) and what an
 * account deletion leaves.
 */
final class UnofficialResultsPagesTest extends WebTestCase
{
    private const string VENUE = '/en/play/' . OnlineVenueScene::SLUG;
    private const string SEND = self::VENUE . '/send-your-time';
    private const string DESK = '/en/manage-round-results/' . OnlineVenueScene::SOLO;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        TurnstileHttpMock::reset();
        $this->browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        $this->database = self::getContainer()->get(Connection::class);
        OnlineVenueScene::build($this->database, self::getContainer()->get(MessageBusInterface::class));
    }

    public function testAGuestSendsTheirTimeOnTheVenueAndSeesItWait(): void
    {
        // Before the round's end: no link, and the page offers no round
        $this->browser->request('GET', self::VENUE);
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-unofficial-send-link]'));
        $crawler = $this->browser->request('GET', self::SEND);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-unofficial-no-rounds]'));
        self::assertStringNotContainsString('Online Round', (string) $this->browser->getResponse()->getContent());

        UnofficialResultsScene::ended($this->database);
        $crawler = $this->browser->request('GET', self::VENUE);
        self::assertSame(self::SEND, $crawler->filter('[data-unofficial-send-link] a')->attr('href'));

        $crawler = $this->browser->request('GET', self::SEND);
        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $this->browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('Online Round', $crawler->filter('[data-unofficial-round]')->text());
        // The deadline in the round's zone, named - not the server's Prague - with the visitor's own time filled in
        // beside it by the browser (event_local_time_controller.js)
        $this->database->executeStatement("UPDATE competition_round SET timezone = 'America/Toronto' WHERE id = :id", ['id' => OnlineVenueScene::SOLO]);
        $crawler = $this->browser->request('GET', self::SEND);
        $until = $crawler->filter('[data-unofficial-until]');
        self::assertSame('America/Toronto', $until->filter('time[data-event-time]')->attr('data-event-zone'));
        self::assertStringContainsString('Toronto Time', $until->text());
        self::assertStringStartsWith('Until ', $until->text());
        self::assertCount(1, $until->filter('.ev-time [data-local-time][hidden]'));
        self::assertSame('event-local-time', $crawler->filter('[data-venue-state="send-time"]')->attr('data-controller'));
        self::assertSame('multipart/form-data', $crawler->filter('[data-unofficial-send-form]')->attr('enctype'));
        self::assertCount(1, $crawler->filter('[data-turnstile-target="widget"]'));

        // A wrong passcode: 422, nothing stored
        $this->browser->request('POST', self::SEND, $this->fields(['passcode' => 'wrong']));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-unofficial-error="passcode"]'), $this->browser->getCrawler()->filter('[data-unofficial-send-form]')->text());
        self::assertEquals(0, $this->database->fetchOne('SELECT COUNT(*) FROM round_unofficial_result'));

        // A photo that is no picture of the site's types (an SVG): 422 on the photo, refused before anything is dispatched
        $svg = (string) tempnam(sys_get_temp_dir(), 'unofficial_');
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>');
        $this->browser->request('POST', self::SEND, $this->fields([]), ['photo' => new UploadedFile($svg, 'finished.svg', 'image/svg+xml', null, true)]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-unofficial-error="photo"]'));
        self::assertEquals(0, $this->database->fetchOne('SELECT COUNT(*) FROM round_unofficial_result'));

        $this->browser->request('POST', self::SEND, $this->fields([]));
        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::SEND . '?sent=1', $this->browser->getResponse()->headers->get('Location'));
        $cookie = null;
        foreach ($this->browser->getResponse()->headers->getCookies() as $one) {
            if ($one->getName() === OnlineVenueCookie::SENDER_NAME && $one->getPath() === self::VENUE) {
                $cookie = $one;
            }
        }
        self::assertNotNull($cookie, 'the browser keeps its sender key on the venue\'s paths');
        self::assertTrue($cookie->isHttpOnly());
        self::assertTrue($cookie->isSecure());
        $hash = $this->database->fetchOne('SELECT sender_key_hash FROM round_unofficial_result');
        self::assertSame(hash('sha256', 'unofficial-result:' . $cookie->getValue()), $hash);

        $this->browser->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie(OnlineVenueCookie::SENDER_NAME, (string) $cookie->getValue(), null, self::VENUE, 'localhost', true, true));
        $crawler = $this->browser->request('GET', self::SEND . '?sent=1');
        self::assertCount(1, $crawler->filter('[data-unofficial-sent]'));
        self::assertCount(1, $crawler->filter('[data-unofficial-mine-row="waiting"]'));
        self::assertStringContainsString('Zoe Zed', $crawler->filter('[data-unofficial-mine]')->text());
        self::assertCount(1, $crawler->filter('[data-unofficial-change]'));

        // Another browser sees nothing of it
        $this->browser->getCookieJar()->clear();
        $crawler = $this->browser->request('GET', self::SEND);
        self::assertCount(0, $crawler->filter('[data-unofficial-mine]'));
    }

    /**
     * Closing check-in stops only new arrivals (venue-parts.md §5 "As built: late times"): the link stays, a late time is
     * taken with the passcode, a new check-in is still refused - and a round whose late times are off offers nothing
     */
    public function testALateTimeComesWithCheckInClosedAndANewCheckInDoesNot(): void
    {
        UnofficialResultsScene::ended($this->database);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeOnlineVenueOpening(OnlineVenueScene::ORGANIZATION, false));

        $crawler = $this->browser->request('GET', self::VENUE);
        self::assertSame(self::SEND, $crawler->filter('[data-unofficial-send-link] a')->attr('href'));

        // A wrong passcode says only that - nothing about check-in
        $this->browser->request('POST', self::SEND, $this->fields(['passcode' => 'wrong']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('The passcode is wrong. Check it and try again.', trim($this->browser->getCrawler()->filter('[data-unofficial-error="passcode"]')->text()));

        $this->browser->request('POST', self::SEND, $this->fields([]));
        self::assertResponseStatusCodeSame(303);
        self::assertEquals(1, $this->database->fetchOne('SELECT COUNT(*) FROM round_unofficial_result'));

        // A new arrival at the event's next start (the round not run yet, in the check-in window): the same passcode opens no
        // check-in while it is closed
        $this->database->executeStatement('UPDATE competition_round SET stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id', ['id' => OnlineVenueScene::SOLO]);
        $this->browser->request('POST', self::VENUE, [
            '_token' => 'csrf-token',
            'action' => 'check_in',
            'event' => OnlineVenueScene::COMPETITION,
            'name' => 'Arthur Anonymous',
            'passcode' => OnlineVenueScene::PASSCODE,
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('check-in is not open yet', $this->browser->getCrawler()->filter('[data-venue-error="passcode"]')->text());
        self::assertEquals(0, $this->database->fetchOne('SELECT COUNT(*) FROM online_check_in_request'));
        self::assertNull($this->database->fetchOne("SELECT checked_in_at FROM competition_participant WHERE name = 'Arthur Anonymous'"));

        // "Allow late times" No: no link anywhere, the page offers no round, a send is refused
        UnofficialResultsScene::ended($this->database);
        $this->database->executeStatement('UPDATE online_round SET unofficial_days = 0 WHERE round_id = :round', ['round' => OnlineVenueScene::SOLO]);
        $this->browser->request('GET', self::VENUE);
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-unofficial-send-link]'));
        $crawler = $this->browser->request('GET', self::SEND);
        self::assertSame('No round takes times right now.', trim($crawler->filter('[data-unofficial-no-rounds]')->text()));
        $this->browser->request('POST', self::SEND, $this->fields(['names' => ['Yan Yew']]));
        self::assertResponseStatusCodeSame(422);
        self::assertEquals(1, $this->database->fetchOne('SELECT COUNT(*) FROM round_unofficial_result'));
    }

    public function testThePublicSectionIsApartFromTheRankingAndOnlyForAcceptedOnes(): void
    {
        UnofficialResultsScene::seed($this->database, ['Waiting Will'], status: 'waiting');
        $this->browser->request('GET', UnofficialResultsScene::RESULTS_PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-unofficial-results]'), 'no byte while none is accepted');
        self::assertStringNotContainsString('Waiting Will', (string) $this->browser->getResponse()->getContent());

        UnofficialResultsScene::seed($this->database, ['Zoe Zed'], seconds: 100);
        $crawler = $this->browser->request('GET', UnofficialResultsScene::RESULTS_PAGE);
        $section = $crawler->filter('[data-unofficial-results]');
        self::assertCount(1, $section);
        self::assertSame('Unofficial results', trim($section->filter('h2')->text()));
        self::assertCount(1, $section->filter('[data-unofficial-result]'));
        self::assertStringContainsString('Zoe Zed', $section->text());
        self::assertStringContainsString('0:01:40', $section->text());
        // Never among the ranked rows, and no place of its own
        self::assertSame(1, substr_count((string) $this->browser->getResponse()->getContent(), 'Zoe Zed'), 'only in its own section');
        self::assertCount(2, $section->filter('th'), 'who and the result - no place column');

        // A private player (PLAYER_PRIVATE) for a guest: nothing of the profile. A host's row keeps the organiser's name, like
        // the official results; a row the player sent shows no name at all (it was their profile's)
        UnofficialResultsScene::seed($this->database, ['Name On The List'], playerId: PlayerFixture::PLAYER_PRIVATE, source: 'host', seconds: 200);
        $crawler = $this->browser->request('GET', UnofficialResultsScene::RESULTS_PAGE);
        $row = $crawler->filter('[data-unofficial-result]')->eq(1);
        self::assertStringContainsString('Name On The List', $row->text());
        self::assertCount(0, $row->filter('a'));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, (string) $this->browser->getResponse()->getContent());
        $this->database->executeStatement("UPDATE round_unofficial_result SET source = 'sent' WHERE player_id = :player", ['player' => PlayerFixture::PLAYER_PRIVATE]);
        $crawler = $this->browser->request('GET', UnofficialResultsScene::RESULTS_PAGE);
        self::assertStringNotContainsString('Name On The List', $crawler->filter('[data-unofficial-results]')->text());
        self::assertStringContainsString('Hidden Puzzler', $crawler->filter('[data-unofficial-result]')->eq(1)->text());

        // A name the organisers hid (hidden-names.md): not in a host's row of that person either
        $this->database->executeStatement(
            "UPDATE round_unofficial_result SET source = 'host', player_id = :player, participant_id = :participant WHERE player_id = :private",
            ['player' => PlayerFixture::PLAYER_REGULAR, 'participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'private' => PlayerFixture::PLAYER_PRIVATE],
        );
        $this->database->executeStatement('UPDATE competition_participant SET name_hidden_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $section = $this->browser->request('GET', UnofficialResultsScene::RESULTS_PAGE)->filter('[data-unofficial-results]');
        self::assertStringContainsString('Hidden Puzzler', $section->text());
        self::assertStringNotContainsString('Name On The List', $section->html());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, $section->html());

        // Unpublished round: nothing
        $this->database->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => UnofficialResultsScene::ROUND]);
        $this->browser->request('GET', UnofficialResultsScene::RESULTS_PAGE);
        self::assertStringNotContainsString('Zoe Zed', (string) $this->browser->getResponse()->getContent());
    }

    public function testTheDeskListsThemAndTheExportAddsTheAcceptedOnes(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', self::DESK . '/export/csv');
        $without = (string) $this->browser->getInternalResponse()->getContent();
        self::assertStringNotContainsString('Unofficial', $without);

        UnofficialResultsScene::ended($this->database);
        UnofficialResultsScene::seed($this->database, ['Zoe Zed', 'Her Friend'], seconds: 4000, note: 'phone died');
        // Typed by a guest: never a formula in either format
        UnofficialResultsScene::seed($this->database, ['=HYPERLINK("https://evil.example")'], seconds: 5000, note: '=1+1');
        $waiting = UnofficialResultsScene::seed($this->database, ['Waiting Will'], status: 'waiting');
        $this->database->executeStatement("UPDATE round_unofficial_result SET photo_path = 'private/unofficial-results/x/photo.jpg' WHERE id = :id", ['id' => $waiting]);
        // The deadline in the round's own zone, named - as the send-your-time page says it, not the server's Prague
        $this->database->executeStatement("UPDATE competition_round SET timezone = 'America/Toronto' WHERE id = :id", ['id' => UnofficialResultsScene::ROUND]);

        $crawler = $this->browser->request('GET', self::DESK);
        self::assertResponseIsSuccessful();
        $desk = $crawler->filter('[data-unofficial-desk]');
        self::assertCount(1, $desk);
        $window = self::getContainer()->get(GetUnofficialRoundResults::class)->windowOfRound(UnofficialResultsScene::ROUND, self::getContainer()->get(ClockInterface::class)->now());
        self::assertNotNull($window);
        self::assertNotNull($window['closes_at']);
        $deadline = self::getContainer()->get(ZonedDateTimeFormatter::class)->format($window['closes_at'], 'America/Toronto');
        self::assertStringEndsWith('(Toronto Time)', $deadline);
        self::assertSame('People can send a time until ' . $deadline . '.', trim($desk->filter('[data-unofficial-window]')->text()));
        self::assertStringContainsString('Waiting Will', $desk->text());
        self::assertStringContainsString('phone died', $desk->text(), 'the note is for the hosts');
        self::assertStringContainsString('private/unofficial-results/x/photo.jpg', (string) $desk->filter('[data-unofficial-photo]')->attr('href'), 'the photo by a short-lived link');
        self::assertStringContainsString('X-Amz-Expires=900', (string) $desk->filter('[data-unofficial-photo]')->attr('href'));
        self::assertGreaterThan(0, $desk->filter('input[name="answer"][value="accept"]')->count());

        $this->browser->request('GET', self::DESK . '/export/csv');
        $csv = (string) $this->browser->getInternalResponse()->getContent();
        $lines = explode("\n", trim($csv));
        $before = explode("\n", trim($without));
        self::assertSame($before[0] . ',Unofficial', $lines[0]);
        // The official rows keep every cell, with an empty last one
        for ($i = 1; $i < count($before); $i++) {
            self::assertSame($before[$i] . ',', $lines[$i]);
        }
        self::assertCount(count($before) + 2, $lines);
        foreach ($lines as $line) {
            foreach (str_getcsv($line, ',', '"', '') as $cell) {
                self::assertStringStartsNotWith('=', (string) $cell, 'a CSV cell a spreadsheet would run');
            }
        }
        $last = str_getcsv($lines[count($lines) - 2], ',', '"', '');
        self::assertSame('', $last[0], 'no place');
        self::assertSame('Zoe Zed', $last[2]);
        self::assertSame('Zoe Zed, Her Friend', $last[3]);
        self::assertSame('1:06:40', $last[5]);
        self::assertSame('yes', end($last));
        self::assertStringNotContainsString('Waiting Will', $csv);

        $this->browser->request('GET', self::DESK . '/export/xlsx');
        $file = tempnam(sys_get_temp_dir(), 'xlsx_test_');
        self::assertIsString($file);
        try {
            file_put_contents($file, (string) $this->browser->getInternalResponse()->getContent());
            $spreadsheet = IOFactory::createReader('Xlsx')->load($file);
        } finally {
            unlink($file);
        }
        self::assertSame(['Results', 'Unofficial results'], $spreadsheet->getSheetNames());
        self::assertStringContainsString('Zoe Zed', $spreadsheet->getSheet(1)->getCell('A2')->getFormattedValue());
        foreach ($spreadsheet->getSheet(1)->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                self::assertNotSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_FORMULA, $cell->getDataType(), 'an XLSX cell a spreadsheet would run');
            }
        }
    }

    public function testTheSendersBellRowLeadsToTheVenuesPage(): void
    {
        $this->database->executeStatement(
            "INSERT INTO notification (id, type, notified_at, player_id, target_competition_round_id) VALUES (gen_uuid_v7(), 'UnofficialResultAccepted', " . \SpeedPuzzling\Web\Tests\TestClock::SQL_NOW . ', :player, :round)',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'round' => OnlineVenueScene::SOLO],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-testid="unofficial-result-notification"]');
        self::assertCount(1, $row);
        self::assertStringContainsString('Your time for Online Round (Online Test Cup) was accepted', $row->text());
        $link = (string) $row->filter('a.ntf-sentence')->attr('href');
        self::assertSame('/en/unofficial-result/round/' . OnlineVenueScene::SOLO, $link);

        $this->browser->request('GET', $link);
        self::assertResponseRedirects(self::SEND);
    }

    public function testAnAccountDeletionTakesWhatItSentAndKeepsWhatAHostAdded(): void
    {
        $sent = UnofficialResultsScene::seed($this->database, ['Stripe Sender'], playerId: PlayerFixture::PLAYER_WITH_STRIPE);
        $added = UnofficialResultsScene::seed($this->database, ['Stripe Added'], playerId: PlayerFixture::PLAYER_WITH_STRIPE, source: 'host');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeletePlayer(PlayerFixture::PLAYER_WITH_STRIPE));

        self::assertFalse($this->database->fetchOne('SELECT id FROM round_unofficial_result WHERE id = :id', ['id' => $sent]));
        self::assertNull($this->database->fetchOne('SELECT player_id FROM round_unofficial_result WHERE id = :id', ['id' => $added]));
    }

    /**
     * @param array<string, string|list<string>> $fields
     * @return array<string, mixed>
     */
    private function fields(array $fields): array
    {
        return $fields + [
            '_token' => 'csrf-token',
            'round' => OnlineVenueScene::SOLO,
            'passcode' => OnlineVenueScene::PASSCODE,
            'names' => ['Zoe Zed'],
            'hours' => '1',
            'minutes' => '2',
            'seconds' => '3',
            'note' => 'my phone died',
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN,
        ];
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * docs/features/event-calendar.md. The suite's now is Wednesday 14 October 2026, 14:00 in Prague.
 */
final class OwnEventCalendarControllerTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string FIRST = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    private const string SECOND = '018d0005-0000-0000-0000-0000000000a2';
    private const string ROW = '018d0005-0000-0000-0000-0000000000c1';
    private const string FILE = '/en/my-calendar/' . self::EVENT . '.ics';
    private const string PAGE = '/en/events/czech-nationals-2024';
    private const string IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/26.1 Mobile/15E148 Safari/604.1';

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        $this->set('competition', "date_from = '2026-10-20', date_to = '2026-10-21', location = 'Brno', location_country_code = 'cz', competitor_pages = true", self::EVENT);
        $this->set('competition_round', "name = 'Final', starts_at = '2026-10-20 08:00', timezone = 'Europe/Prague', minutes_limit = 90, day_known = true, start_time_known = true, table_labels = '[\"A 1\", \"A 2\"]'", self::FIRST);
        $this->database->insert('competition_round', ['id' => self::SECOND, 'competition_id' => self::EVENT, 'name' => 'Pairs', 'minutes_limit' => 60, 'starts_at' => '2026-10-21 12:00:00', 'timezone' => 'Europe/Prague', 'category' => 'duo']);
        $this->database->insert('competition_participant', ['id' => self::ROW, 'competition_id' => self::EVENT, 'name' => 'Somebody', 'source' => 'self_joined', 'player_id' => PlayerFixture::PLAYER_REGULAR]);
        $this->entry(self::FIRST, 2);
        $this->entry(self::SECOND, null);
    }

    public function testTheFileHasTheirRounds(): void
    {
        $this->signIn();
        $file = $this->file();
        $headers = $this->browser->getResponse()->headers;

        self::assertSame('text/calendar; charset=utf-8', $headers->get('Content-Type'));
        self::assertSame('inline; filename=myspeedpuzzling.ics', $headers->get('Content-Disposition'));
        self::assertStringContainsString('no-store', (string) $headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $headers->get('Cache-Control'));
        self::assertStringNotContainsString('public', (string) $headers->get('Cache-Control'));

        self::assertSame(2, substr_count($file, 'BEGIN:VEVENT'));
        self::assertStringContainsString("DTSTART:20261020T080000Z\r\nDTEND:20261020T093000Z\r\nSUMMARY:Czech National Championship 2024: Final\r\nLOCATION:Brno\\, Czech", $file);
        self::assertStringContainsString("DTSTART:20261021T120000Z\r\nDTEND:20261021T130000Z\r\nSUMMARY:Czech National Championship 2024: Pairs\r\n", $file);
        self::assertStringContainsString('DESCRIPTION:Tue 20 Oct\, 10:00 Central European Time\n', $file, 'The clock of the place, with its zone');
        self::assertStringContainsString('Your table: A 2\n', $file);
        self::assertStringContainsString("URL:http://localhost/en/events/czech-nationals-2024\r\n", $file);

        // Added again it is the same entry, for somebody else another one
        self::assertSame($this->uids($file), $this->uids($this->file()));
        $this->set('competition_participant', "player_id = '" . PlayerFixture::PLAYER_WITH_FAVORITES . "'", self::ROW);
        $this->browser->restart();
        $this->signIn(PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame([], array_intersect($this->uids($file), $this->uids($this->file())));
    }

    public function testWhatIsNotKnownIsNotSaid(): void
    {
        $this->signIn();
        $this->set('competition', 'competitor_pages = false', self::EVENT);
        $this->set('competition_round', 'start_time_known = false, minutes_limit = NULL', self::FIRST);
        $this->set('competition_round', 'minutes_limit = NULL', self::SECOND);
        $file = $this->file();
        self::assertStringContainsString("DTSTART;VALUE=DATE:20261020\r\nDTEND;VALUE=DATE:20261021\r\n", $file);
        self::assertStringContainsString("DTSTART:20261021T120000Z\r\nSUMMARY", $file);
        self::assertStringContainsString('The time is not known yet', $file);
        self::assertStringNotContainsString('Your table', $file, 'The numbers are the organiser\'s own plan');

        // No day of any round, or no round at all: the event itself
        foreach (["UPDATE competition_round SET day_known = false, start_time_known = false WHERE competition_id = '" . self::EVENT . "'", "DELETE FROM competition_participant_round WHERE participant_id = '" . self::ROW . "'"] as $statement) {
            $this->database->executeStatement($statement);
            $file = $this->file();
            self::assertSame(1, substr_count($file, 'BEGIN:VEVENT'));
            self::assertStringContainsString("DTSTART;VALUE=DATE:20261020\r\nDTEND;VALUE=DATE:20261022\r\nTRANSP:TRANSPARENT\r\nSUMMARY:Czech National Championship 2024\r\n", $file);
        }
    }

    public function testTheDayAndTheClockAreThoseOfThePlace(): void
    {
        $this->signIn();
        // The evening of the 19th there is the 20th in UTC; the morning of the 22nd there is still the 21st
        $this->set('competition_round', "starts_at = '2026-10-20 03:00', timezone = 'America/Los_Angeles'", self::FIRST);
        $this->set('competition_round', "starts_at = '2026-10-21 23:00', timezone = 'Asia/Tokyo'", self::SECOND);
        $file = str_replace("\r\n ", '', $this->file());

        self::assertStringContainsString("DTSTART:20261020T030000Z\r\nDTEND:20261020T043000Z\r\n", $file);
        self::assertStringContainsString('DESCRIPTION:Mon 19 Oct\, 20:00 Pacific Time\n', $file);
        self::assertStringContainsString("DTSTART:20261021T230000Z\r\nDTEND:20261022T000000Z\r\n", $file);
        self::assertStringContainsString('DESCRIPTION:Thu 22 Oct\, 08:00 Japan', $file);

        $google = implode(' ', array_map(rawurldecode(...), $this->googleLinks($this->browser->request('GET', self::PAGE))));
        self::assertStringContainsString('20261020T030000Z/20261020T043000Z', $google);
        self::assertStringContainsString('20261021T230000Z/20261022T000000Z', $google);

        // Only the day is known: the day there, not the one in UTC
        $this->set('competition_round', 'start_time_known = false', self::FIRST);
        self::assertStringContainsString("DTSTART;VALUE=DATE:20261019\r\nDTEND;VALUE=DATE:20261020\r\n", $this->file());
    }

    public function testASecretPuzzleAndThePartnerAreNotInIt(): void
    {
        $puzzle = $this->database->fetchAssociative('SELECT id, name FROM puzzle ORDER BY id LIMIT 1');
        self::assertIsArray($puzzle);
        self::assertIsString($puzzle['name']);
        $this->database->executeStatement('DELETE FROM competition_round_puzzle WHERE round_id = ?', [self::SECOND]);
        $this->database->insert('competition_round_puzzle', ['id' => Uuid::uuid7()->toString(), 'round_id' => self::SECOND, 'puzzle_id' => $puzzle['id'], 'hide_until_round_starts' => 'true']);
        $this->database->insert('competition_team', ['id' => '018d0005-0000-0000-0000-0000000000d1', 'round_id' => self::SECOND, 'name' => 'The Hidden Two']);
        $this->database->insert('competition_participant', ['id' => '018d0005-0000-0000-0000-0000000000c2', 'competition_id' => self::EVENT, 'name' => 'Paula Partner', 'source' => 'imported']);
        $this->entry(self::SECOND, null, '018d0005-0000-0000-0000-0000000000c2');
        $this->database->executeStatement("UPDATE competition_participant_round SET team_id = '018d0005-0000-0000-0000-0000000000d1' WHERE round_id = ?", [self::SECOND]);
        $this->signIn();
        $all = str_replace("\r\n ", '', $this->file()) . implode(' ', $this->googleLinks($this->browser->request('GET', self::PAGE)));

        foreach (['Paula', 'Hidden Two', $puzzle['name'], rawurlencode($puzzle['name'])] as $kept) {
            self::assertStringNotContainsString($kept, $all);
        }
    }

    public function testWhoeverHasNothingToPutThereIsLedToTheEvent(): void
    {
        $this->browser->request('GET', self::FILE);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->browser->getResponse()->headers->get('Location'));

        $this->signIn(PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('GET', self::FILE);
        self::assertResponseRedirects(self::PAGE);
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));

        $this->browser->restart();
        $this->signIn();

        foreach (
            [
            'on the waitlist' => ['competition_participant', "registration_status = 'waitlisted'", self::ROW],
            'not going any more' => ['competition_participant', "deleted_at = '2026-10-14 10:00'", self::ROW],
            'online' => ['competition', 'is_online = true', self::EVENT],
            ] as $what => [$table, $set, $id]
        ) {
            $this->database->beginTransaction();
            $this->set($table, $set, $id);
            $this->browser->request('GET', self::FILE);
            self::assertResponseRedirects(self::PAGE, message: $what);
            self::assertCount(0, $this->browser->request('GET', self::PAGE)->filter('[data-add-to-calendar]'), $what);
            $this->database->rollBack();
        }

        // Nothing ahead: over, and for one round of two only the other one
        $this->set('competition_round', "starts_at = '2026-10-14 08:00'", self::FIRST);
        self::assertSame(1, substr_count($this->file(), 'BEGIN:VEVENT'));
        $this->set('competition_round', "starts_at = '2026-10-14 08:00'", self::SECOND);
        $this->browser->request('GET', self::FILE);
        self::assertResponseRedirects(self::PAGE);
        self::assertCount(0, $this->browser->request('GET', self::PAGE)->filter('[data-add-to-calendar]'));
    }

    public function testADraftHasNone(): void
    {
        $this->signIn();
        $this->file();
        $this->set('competition', 'is_draft = true', self::EVENT);
        $this->browser->request('GET', self::FILE);
        self::assertResponseStatusCodeSame(404);

        $this->browser->restart();
        // Also not for its team
        $this->signIn(PlayerFixture::PLAYER_ADMIN);
        $this->set('competition_participant', "player_id = '" . PlayerFixture::PLAYER_ADMIN . "'", self::ROW);
        $this->browser->request('GET', self::FILE);
        self::assertResponseStatusCodeSame(404);
        $page = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-add-to-calendar]'));
    }

    public function testTheButton(): void
    {
        $guest = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $guest->filter('[data-add-to-calendar]'));

        $this->signIn();
        $page = $this->browser->request('GET', self::PAGE);
        $list = $page->filter('#taking-part [data-add-to-calendar="list"]');
        self::assertCount(1, $page->filter('[data-add-to-calendar]'));
        self::assertSame('Add to my calendar', trim($list->filter('button')->text()));
        self::assertCount(0, $list->filter('.btn-primary'));
        self::assertSame(
            ['Google Calendar: FinalTue 20 Oct, 10:00 Central European Time', 'Google Calendar: PairsWed 21 Oct, 14:00 Central European Time', 'Apple Calendar, Outlook and othersAll your rounds in one file'],
            $list->filter('.action-list-words')->each(static fn (Crawler $words): string => trim($words->text())),
        );
        self::assertSame(self::FILE, $list->filter('[data-calendar-file]')->attr('href'));
        $links = $this->googleLinks($page);
        self::assertStringContainsString('dates=20261020T080000Z%2F20261020T093000Z', $links[0]);
        self::assertStringContainsString('20261021T120000Z%2F20261021T130000Z', $links[1]);

        // The iPhone's calendar takes the file itself, in Safari and from the app; Android gets the list there too
        foreach ([[self::IPHONE, 'file'], [NativeChromeTest::ios(), 'file'], [NativeChromeTest::android(), 'list']] as [$userAgent, $kind]) {
            $button = $this->browser->request('GET', self::PAGE, server: ['HTTP_USER_AGENT' => $userAgent])->filter('[data-add-to-calendar]');
            self::assertSame($kind, $button->attr('data-add-to-calendar'), $userAgent);
            self::assertSame($kind === 'file' ? self::FILE : null, $button->attr('href'), $userAgent);
        }
    }

    public function testWhereTheirRegistrationIsShown(): void
    {
        $this->set('competition', 'registration_managed = true', self::EVENT);
        $this->set('competition_participant', "registration_status = 'reserved'", self::ROW);
        $this->signIn();

        foreach ([self::PAGE, '/en/my-registration/' . self::EVENT] as $url) {
            $page = $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertCount(1, $page->filter('[data-add-to-calendar="list"]'), $url);
        }

        $this->set('competition_participant', "registration_status = 'waitlisted'", self::ROW);

        foreach ([self::PAGE, '/en/my-registration/' . self::EVENT] as $url) {
            self::assertCount(0, $this->browser->request('GET', $url)->filter('[data-add-to-calendar]'), $url);
            self::assertResponseIsSuccessful($url);
        }
    }

    /**
     * An installed app opens the file in the phone's browser, which is signed in only by the ticket
     */
    public function testTheAppsOpenItInThePhonesBrowser(): void
    {
        $this->signIn();
        $this->browser->request('POST', '/native/browser-ticket', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios(), 'HTTP_X_MSP_NATIVE' => '1'], content: (string) json_encode(['url' => 'http://localhost' . self::FILE]));
        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($answer);
        self::assertIsString($answer['url']);
        $this->browser->getCookieJar()->clear();
        $this->browser->request('GET', $answer['url'], server: ['HTTP_USER_AGENT' => self::IPHONE]);
        self::assertResponseIsSuccessful();
        self::assertSame('text/calendar; charset=utf-8', $this->browser->getResponse()->headers->get('Content-Type'));
        self::assertSame(2, substr_count((string) $this->browser->getResponse()->getContent(), 'BEGIN:VEVENT'));
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
    }

    private function signIn(string $playerId = PlayerFixture::PLAYER_REGULAR): void
    {
        TestingLogin::asPlayer($this->browser, $playerId);
    }

    private function file(): string
    {
        $this->browser->request('GET', self::FILE);
        self::assertResponseIsSuccessful();

        return str_replace("\r\n ", '', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * @return list<string>
     */
    private function uids(string $file): array
    {
        preg_match_all('/^UID:(.+)\r$/m', $file, $uids);
        self::assertCount(2, $uids[1]);

        return $uids[1];
    }

    /**
     * @return list<string>
     */
    private function googleLinks(Crawler $page): array
    {
        $links = $page->filter('[data-calendar-google]')->each(static fn (Crawler $link): string => (string) $link->attr('href'));
        self::assertCount(2, $links);

        return $links;
    }

    private function entry(string $roundId, null|int $table, string $participantId = self::ROW): void
    {
        $this->database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => $participantId, 'round_id' => $roundId, 'table_number' => $table]);
    }

    private function set(string $table, string $values, string $id): void
    {
        self::assertSame(1, $this->database->executeStatement("UPDATE {$table} SET {$values} WHERE id = ?", [$id]));
    }
}

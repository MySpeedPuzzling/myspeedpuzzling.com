<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\UnofficialResults;

use Doctrine\DBAL\Connection;
use PhpOffice\PhpSpreadsheet\IOFactory;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\UnofficialResults\UnofficialResultsScene;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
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
        self::assertSame('multipart/form-data', $crawler->filter('[data-unofficial-send-form]')->attr('enctype'));
        self::assertCount(1, $crawler->filter('[data-turnstile-target="widget"]'));

        // A wrong passcode: 422, nothing stored
        $this->browser->request('POST', self::SEND, $this->fields(['passcode' => 'wrong']));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-unofficial-error="passcode"]'), $this->browser->getCrawler()->filter('[data-unofficial-send-form]')->text());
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
        UnofficialResultsScene::seed($this->database, ['Waiting Will'], status: 'waiting');

        $crawler = $this->browser->request('GET', self::DESK);
        self::assertResponseIsSuccessful();
        $desk = $crawler->filter('[data-unofficial-desk]');
        self::assertCount(1, $desk);
        self::assertStringContainsString('Waiting Will', $desk->text());
        self::assertStringContainsString('phone died', $desk->text(), 'the note is for the hosts');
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
        self::assertCount(count($before) + 1, $lines);
        $last = str_getcsv((string) end($lines), ',', '"', '');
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
     * @param array<string, string> $fields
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

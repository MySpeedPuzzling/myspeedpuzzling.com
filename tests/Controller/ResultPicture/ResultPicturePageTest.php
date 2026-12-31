<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultPicture;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Results\TimePredictionResult;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;
use SpeedPuzzling\Web\Value\TimePredictionSource;
use DateTimeImmutable;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Share your result" (docs/features/result-picture.md): whose result it is, and what the server puts into the editor -
 * every text ready in the player's language, the pictures from this site's own address, the members' prediction only for
 * members.
 */
final class ResultPicturePageTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string JOHNS_BEST = PuzzleSolvingTimeFixture::TIME_08;
    private const string PAIR = PuzzleSolvingTimeFixture::TIME_12;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    /** docs/features/mobile-apps/share-studio.md: an app that takes pictures, and Meta's App ID without which Instagram refuses */
    public function testInstagramsButtonNeedsANewAppAndTheAppId(): void
    {
        [$browser] = self::browserWithBoxes();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $editor = static fn (string $agent): Crawler => $browser->request('GET', '/en/result/' . self::JOHNS_BEST . '/picture', server: ['HTTP_USER_AGENT' => $agent]);
        $new = NativeChromeTest::ios('share', 'image-actions', 'picture-share');
        self::assertCount(0, $editor($new)->filter('[data-testid="result-picture-story"], [data-result-picture-story-app-value]'), 'no App ID set');
        self::assertResponseIsSuccessful();

        $this->overrideFeatureFlagEnvValue('INSTAGRAM_STORIES_APP_ID', '123');
        $crawler = $editor($new);
        self::assertSame('123', $crawler->filter('.rpe')->attr('data-result-picture-story-app-value'));
        self::assertSame('Share to your Instagram story', $crawler->filter('[data-testid="result-picture-story"][hidden]')->attr('aria-label'), 'hidden until the app says that Instagram is there');

        foreach ([NativeChromeTest::ios('share', 'image-actions'), NativeChromeTest::android('share', 'image-actions'), 'Mozilla/5.0'] as $agent) {
            self::assertCount(0, $editor($agent)->filter('[data-testid="result-picture-story"], [data-result-picture-story-app-value]'), $agent);
            self::assertResponseIsSuccessful();
        }
    }

    /** The row keeps its place and says nothing until the script knows; what will not be there takes no room from the grey shape */
    public function testTheRowOfButtonsIsPrintedAsNearToItsLastStateAsTheServerKnows(): void
    {
        [$browser] = self::browserWithBoxes();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $rows = [
            'Mozilla/5.0' => [['save', 'label'], 0],
            NativeChromeTest::ios('share', 'image-actions', 'picture-share') => [['save'], 0],
            NativeChromeTest::android('share', 'image-actions', 'picture-share') => [['save'], 1],
            NativeChromeTest::android('share') => [[], 1],
        ];

        foreach ($rows as $agent => [$small, $room]) {
            $editor = $browser->request('GET', '/en/result/' . self::JOHNS_BEST . '/picture', server: ['HTTP_USER_AGENT' => $agent]);
            self::assertResponseIsSuccessful();
            self::assertSame($small, $editor->filter('.rpe-actions.is-untold > .rpe-actions__small[data-result-picture-target]:not([hidden])')->each(static fn (Crawler $button): null|string => $button->attr('data-result-picture-target')), $agent);
            self::assertCount($room, $editor->filter('.rpe > script:first-child'), 'the room over an Android phone\'s own bar, before the first paint: ' . $agent);
        }
    }

    public function testTheEditorBringsThePicturesAndTheFactsReadyToDraw(): void
    {
        [$browser, $connection] = self::browserWithBoxes();
        $storage = $browser->getContainer()->get(Filesystem::class);
        $storage->write('tests/own-photo.jpg', self::picture(40, 30));
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :photo WHERE id = :id', ['photo' => 'tests/own-photo.jpg', 'id' => self::JOHNS_BEST]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $result = $browser->request('GET', '/en/time-added/' . self::JOHNS_BEST);
        $open = $result->filter('[data-testid="result-picture-open"]');
        self::assertSame('Share your result', trim($open->text()));

        // An app that cannot share a picture keeps the share sheet
        $app = $browser->request('GET', '/en/time-added/' . self::JOHNS_BEST, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']]);
        self::assertCount(0, $app->filter('[data-testid="result-picture-open"]'));
        self::assertCount(1, $app->filter('[data-testid="result-share-entry"] [data-testid="result-share-open"]'));
        foreach ([NativeChromeTest::ios('share', 'image-actions'), NativeChromeTest::android('share', 'image-actions')] as $shell) {
            $app = $browser->request('GET', '/en/time-added/' . self::JOHNS_BEST, server: ['HTTP_USER_AGENT' => $shell]);
            self::assertCount(0, $app->filter('[data-testid="result-share-open"]'));
            $editor = $browser->request('GET', (string) $app->filter('[data-testid="result-picture-open"]')->attr('href'), server: ['HTTP_USER_AGENT' => $shell]);
            self::assertResponseIsSuccessful();
            self::assertSame('/en/result/' . self::JOHNS_BEST . '/picture/share', $editor->filter('.rpe')->attr('data-result-picture-share-url-value'));
            self::assertCount(1, $editor->filter('.rpe[data-native-prevent-pull-to-refresh]'));
        }

        $crawler = $browser->request('GET', (string) $open->attr('href'), server: ['HTTP_USER_AGENT' => 'Mozilla/5.0']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('noindex', $crawler->filter('meta[name="robots"]')->attr('content') ?? '');
        self::assertStringContainsString('/time-added/' . self::JOHNS_BEST, (string) $crawler->filter('.rpe-head a.web-back')->attr('href'));
        self::assertStringContainsString('/result/' . self::JOHNS_BEST . '/share', (string) $crawler->filter('[data-testid="result-picture-fallback"] a')->attr('href'), 'a way to the share sheet when the editor breaks');
        // The numbers' heaviest weight, which the page's own font does not have
        self::assertStringContainsString('font-weight:300 900', (string) $browser->getResponse()->getContent());

        $facts = self::facts($crawler);
        self::assertSame(1700, $facts['seconds']);
        self::assertSame('500 pieces', $facts['piecesLine']);
        self::assertIsArray($facts['facts']);
        self::assertSame('Personal best', $facts['facts']['best'] ?? null);
        self::assertArrayNotHasKey('first', $facts['facts'], 'his third time');
        self::assertSame('8:20 faster', $facts['historyTitle']);
        self::assertSame('than my first try, 3 solves in', $facts['historyLine']);
        self::assertIsArray($facts['history']);
        self::assertCount(3, $facts['history']);

        // Several photos at once from the library, one from the camera
        self::assertCount(1, $crawler->filter('[data-result-picture-target="file"][multiple]'));
        self::assertCount(0, $crawler->filter('[data-result-picture-target="camera"][multiple]'));

        // His own photo: from this site, or the browser would not let the canvas out again
        $photos = json_decode((string) $crawler->filter('.rpe')->attr('data-result-picture-photos-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($photos);
        self::assertCount(1, $photos);
        self::assertIsString($photos[0]);
        self::assertStringStartsWith('/en/result/' . self::JOHNS_BEST . '/picture/source/', $photos[0]);
        self::assertSame('true', $crawler->filter('.rpe')->attr('data-result-picture-can-keep-value'));

        $browser->request('GET', $photos[0]);
        self::assertResponseIsSuccessful();
        self::assertSame('image/jpeg', $browser->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('private', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame(self::picture(40, 30), $browser->getResponse()->getContent());

        // The box is not in the storage: the editor hears it at once and goes on without it
        $browser->request('GET', (string) $crawler->filter('.rpe')->attr('data-result-picture-box-value'));
        self::assertResponseStatusCodeSame(503);

        // Only the result's own pictures, never a path of the caller's choice
        $browser->request('GET', '/en/result/' . self::JOHNS_BEST . '/picture/source/0123456789abcdef');
        self::assertResponseStatusCodeSame(404);

        // Nobody else: not its address, not its photo
        foreach ([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN] as $stranger) {
            TestingLogin::asPlayer($browser, $stranger);

            foreach (['/en/result/' . self::JOHNS_BEST . '/picture', $photos[0]] as $address) {
                $browser->request('GET', $address);
                self::assertResponseStatusCodeSame(404);
            }
        }
    }

    /**
     * The picture leaves the site: an event nobody else may see yet is not on it
     */
    public function testTheCompetitionAndItsRoundAreNamedWhileEverybodyMaySeeThem(): void
    {
        [$browser, $connection] = self::browserWithBoxes();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $address = '/en/result/' . PuzzleSolvingTimeFixture::TIME_19 . '/picture';
        $factsNow = static function () use ($browser, $address): array {
            $facts = self::facts($browser->request('GET', $address))['facts'];
            self::assertIsArray($facts);

            return array_intersect_key($facts, ['event' => true, 'round' => true]);
        };
        $competition = ['id' => CompetitionFixture::COMPETITION_WJPC_2024];
        $name = $connection->fetchOne('SELECT name FROM competition WHERE id = :id', $competition);

        self::assertSame(['event' => $name, 'round' => 'Final Round'], $factsNow());

        $connection->executeStatement('UPDATE puzzle_solving_time SET competition_round_id = NULL WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_19]);
        self::assertSame(['event' => $name], $factsNow());

        $connection->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', $competition);
        self::assertSame([], $factsNow());
    }

    public function testTheFrontPageCallsOnlyAFinishedPuzzleSolved(): void
    {
        [$browser, $connection] = self::browserWithBoxes();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $address = '/en/result/' . self::JOHNS_BEST . '/picture';
        $facts = self::facts($browser->request('GET', $address));
        self::assertIsString($facts['puzzle']);
        self::assertSame(['name' => 'The Puzzle News', 'headline' => $facts['puzzle'] . ': solved!'], $facts['news']);

        $connection->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = NULL, pieces_placed = 12 WHERE id = :id', ['id' => self::JOHNS_BEST]);
        self::assertSame(['name' => 'The Puzzle News', 'headline' => $facts['puzzle']], self::facts($browser->request('GET', $address))['news']);
    }

    public function testAGuestGetsNothing(): void
    {
        $browser = self::createClient();

        foreach (['', '/source/0123456789abcdef'] as $path) {
            $browser->request('GET', '/en/result/' . self::JOHNS_BEST . '/picture' . $path);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testAPuzzleWithoutAPictureOrWithASecretOneKeepsTheShareSheet(): void
    {
        [$browser, $connection] = self::browserWithBoxes();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'mine.jpg' WHERE id = :id", ['id' => self::JOHNS_BEST]);
        $connection->executeStatement("UPDATE puzzle SET hide_image_until = '2036-01-01'");
        $browser->request('GET', '/en/result/' . self::JOHNS_BEST . '/picture');
        self::assertResponseRedirects('/en/result/' . self::JOHNS_BEST . '/share', 303);
        $connection->executeStatement('UPDATE puzzle SET hide_image_until = NULL');

        $connection->executeStatement('UPDATE puzzle SET image = NULL WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id)', ['id' => self::JOHNS_BEST]);
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = NULL WHERE id = :id', ['id' => self::JOHNS_BEST]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/time-added/' . self::JOHNS_BEST);
        self::assertCount(0, $crawler->filter('[data-testid="result-picture-open"]'));
        self::assertCount(1, $crawler->filter('[data-testid="result-share-entry"] [data-testid="result-share-open"]'));

        $browser->request('GET', '/en/result/' . self::JOHNS_BEST . '/picture');
        self::assertResponseRedirects('/en/result/' . self::JOHNS_BEST . '/share', 303);
    }

    /**
     * The result detail's rule: a partner is named to the world only where they let it. Here Jane keeps a private
     * profile - the picture says how many they were, and her name is nowhere on the page
     */
    public function testAPartnerWithAPrivateProfileIsNotNamedOnThePicture(): void
    {
        [$browser, $connection] = self::browserWithBoxes();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $names = $connection->fetchFirstColumn("SELECT p.name FROM puzzle_solving_time t, json_array_elements(t.team->'puzzlers') member JOIN player p ON p.id = (member->>'player_id')::uuid WHERE t.id = :id AND p.id != t.player_id", ['id' => self::PAIR]);
        self::assertNotSame([], $names);
        self::assertIsString($names[0]);

        $connection->executeStatement('UPDATE player SET is_private = false');
        $facts = self::facts($browser->request('GET', '/en/result/' . self::PAIR . '/picture'));
        self::assertIsArray($facts['facts']);
        self::assertIsString($facts['facts']['team'] ?? null);
        self::assertStringContainsString($names[0], $facts['facts']['team']);

        $connection->executeStatement('UPDATE player SET is_private = true WHERE name = :name', ['name' => $names[0]]);
        $facts = self::facts($browser->request('GET', '/en/result/' . self::PAIR . '/picture'));
        self::assertIsArray($facts['facts']);
        self::assertSame('Team of 2', $facts['facts']['team'] ?? null);
        self::assertStringNotContainsString($names[0], (string) json_encode($facts));
        self::assertFalse($facts['private']);

        // The other way round: whoever saved the result is the private one, the teammate makes the picture
        $connection->executeStatement('UPDATE player SET is_private = (id = :tracker)', ['tracker' => PlayerFixture::PLAYER_REGULAR]);
        $tracker = $connection->fetchOne('SELECT name FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $teammate = $connection->fetchOne('SELECT id FROM player WHERE name = :name', ['name' => $names[0]]);
        self::assertIsString($tracker);
        self::assertIsString($teammate);
        TestingLogin::asPlayer($browser, $teammate);
        $crawler = $browser->request('GET', '/en/result/' . self::PAIR . '/picture');
        self::assertResponseIsSuccessful();
        $facts = self::facts($crawler);
        self::assertIsArray($facts['facts']);
        self::assertSame('Team of 2', $facts['facts']['team'] ?? null);
        self::assertStringNotContainsString($tracker, $crawler->filter('.rpe')->outerHtml());

        // A private player's own name is theirs to switch on
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $facts = self::facts($browser->request('GET', '/en/result/' . self::PAIR . '/picture'));
        self::assertTrue($facts['private']);
        self::assertIsArray($facts['facts']);
        self::assertSame('Team of 2', $facts['facts']['team'] ?? null);
    }

    /**
     * Beside the button, from every tab: how many photos the player is about to add and who will see them
     */
    public function testThePlayerIsToldWhoWillSeeTheAddedPhotos(): void
    {
        [$browser, $connection] = self::browserWithBoxes();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $told = static function (string $timeId) use ($browser): array {
            $crawler = $browser->request('GET', '/en/result/' . $timeId . '/picture');
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('.rpe-actions button[data-testid="result-picture-joins"][hidden] > span'));
            $texts = json_decode((string) $crawler->filter('.rpe')->attr('data-result-picture-texts-value'), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($texts);
            self::assertIsArray($texts['photo']);
            self::assertIsArray($texts['photo']['joins']);
            self::assertIsArray($texts['photo']['keptMany']);
            self::assertSame('3 photos added to your result', $texts['photo']['keptMany'][2] ?? null);
            self::assertSame([5, 5], [count($texts['photo']['joins']), count($texts['photo']['keptMany'])], 'one sentence for each number a result holds');

            return [$texts['photo']['joins'][0] ?? null, $texts['photo']['joins'][4] ?? null];
        };

        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) SELECT id, false, ' . TestClock::SQL_NOW . ' FROM puzzle_solving_time ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = excluded.photos_public');
        self::assertSame(['Adds 1 photo to your result. Only you see it.', 'Adds 5 photos to your result. Only you see them.'], $told(self::JOHNS_BEST));
        self::assertSame(['Adds 1 photo to your result. Only you and your teammates see it.', 'Adds 5 photos to your result. Only you and your teammates see them.'], $told(self::PAIR));

        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) SELECT id, true, ' . TestClock::SQL_NOW . ' FROM puzzle_solving_time ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = excluded.photos_public');
        self::assertSame(['Adds 1 photo to your result. Others see it too.', 'Adds 5 photos to your result. Others see them too.'], $told(self::PAIR));
    }

    /**
     * The place everybody sees: an imported event result counts like any other
     */
    public function testThePlaceIsThePublicOne(): void
    {
        [$browser, $connection] = self::browserWithBoxes();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $rank = static function () use ($browser): mixed {
            $facts = self::facts($browser->request('GET', '/en/result/' . self::JOHNS_BEST . '/picture'))['facts'];
            self::assertIsArray($facts);

            return $facts['rank'] ?? null;
        };
        $connection->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id != :john AND puzzle_id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id)', ['john' => PlayerFixture::PLAYER_REGULAR, 'id' => self::JOHNS_BEST]);
        self::assertSame('First ever time', $rank());

        $connection->executeStatement(
            "INSERT INTO puzzle_solving_time SELECT (jsonb_populate_record(t, jsonb_build_object('id', gen_uuid_v7()::text, 'player_id', null, 'created_via', 'event_import', 'seconds_to_solve', 1000))).* FROM puzzle_solving_time t WHERE id = :id",
            ['id' => self::JOHNS_BEST],
        );
        self::assertSame('#2 of 2', $rank());
    }

    /**
     * Free players see that it exists - never what it says, not even in the page's source. An app that cannot sell a
     * membership does not speak of it
     */
    public function testThePredictionIsForMembersAndOthersSeeItsLock(): void
    {
        [$browser, $connection] = self::browserWithBoxes();
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $time = $entityManager->find(PuzzleSolvingTime::class, PuzzleSolvingTimeFixture::TIME_42);
        self::assertNotNull($time);
        $prediction = new TimePredictionResult(7100, 6800, 7400, 1.0, range80LowSeconds: 6400, range80HighSeconds: 7900);
        $time->recordPrediction(SolvingTimePrediction::predicted($prediction, TimePredictionSource::Live, 3), new DateTimeImmutable('2026-10-01 12:00:00'));
        $entityManager->flush();
        $address = '/en/result/' . PuzzleSolvingTimeFixture::TIME_42 . '/picture';
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', $address);
        $facts = self::facts($crawler);
        self::assertIsArray($facts['facts']);
        self::assertIsString($facts['facts']['prediction'] ?? null);
        self::assertStringStartsWith('Predicted ', $facts['facts']['prediction']);
        $range = substr($facts['facts']['prediction'], strlen('Predicted '));
        self::assertCount(0, $crawler->filter('[data-testid="result-picture-locked"]'));

        $connection->executeStatement('DELETE FROM membership WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $crawler = $browser->request('GET', $address);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="result-picture-locked"]'));
        self::assertCount(1, $crawler->filter('#rpe-locked a[href="/en/membership"]'));
        self::assertStringNotContainsString($range, (string) $crawler->filter('.rpe')->outerHtml());

        $crawler = $browser->request('GET', $address, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']]);
        self::assertCount(0, $crawler->filter('[data-testid="result-picture-locked"]'));
        self::assertCount(0, $crawler->filter('.rpe a[href*="membership"]'));
        self::assertCount(0, $crawler->filter('.rpe .web-back'), 'the app has its own way out');
    }

    #[DataProvider('locales')]
    public function testEveryWordIsThereInThePlayersLanguage(string $locale, string $done, string $share): void
    {
        [$browser] = self::browserWithBoxes();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach ([self::JOHNS_BEST, self::PAIR, PuzzleSolvingTimeFixture::TIME_09] as $result) {
            $crawler = $browser->request('GET', '/' . $locale . '/result/' . $result . '/picture');
            self::assertResponseIsSuccessful();
            $editor = html_entity_decode($crawler->filter('.rpe')->outerHtml());
            self::assertDoesNotMatchRegularExpression('/(?:result_picture|share_card|result_page)\.[a-z_]+/', $editor, 'a missing text');
            self::assertDoesNotMatchRegularExpression('/%[a-z]+%|\|/', (string) json_encode(self::facts($crawler), JSON_UNESCAPED_UNICODE), 'an unfilled text');
            self::assertStringContainsString($share, $crawler->filter('[data-testid="result-picture-main"]')->text());
            $words = self::facts($crawler)['words'];
            self::assertIsArray($words);
            self::assertSame($done, $words['done'] ?? null);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function locales(): iterable
    {
        yield 'en' => ['en', 'Done!', 'Share'];
        yield 'cs' => ['cs', 'Hotovo!', 'Sdílet'];
        yield 'de' => ['de', 'Geschafft!', 'Teilen'];
        yield 'es' => ['es', '¡Hecho!', 'Compartir'];
        yield 'fr' => ['fr', "Terminé\u{00A0}!", 'Partager'];
        yield 'ja' => ['ja', '完成！', 'シェア'];
    }

    /**
     * Every puzzle has a picture on the site, none in the fixtures
     *
     * @return array{KernelBrowser, Connection}
     */
    private static function browserWithBoxes(): array
    {
        $browser = self::createClient();
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE puzzle SET image = 'tests/box.jpg'");

        return [$browser, $connection];
    }

    /**
     * @return array<mixed>
     */
    private static function facts(Crawler $crawler): array
    {
        $facts = json_decode((string) $crawler->filter('.rpe')->attr('data-result-picture-facts-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($facts);

        return $facts;
    }

    private static function picture(int $width, int $height): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\EventPhotos;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Rfc4122\FieldsInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\EventPhotoSeeding;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Official tab (docs/features/galleries.md §3.3, §4.2, §4.4, §6.2; E2): the team uploads (attach by token), arranges
 * and deletes; everybody else sees the photos credited to nobody, never one held for a reveal.
 *
 * WJPC 2024 has no maintainers: the admin is its team; PLAYER_REGULAR is nobody of it.
 */
final class OfficialEventPhotosControllerTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string EVENT = CompetitionFixture::COMPETITION_WJPC_2024;
    private const string PAGE = '/en/events/wjpc-2024/photos';
    private const string ATTACH = '/en/event-photos/' . self::EVENT . '/attach';
    private const string TEAM = PlayerFixture::PLAYER_ADMIN;
    private const string NOT_TEAM = PlayerFixture::PLAYER_REGULAR;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheTeamAttachesAnUploadByItsToken(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', self::PAGE . '?view=official');

        self::assertResponseIsSuccessful();
        $upload = $crawler->filter('[data-controller="event-photos-upload"]');
        self::assertCount(1, $upload);
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-rights"]'), 'Asked before the first upload');
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-file-input"]'));
        self::assertNotNull($crawler->filter('[data-testid="event-photos-file-input"]')->attr('multiple'));
        $token = (string) $upload->attr('data-event-photos-upload-token-value');

        $stashToken = EventPhotoSeeding::stashed(self::getContainer(), self::TEAM, ExifPhotos::jpeg(64, 48, null));

        // Without the rights: refused, the upload kept
        $this->attach($browser, $token, $stashToken, rights: false);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['error' => 'rights'], $this->json($browser));

        // A page token that is not this page's
        $this->attach($browser, 'nope', $stashToken);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['error' => 'expired'], $this->json($browser));

        $this->attach($browser, $token, $stashToken);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(1, $this->officialCount());
        self::assertNull(self::getContainer()->get(PhotoStash::class)->restore($stashToken, self::TEAM));

        // Sent again without the photo's id (a page of before): no second photo, a calm answer
        $this->attach($browser, $token, $stashToken);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['error' => 'gone'], $this->json($browser));
        self::assertSame(1, $this->officialCount());

        // The script sends the photo's own id: sent again after its answer got lost = "added" again, one photo
        $photoId = Uuid::uuid7()->toString();
        $stashToken = EventPhotoSeeding::stashed(self::getContainer(), self::TEAM, ExifPhotos::jpeg(64, 48, null));
        $this->attach($browser, $token, $stashToken, photoId: $photoId);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['photoId' => $photoId], $this->json($browser));
        $this->attach($browser, $token, $stashToken, photoId: $photoId);
        self::assertResponseStatusCodeSame(201);
        self::assertSame(['photoId' => $photoId], $this->json($browser));
        self::assertSame(2, $this->officialCount());

        // An id that is no UUIDv7: the server makes one
        $this->attach($browser, $token, EventPhotoSeeding::stashed(self::getContainer(), self::TEAM, ExifPhotos::jpeg(64, 48, null)), photoId: Uuid::uuid4()->toString());
        self::assertResponseStatusCodeSame(201);
        $made = $this->json($browser)['photoId'] ?? null;
        self::assertIsString($made);
        $fields = Uuid::fromString($made)->getFields();
        self::assertInstanceOf(FieldsInterface::class, $fields);
        self::assertSame(7, $fields->getVersion());
        self::assertSame(3, $this->officialCount());

        // The rights are asked once per player and event
        $crawler = $browser->request('GET', self::PAGE . '?view=official');
        self::assertCount(0, $crawler->filter('[data-testid="event-photos-rights"]'));
        self::assertSame('true', $crawler->filter('[data-controller="event-photos-upload"]')->attr('data-event-photos-upload-rights-confirmed-value'));
        self::assertCount(3, $crawler->filter('[data-testid="event-photos-official-item"]'));
    }

    /**
     * §10.3 E2 acceptance: a player off the team gets "not found" on attach, and their upload is let go
     */
    public function testANonTeamPlayerGetsNotFoundOnAttachAndTheirUploadIsLetGo(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::NOT_TEAM);
        $stashToken = EventPhotoSeeding::stashed(self::getContainer(), self::NOT_TEAM, ExifPhotos::jpeg(64, 48, null));

        $this->attach($browser, 'whatever', $stashToken);
        self::assertResponseStatusCodeSame(404);
        self::assertNull(self::getContainer()->get(PhotoStash::class)->restore($stashToken, self::NOT_TEAM));

        // Nor does a non-team player see the upload or the team's tools
        $crawler = $browser->request('GET', self::PAGE . '?view=official');
        self::assertCount(0, $crawler->filter('[data-testid="event-photos-upload"]'));
    }

    public function testWithTheFlagOffTheNewRoutesAreNotFound(): void
    {
        $this->overrideFeatureFlagEnv('EVENT_PHOTOS', false);
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::TEAM);
        $photo = EventPhotoSeeding::official($this->connection(), self::EVENT, self::TEAM, 1);

        $this->attach($browser, 'whatever', EventPhotoSeeding::stashed(self::getContainer(), self::TEAM, ExifPhotos::jpeg(64, 48, null)));
        self::assertResponseStatusCodeSame(404);
        $browser->request('POST', '/en/event-photos/photo/' . $photo . '/delete', ['_token' => 'whatever']);
        self::assertResponseStatusCodeSame(404);
        $browser->request('POST', '/en/event-photos/' . self::EVENT . '/order', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'whatever'], content: '{"order":[]}');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, $this->officialCount());
    }

    public function testWithoutBackgroundUploadsANoteStandsInPlaceOfTheUpload(): void
    {
        $this->overrideFeatureFlagEnv('DIRECT_PHOTO_UPLOADS', false);
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::TEAM);

        $crawler = $browser->request('GET', self::PAGE . '?view=official');

        self::assertCount(1, $crawler->filter('[data-testid="event-photos-upload-off"]'));
        self::assertCount(0, $crawler->filter('[data-controller="event-photos-upload"]'));
    }

    public function testEverybodySeesTheOfficialPhotosCreditedToNobodyInTheTeamsOrder(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $second = EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 2);
        $first = EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 1);

        // The bare page opens on Official now that it has photos
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-tab-official"].active'));
        $items = $crawler->filter('[data-testid="event-photos-official-grid"] [data-testid="event-photos-official-item"] a');
        self::assertCount(2, $items);
        self::assertStringContainsString(EventPhotoSeeding::pathOf($connection, $first), (string) $items->eq(0)->attr('href'));
        self::assertStringContainsString(EventPhotoSeeding::pathOf($connection, $second), (string) $items->eq(1)->attr('href'));

        $html = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::TEAM, $html, 'Official photos carry no player credit');
        self::assertStringNotContainsString('event-photos-delete', $html);
        self::assertStringNotContainsString('data-event-photos-order', $html);
        // The share card is the first Official photos'
        self::assertStringContainsString('/event-photos-card/' . self::EVENT . '-en-', (string) $crawler->filter('meta[property="og:image"]')->attr('content'));

        // Statements: the event, the summary, the tab's page - the Official count rides on the summary
        $this->startCountingQueries($browser);
        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame(3, $this->queryCount($browser), implode("\n\n", $this->executedSql($browser)));
    }

    /**
     * The guest page's og:image version is the card's current one (its facts: the first Official photos everybody sees,
     * both tabs counted) - on the bare page (Official) and on the Community tab while Official has photos
     */
    public function testTheGuestPagesCardIsTheCurrentCardOnEitherTab(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 1);
        EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 2);
        // A held one is on nobody's card
        EventPhotoSeeding::keepAPictureBack($connection, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_1000_03);
        EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 3, held: true);

        foreach ([self::PAGE, self::PAGE . '?view=community'] as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $card = (string) parse_url((string) $crawler->filter('meta[property="og:image"]')->attr('content'), PHP_URL_PATH);
            self::assertStringStartsWith('/event-photos-card/' . self::EVENT . '-en-', $card, $url);

            $browser->request('GET', $card);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('max-age=', (string) $browser->getResponse()->headers->get('Cache-Control'), "{$url}: the page's version is the current card");
            self::assertNotNull($browser->getResponse()->headers->get('ETag'));
        }
    }

    public function testTheTeamDeletesAndArrangesNobodyElseCan(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $a = EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 1);
        $b = EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 2);
        $c = EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 3);

        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', self::PAGE . '?view=official');
        $grid = $crawler->filter('[data-testid="event-photos-official-grid"]');
        self::assertSame('/en/event-photos/' . self::EVENT . '/order', $grid->attr('data-event-photos-order-url-value'));
        $token = (string) $grid->attr('data-event-photos-order-token-value');

        // Arrange: c, a, b
        $browser->request('POST', '/en/event-photos/' . self::EVENT . '/order', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], content: (string) json_encode(['order' => [$c, $a, $b]]));
        self::assertResponseStatusCodeSame(204);
        self::assertSame([$c, $a, $b], $this->order());

        $browser->request('POST', '/en/event-photos/' . self::EVENT . '/order', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'nope'], content: (string) json_encode(['order' => [$a, $b, $c]]));
        self::assertResponseStatusCodeSame(403);
        self::assertSame([$c, $a, $b], $this->order());

        // Delete a: back to the same address, replacing the page
        $form = $browser->request('GET', self::PAGE . '?view=official')->filter('form[action="/en/event-photos/photo/' . $a . '/delete"]');
        self::assertCount(1, $form);
        self::assertSame('replace', $form->attr('data-turbo-action'));
        self::assertNotNull($form->attr('data-turbo-confirm'));
        $browser->request('POST', (string) $form->attr('action'), ['_token' => (string) $form->filter('input[name="_token"]')->attr('value'), 'return' => self::PAGE . '?view=official']);
        self::assertResponseRedirects(self::PAGE . '?view=official', 303);
        self::assertSame([$c, $b], $this->order());

        // Nobody else
        TestingLogin::asPlayer($browser, self::NOT_TEAM);
        $browser->request('POST', '/en/event-photos/photo/' . $b . '/delete', ['_token' => 'nope']);
        self::assertResponseStatusCodeSame(404);
        $browser->request('POST', '/en/event-photos/' . self::EVENT . '/order', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], content: (string) json_encode(['order' => [$b, $c]]));
        self::assertResponseStatusCodeSame(404);
        self::assertSame([$c, $b], $this->order());
    }

    /**
     * §3.3 / D16 on the page: a held photo is the team's alone - marked, with the line naming the round and the way to let
     * it out; a guest, a stranger and a participant see no tab, no count and no trace of it; after the reveal, everybody
     */
    public function testAHeldPhotoIsTheTeamsAloneUntilTheReveal(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $roundPuzzle = EventPhotoSeeding::keepAPictureBack($connection, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_1000_03);
        $held = EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 1, held: true);
        $path = EventPhotoSeeding::pathOf($connection, $held);

        // PLAYER_REGULAR is going to WJPC 2024 - a participant sees no more than a guest
        foreach ([null, self::NOT_TEAM, PlayerFixture::PLAYER_WITH_FAVORITES] as $viewer) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ([self::PAGE, self::PAGE . '?view=official'] as $url) {
                $crawler = $browser->request('GET', $url);
                self::assertResponseIsSuccessful();
                $html = (string) $browser->getResponse()->getContent();
                self::assertStringNotContainsString($path, $html, ($viewer ?? 'guest') . ' ' . $url);
                self::assertCount(0, $crawler->filter('[data-testid="event-photos-tab-official"]'), 'No Official tab: it has nothing for them');
                self::assertStringNotContainsString('event-photos-held', $html);
            }
        }

        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', self::PAGE . '?view=official');
        self::assertStringContainsString($path, (string) $browser->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('[data-held-for-reveal] [data-testid="event-photos-held-badge"]'));
        self::assertStringContainsString('Shown to everybody once every puzzle is revealed', $crawler->filter('[data-testid="event-photos-held-badge"]')->text());
        $line = $crawler->filter('[data-testid="event-photos-held-line"]');
        self::assertCount(1, $line);
        self::assertStringContainsString('1 photo waits until the puzzles of', $line->text());
        self::assertSame('/en/manage-round-puzzles/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $line->filter('[data-testid="event-photos-held-reveal"]')->attr('href'));

        EventPhotoSeeding::reveal($connection, $roundPuzzle);
        $browser->getCookieJar()->clear();
        $crawler = $browser->request('GET', self::PAGE);
        self::assertStringContainsString($path, (string) $browser->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-tab-official"].active'));
    }

    /**
     * An unboxed round holds a photo until its results are first published: the team's line points at the round's results
     * desk (Publish the results), not at its puzzles; a guest sees nothing of it until the publish
     */
    public function testAnUnboxedRoundsHeldPhotoWaitsForItsFirstPublish(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 1);
        EventPhotoSeeding::keepAPictureBack($connection, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_1000_03, 'unboxed');
        $held = EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 2, held: true);
        $path = EventPhotoSeeding::pathOf($connection, $held);

        $crawler = $browser->request('GET', self::PAGE . '?view=official');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($path, (string) $browser->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-official-item"]'));

        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', self::PAGE . '?view=official');
        self::assertCount(1, $crawler->filter('[data-held-for-reveal] [data-testid="event-photos-held-badge"]'));
        $line = $crawler->filter('[data-testid="event-photos-held-line"]');
        self::assertCount(1, $line);
        self::assertSame('/en/manage-round-results/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $line->filter('[data-testid="event-photos-held-publish"]')->attr('href'));
        self::assertCount(0, $line->filter('[data-testid="event-photos-held-reveal"]'));

        EventPhotoSeeding::publishResults($connection, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        $browser->getCookieJar()->clear();
        $crawler = $browser->request('GET', self::PAGE . '?view=official');
        self::assertStringContainsString($path, (string) $browser->getResponse()->getContent());
        self::assertCount(2, $crawler->filter('[data-testid="event-photos-official-item"]'));
    }

    /**
     * The team previews a draft's Official tab and may upload to it (its photos show once the event is public)
     */
    public function testTheTeamUploadsToADraftWhichStaysHidden(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $connection->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => self::EVENT]);
        $photo = EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 1);

        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', self::PAGE . '?view=official');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-official-item"]'));
        self::assertCount(1, $crawler->filter('[data-testid="event-photos-upload"]'));

        $browser->getCookieJar()->clear();
        $browser->request('GET', self::PAGE . '?view=official');
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString(EventPhotoSeeding::pathOf($connection, $photo), (string) $browser->getResponse()->getContent());
    }

    private function attach(KernelBrowser $browser, string $pageToken, string $stashToken, bool $rights = true, null|string $photoId = null): void
    {
        $fields = ['photo_token' => $stashToken, 'rights' => $rights ? '1' : '0'];

        if ($photoId !== null) {
            $fields['photo_id'] = $photoId;
        }

        $browser->request('POST', self::ATTACH, $fields, server: ['HTTP_X_CSRF_TOKEN' => $pageToken, 'HTTP_ACCEPT' => 'application/json']);
    }

    /**
     * @return array<mixed>
     */
    private function json(KernelBrowser $browser): array
    {
        $decoded = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return list<string>
     */
    private function order(): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection()->fetchFirstColumn('SELECT id FROM event_photo WHERE competition_id = :event ORDER BY sort', ['event' => self::EVENT]);

        return $ids;
    }

    private function officialCount(): int
    {
        $count = $this->connection()->fetchOne("SELECT COUNT(*) FROM event_photo WHERE competition_id = :event AND kind = 'official'", ['event' => self::EVENT]);
        self::assertIsInt($count);

        return $count;
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

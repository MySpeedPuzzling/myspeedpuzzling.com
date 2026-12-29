<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultPhotos;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\SetResultPhotosPublic;
use SpeedPuzzling\Web\Query\GetGalleryEligibleResults;
use SpeedPuzzling\Web\Query\GetGalleryManageItems;
use SpeedPuzzling\Web\Query\GetGalleryPickerResults;
use SpeedPuzzling\Web\Query\GetPlayerGalleries;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetPuzzleResultDetail;
use SpeedPuzzling\Web\Query\GetResultPhotoCounts;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Results\GalleryView;
use SpeedPuzzling\Web\Results\SharedResultPhoto;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultCardPhoto;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ResultStoryCard;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\GalleryItemState;
use SpeedPuzzling\Web\Value\GalleryResolvedBy;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A finished puzzle of an online round without the box picture (docs/features/result-photos.md §4): its photo shows the
 * picture the others still have to do without, so until the round is over for everybody - the extra time too - nobody
 * but the result's own people sees it, wherever photos are shown.
 *
 * Seeded: John's pair with Michael, a result of the running round, two photos shown to others, in an album of John's.
 */
final class UnboxedRoundPhotosTest extends WebTestCase
{
    use HomeFeedSeeding;

    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string MATE = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string STRANGER = PlayerFixture::PLAYER_ADMIN;
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_02;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string ALBUM = '018d000a-0000-0000-0000-0000000000a1';
    private const string COVER = 'players/p/round-cover.jpg';

    // Where a result's own people see its photos whatever its switch says
    private const array OWN_PEOPLE_TOO = ['profile list', 'result detail', 'leaderboard camera'];

    private string $timeId;

    protected function setUp(): void
    {
        parent::setUp();

        self::createClient()->disableReboot();
        $this->timeId = self::insertFeedTime(self::getContainer(), self::JOHN, self::PUZZLE, 1500, 10, [self::JOHN, self::MATE]);
        $database = $this->connection();
        $database->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path, competition_round_id = :round WHERE id = :id', ['path' => self::COVER, 'round' => self::ROUND, 'id' => $this->timeId]);
        $database->executeStatement(
            "INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (:photo, :id, 'players/p/round-second.jpg', 2, NULL, " . TestClock::SQL_NOW . ')',
            ['photo' => Uuid::uuid7()->toString(), 'id' => $this->timeId],
        );
        $this->showToOthers(true);
        $database->executeStatement(
            "INSERT INTO gallery (id, owner_id, source, title, description, visibility, share_token, link_shared_while_private, created_at, updated_at) VALUES (:id, :owner, 'album', 'Album', NULL, 'profile', :token, false, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => self::ALBUM, 'owner' => self::JOHN, 'token' => OnlineToken::generate()],
        );
        $database->executeStatement(
            'INSERT INTO gallery_item (id, gallery_id, puzzle_solving_time_id, sort, added_at) VALUES (:id, :gallery, :time, 1, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'gallery' => self::ALBUM, 'time' => $this->timeId],
        );
        $this->clock(startedAgo: 1800);
    }

    public function testWhileTheRoundRunsOnlyItsOwnPeopleSeeThePhotos(): void
    {
        foreach ([null, self::STRANGER] as $viewer) {
            self::assertSame([], $this->placesShowingIt($viewer), $viewer === null ? 'a guest' : 'a signed-in stranger');
        }

        foreach ([self::JOHN, self::MATE] as $viewer) {
            self::assertSame(self::OWN_PEOPLE_TOO, $this->placesShowingIt($viewer), $viewer === self::JOHN ? 'who added it' : 'the other of the pair');
        }
    }

    public function testOnceTheRoundIsOverEverybodySeesThem(): void
    {
        $everywhere = $this->everywhere();

        $this->clock(startedAgo: 3600);
        self::assertSame($everywhere, $this->placesShowingIt(null), 'The time ran out');
        self::assertSame($everywhere, $this->placesShowingIt(self::STRANGER));

        $this->clock(startedAgo: 3600, extra: 15);
        self::assertSame([], $this->placesShowingIt(null), 'The extra time runs');
        $this->clock(startedAgo: 4500, extra: 15);
        self::assertSame($everywhere, $this->placesShowingIt(null), 'The extra time ran out');

        // The organiser lengthens the round while it runs: read from the clock as it is now, nothing stored
        $this->clock(startedAgo: 3600, limit: 90);
        self::assertSame([], $this->placesShowingIt(null), 'Lengthened');
        $this->clock(startedAgo: 5400, limit: 90);
        self::assertSame($everywhere, $this->placesShowingIt(null));

        $this->clock(startedAgo: 1800, status: 'stopped');
        self::assertSame($everywhere, $this->placesShowingIt(null), 'Ended by the organiser');
    }

    public function testARoundWithTheBoxPictureChangesNothing(): void
    {
        $this->connection()->executeStatement('UPDATE competition_round SET unboxed = false WHERE id = :id', ['id' => self::ROUND]);

        self::assertSame($this->everywhere(), $this->placesShowingIt(null));
        self::assertSame($this->everywhere(), $this->placesShowingIt(self::STRANGER));
    }

    public function testShowToOthersSwitchedOnDuringTheRoundWaitsForItsEnd(): void
    {
        $this->showToOthers(false);
        self::assertSame([], $this->placesShowingIt(self::STRANGER));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SetResultPhotosPublic($this->timeId, self::JOHN, true));
        self::assertSame([], $this->placesShowingIt(self::STRANGER), 'Switched on, the round still runs');

        $this->clock(startedAgo: 3600);
        self::assertSame($this->everywhere(), $this->placesShowingIt(self::STRANGER), 'Nothing more to do once it is over');
    }

    public function testTheOwnersAlbumSaysItWaitsAndTheirPickerDoesNotCallItShown(): void
    {
        self::assertSame(GalleryItemState::HiddenPuzzle, $this->albumItemState(), 'Never "a player keeps their profile private"');
        self::assertFalse($this->pickerSaysShown());

        $this->clock(startedAgo: 3600);
        self::assertSame(GalleryItemState::Shown, $this->albumItemState());
        self::assertTrue($this->pickerSaysShown());
    }

    /**
     * The cards a player asks for to share their own result themselves carry their photo as always: the square one behind
     * the editors' key, the story one behind the signature only whoever added the result is given
     */
    public function testTheOwnPeoplesShareCardsKeepTheirPhoto(): void
    {
        $time = self::getContainer()->get(GetPlayerSolvedPuzzles::class)->byTimeId($this->timeId);

        self::assertSame(self::COVER, self::getContainer()->get(ResultCardPhoto::class)->pathFor($time, forEditor: true));
        self::assertSame(self::COVER, self::getContainer()->get(ResultStoryCard::class)->facts($this->timeId, 'en')?->photoPath);
    }

    public function testTheHomeFeedShowsThePostWithoutThePhotoUntilTheEnd(): void
    {
        self::backfillHomeFeed(self::getContainer());
        $browser = self::getClient();
        assert($browser instanceof KernelBrowser);
        $feed = function (null|string $viewer) use ($browser): string {
            $browser->getCookieJar()->clear();

            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $browser->request('GET', '/en/hub/feed?chip=all');
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString($this->timeId, $content, 'The result itself stays in the feed');

            return $content;
        };

        self::assertStringNotContainsString('players/p/round-', $feed(null));
        self::assertStringNotContainsString('players/p/round-', $feed(self::STRANGER));
        $browser->request('GET', '/en/hub/feed?chip=photos');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('players/p/round-', (string) $browser->getResponse()->getContent(), 'Nor under the chip Photos');
        self::assertStringContainsString('players/p/round-', $feed(self::JOHN));
        self::assertStringContainsString('players/p/round-', $feed(self::MATE));

        $this->clock(startedAgo: 3600);
        self::assertStringContainsString('players/p/round-', $feed(null));
        self::assertStringContainsString('players/p/round-', $feed(self::STRANGER));
    }

    /**
     * @return list<string>
     */
    private function everywhere(): array
    {
        return [...self::OWN_PEOPLE_TOO, 'photos of the puzzle', 'photos of the player', 'photo row of the profile', 'album', 'album card', 'albums on the profile', 'new album\'s count', 'share card'];
    }

    /**
     * Every place that shows the photos of somebody's result, asked as this viewer
     *
     * @return list<string> those showing this result's
     */
    private function placesShowingIt(null|string $viewer): array
    {
        $container = self::getContainer();
        $viewer === null ? TestingViewer::signOut($container) : TestingViewer::signIn($container, $viewer);
        $container->get(ResultPhotosVisibility::class)->reset();

        $solved = $container->get(GetPlayerSolvedPuzzles::class);
        $photos = $container->get(GetSharedResultPhotos::class);
        $album = $this->album($viewer);
        $listed = array_values(array_filter($solved->duoByPlayerId(self::JOHN), fn ($result): bool => $result->timeId === $this->timeId));
        self::assertCount(1, $listed, 'The result itself is on the profile');
        $detail = $container->get(GetPuzzleResultDetail::class)->byTimeId($this->timeId, $viewer)->focusAttempt();
        self::assertNotNull($detail);

        $places = [
            'profile list' => $listed[0]->finishedPuzzlePhoto !== null || $listed[0]->extraPhotos !== [],
            'result detail' => $detail->finishedPuzzlePhoto !== null || $detail->extraPhotos !== [],
            'leaderboard camera' => $container->get(GetResultPhotoCounts::class)->visibleTo([$this->timeId]) !== [],
            'photos of the puzzle' => self::among($photos->ofPuzzle(self::PUZZLE, 50)),
            'photos of the player' => self::among($photos->ofPlayer(self::JOHN, 50)),
            'photo row of the profile' => self::among($photos->stripOfPlayer(self::JOHN, 12)->photos),
            'album' => self::among($photos->ofGallery($album, GalleryResolvedBy::Token, 50)),
            'album card' => $photos->cardFactsOfGallery($album)->photoPaths !== [],
            'albums on the profile' => array_sum(array_map(static fn ($gallery): int => $gallery->photos, $container->get(GetPlayerGalleries::class)->onProfile(self::JOHN))) > 0,
            'new album\'s count' => $container->get(GetGalleryEligibleResults::class)->countsForNewGallery(self::JOHN, [$this->timeId])[1] > 0,
            'share card' => $container->get(ResultCardPhoto::class)->pathFor($solved->byTimeId($this->timeId), forEditor: false) === self::COVER,
        ];

        return array_keys(array_filter($places));
    }

    /**
     * @param list<SharedResultPhoto> $photos
     */
    private static function among(array $photos): bool
    {
        return array_any($photos, static fn (SharedResultPhoto $photo): bool => str_contains($photo->path, 'round-'));
    }

    private function albumItemState(): GalleryItemState
    {
        $items = self::getContainer()->get(GetGalleryManageItems::class)->of(self::ALBUM, self::JOHN);
        self::assertCount(1, $items);

        return $items[0]->state;
    }

    private function pickerSaysShown(): bool
    {
        [$results] = self::getContainer()->get(GetGalleryPickerResults::class)->ofOwner(self::JOHN, null, 50, 0);

        foreach ($results as $result) {
            if ($result->resultId === $this->timeId) {
                return $result->shownToOthers;
            }
        }

        self::fail('The result is not in the picker.');
    }

    private function clock(int $startedAgo, int $limit = 60, null|int $extra = null, string $status = 'running'): void
    {
        $database = $this->connection();
        $database->executeStatement(
            'UPDATE competition_round SET unboxed = true, stopwatch_status = :status, stopwatch_started_at = :started, stopwatch_stopped_at = :stopped, minutes_limit = :limit WHERE id = :id',
            [
                'status' => $status,
                'started' => TestClock::now()->modify("-{$startedAgo} seconds")->format('Y-m-d H:i:s'),
                'stopped' => $status === 'stopped' ? TestClock::sqlParameter() : null,
                'limit' => $limit,
                'id' => self::ROUND,
            ],
        );
        $database->executeStatement('UPDATE online_round SET extra_minutes = :extra WHERE round_id = :id', ['extra' => $extra, 'id' => self::ROUND]);
    }

    private function showToOthers(bool $shown): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, :public, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = EXCLUDED.photos_public',
            ['id' => $this->timeId, 'public' => $shown ? 'true' : 'false'],
        );
    }

    private function album(null|string $viewerId): GalleryView
    {
        return new GalleryView(
            galleryId: self::ALBUM,
            source: GallerySource::Album,
            visibility: GalleryVisibility::Profile,
            title: 'Album',
            description: null,
            shareToken: OnlineToken::generate(),
            linkStoppedAt: null,
            coverSolvingTimeId: null,
            linkSharedWhilePrivate: false,
            hiddenByModerators: false,
            updatedAt: TestClock::now(),
            ownerId: self::JOHN,
            ownerName: null,
            ownerCode: 'owner',
            ownerAvatar: null,
            ownerIsPrivate: false,
            viewerId: $viewerId,
            blockedEitherWay: false,
            viewerOnAllowList: false,
            viewerChosen: false,
        );
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

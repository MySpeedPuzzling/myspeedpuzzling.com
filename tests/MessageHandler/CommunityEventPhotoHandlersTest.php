<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\EventCommunityUploadsClosed;
use SpeedPuzzling\Web\Exceptions\EventPhotoLimitReached;
use SpeedPuzzling\Web\Exceptions\EventPhotoNotFound;
use SpeedPuzzling\Web\Exceptions\EventPhotoRightsNotConfirmed;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Exceptions\ReportedContentNotFound;
use SpeedPuzzling\Web\Message\AddEventPhoto;
use SpeedPuzzling\Web\Message\DeleteEventPhoto;
use SpeedPuzzling\Web\Message\DeleteEventPhotoFiles;
use SpeedPuzzling\Web\Message\HideEventPhoto;
use SpeedPuzzling\Web\Message\RemoveEventPhotoByModerators;
use SpeedPuzzling\Web\Message\ReportContent;
use SpeedPuzzling\Web\Message\ResolveContentReport;
use SpeedPuzzling\Web\Message\ShowEventPhotoAgain;
use SpeedPuzzling\Web\MessageHandler\AddEventPhotoHandler;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventPhotos;
use SpeedPuzzling\Web\Results\CommunityEventPhoto;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosFeature;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\EventPhotoSeeding;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\ImagesWithMetadata;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\EventPhotoKind;
use SpeedPuzzling\Web\Value\EventPhotoLimits;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Community event photos (docs/features/galleries.md §3.3, §4.2-§4.8, E3): any signed-in player's upload to a publicly
 * visible event, always open (Q 3); the hold before a reveal (D16) - the uploader sees theirs with no mark, the team
 * marked, nobody else; blocks both ways; masking; the team's hide; the uploader's delete with the evidence kept while a
 * report waits; the moderators' removal; reports; the organisers' one notification per event (Q 9).
 *
 * WJPC 2024: public, its team = the admin (no maintainers). Results Cup: its organiser is PLAYER_WITH_STRIPE.
 */
final class CommunityEventPhotoHandlersTest extends KernelTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_WJPC_2024;
    private const string TEAM = PlayerFixture::PLAYER_ADMIN;
    private const string UPLOADER = PlayerFixture::PLAYER_REGULAR;
    private const string STRANGER = PlayerFixture::PLAYER_WITH_FAVORITES;

    public function testAPlayerAddsAPhotoStoredAsAPlainJpegWithNoPlayerIdInItsPath(): void
    {
        self::bootKernel();
        $token = EventPhotoSeeding::stashed(self::getContainer(), self::UPLOADER, ImagesWithMetadata::jpeg(640, 480));
        $photoId = Uuid::uuid7()->toString();

        $this->dispatch(new AddEventPhoto($photoId, self::EVENT, self::UPLOADER, EventPhotoKind::Community, $token, rightsConfirmed: true));

        /** @var array{kind: string, community_uploader_id: string, official_uploader_id: null|string, path: string, sort: null|int, held_for_reveal: bool} $row */
        $row = $this->connection()->fetchAssociative('SELECT kind, community_uploader_id, official_uploader_id, path, sort, held_for_reveal FROM event_photo WHERE id = :id', ['id' => $photoId]);
        self::assertSame(['community', self::UPLOADER, null, null, false], [$row['kind'], $row['community_uploader_id'], $row['official_uploader_id'], $row['sort'], $row['held_for_reveal']]);
        self::assertStringStartsWith('competitions/' . self::EVENT . '/community/', $row['path']);
        self::assertStringNotContainsString(self::UPLOADER, $row['path'], 'No player id in a path - a masked uploader is never named by an image URL');
        self::assertTrue(EventPhotoLimits::isEventPhotoPath($row['path']));

        $stored = $this->filesystem()->read($row['path']);
        self::assertStringStartsWith("\xFF\xD8\xFF", $stored);
        self::assertStringNotContainsString('Exif', $stored);
        self::assertNull(self::getContainer()->get(PhotoStash::class)->restore($token, self::UPLOADER), 'The upload is let go at once');

        // Sent again (a lost answer's Retry): the same photo, never a second
        $this->dispatch(new AddEventPhoto($photoId, self::EVENT, self::UPLOADER, EventPhotoKind::Community, EventPhotoSeeding::stashed(self::getContainer(), self::UPLOADER, ExifPhotos::jpeg(64, 48, null)), rightsConfirmed: true));
        self::assertSame(1, $this->rows(self::EVENT));
    }

    public function testCommunityUploadsNeedAPublicEventTheRightsAndStayUnderTheCap(): void
    {
        self::bootKernel();
        $connection = $this->connection();

        // A draft / unapproved event takes none
        $this->assertRefused($this->add(CompetitionFixture::COMPETITION_UNAPPROVED, self::UPLOADER), EventCommunityUploadsClosed::class);
        self::assertSame(0, $this->rows(CompetitionFixture::COMPETITION_UNAPPROVED));

        $this->assertRefused($this->add(self::EVENT, self::UPLOADER, rights: false), EventPhotoRightsNotConfirmed::class);

        // 50 per player and event - every row counts
        foreach (range(1, EventPhotoLimits::COMMUNITY_PER_PLAYER_PER_EVENT) as $index) {
            EventPhotoSeeding::community($connection, self::EVENT, self::UPLOADER, secondsAgo: $index);
        }

        $this->assertRefused($this->add(self::EVENT, self::UPLOADER), EventPhotoLimitReached::class);
        // Another player still can
        $this->dispatch($this->add(self::EVENT, self::STRANGER));
        self::assertSame(EventPhotoLimits::COMMUNITY_PER_PLAYER_PER_EVENT + 1, $this->rows(self::EVENT));
    }

    public function testTheKillSwitchRefusesEveryCommunityUpload(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $token = EventPhotoSeeding::stashed($container, self::UPLOADER, ExifPhotos::jpeg(64, 48, null));
        $handler = new AddEventPhotoHandler(
            $container->get(\SpeedPuzzling\Web\Repository\CompetitionRepository::class),
            $container->get(\SpeedPuzzling\Web\Repository\PlayerRepository::class),
            $container->get(\SpeedPuzzling\Web\Repository\EventPhotoRepository::class),
            $container->get(\SpeedPuzzling\Web\Services\EventPhotos\EventPhotosManagement::class),
            new EventPhotosFeature(enabled: true, communityUploadsEnabled: false),
            $container->get(PhotoStash::class),
            $container->get(\Symfony\Component\Validator\Validator\ValidatorInterface::class),
            $container->get(\SpeedPuzzling\Web\Services\ImageOptimizer::class),
            $container->get(\SpeedPuzzling\Web\Services\UploadedImageSummariser::class),
            $container->get(Filesystem::class),
            $container->get(MessageBusInterface::class),
            $container->get(\Psr\Clock\ClockInterface::class),
            $container->get(\Psr\Log\LoggerInterface::class),
        );

        try {
            $handler(new AddEventPhoto(Uuid::uuid7()->toString(), self::EVENT, self::UPLOADER, EventPhotoKind::Community, $token, rightsConfirmed: true));
            self::fail('Community uploads are off');
        } catch (EventCommunityUploadsClosed) {
        }

        self::assertSame(0, $this->rows(self::EVENT));
        self::assertNull($container->get(PhotoStash::class)->restore($token, self::UPLOADER), 'Nothing it can become - let go');
    }

    /**
     * D16, Q 11: uploaded while a round keeps a picture back - the uploader sees it as normal (no mark, counted), the team
     * marked, nobody else at all (no count, no tab, no hasPhotos, no card); everybody once revealed, nothing written
     */
    public function testAnUploadWhileAPuzzleIsKeptBackIsSeenByItsUploaderWithNoHintAndTheTeamMarked(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $roundPuzzle = EventPhotoSeeding::keepAPictureBack($connection, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_1000_03);
        $photoId = Uuid::uuid7()->toString();
        $this->dispatch($this->add(self::EVENT, self::UPLOADER, $photoId));
        self::assertTrue($connection->fetchOne('SELECT held_for_reveal FROM event_photo WHERE id = :id', ['id' => $photoId]));

        $photos = self::getContainer()->get(GetEventPhotos::class);
        $events = self::getContainer()->get(GetCompetitionEvents::class);
        $path = EventPhotoSeeding::pathOf($connection, $photoId);

        // The uploader: their photo, no mark, counted like any other
        $own = $this->uploads($photos->community(self::EVENT, false, 30, 0, self::UPLOADER));
        self::assertCount(1, $own);
        self::assertTrue($own[0]->mine);
        self::assertFalse($own[0]->held, 'No hint to the uploader');
        self::assertSame([1, 0], [$photos->summary(self::EVENT, false, self::UPLOADER)->community, $photos->summary(self::EVENT, false, self::UPLOADER)->heldCommunity]);

        // The team: marked, and its line counts it
        $team = $this->uploads($photos->community(self::EVENT, true, 30, 0, self::TEAM));
        self::assertTrue($team[0]->held);
        self::assertSame(1, $photos->summary(self::EVENT, true, self::TEAM)->heldCommunity);

        // A stranger, a guest: nothing of it
        self::assertSame([], $this->uploads($photos->community(self::EVENT, false, 30, 0, self::STRANGER)));
        self::assertSame([], $this->uploads($photos->community(self::EVENT, false, 30, 0)));
        self::assertSame(0, $photos->summary(self::EVENT, false)->community);
        self::assertNotContains($path, (array) $photos->cardFacts(self::EVENT)?->covers);
        self::assertSame(0, $photos->cardFacts(self::EVENT)?->count);
        self::assertFalse($events->byId(self::EVENT, withPhotos: true)->hasPhotos);
        self::assertNull($photos->seenBy($photoId, self::STRANGER), 'Not reportable by who cannot see it');

        EventPhotoSeeding::reveal($connection, $roundPuzzle);

        self::assertCount(1, $this->uploads($photos->community(self::EVENT, false, 30, 0)));
        self::assertSame([$path], $photos->cardFacts(self::EVENT)?->covers);
        self::assertTrue($events->byId(self::EVENT, withPhotos: true)->hasPhotos);
        self::assertFalse($this->uploads($photos->community(self::EVENT, true, 30, 0, self::TEAM))[0]->held);
        self::assertTrue($connection->fetchOne('SELECT held_for_reveal FROM event_photo WHERE id = :id', ['id' => $photoId]), 'Never written again');
    }

    /**
     * A team member's own upload while a puzzle is kept back: in manage mode marked like any other (the held line above
     * the tab counts it); as a player - the uploader - no mark
     */
    public function testATeamMembersOwnHeldUploadIsMarkedInManageMode(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        EventPhotoSeeding::keepAPictureBack($connection, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_1000_03);
        $this->dispatch($this->add(self::EVENT, self::TEAM, Uuid::uuid7()->toString()));
        $photos = self::getContainer()->get(GetEventPhotos::class);

        $manage = $this->uploads($photos->community(self::EVENT, true, 30, 0, self::TEAM));
        self::assertCount(1, $manage);
        self::assertTrue($manage[0]->mine);
        self::assertTrue($manage[0]->held);
        self::assertSame(1, $photos->summary(self::EVENT, true, self::TEAM)->heldCommunity);

        self::assertFalse($this->uploads($photos->community(self::EVENT, false, 30, 0, self::TEAM))[0]->held);
    }

    public function testABlockedUploaderIsInvisibleBothWaysAndMaskedForTheTeam(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $photoId = EventPhotoSeeding::community($connection, self::EVENT, self::UPLOADER);
        $photos = self::getContainer()->get(GetEventPhotos::class);

        self::assertCount(1, $this->uploads($photos->community(self::EVENT, false, 30, 0, self::STRANGER)), 'The positive control');

        // The stranger blocked the uploader
        EventPhotoSeeding::block($connection, self::STRANGER, self::UPLOADER);
        self::assertSame([], $this->uploads($photos->community(self::EVENT, false, 30, 0, self::STRANGER)));
        self::assertSame(0, $photos->summary(self::EVENT, false, self::STRANGER)->community);
        self::assertNull($photos->seenBy($photoId, self::STRANGER));
        self::assertCount(1, $this->uploads($photos->community(self::EVENT, false, 30, 0, PlayerFixture::PLAYER_WITH_STRIPE)), 'Nobody else is affected');

        // The other way: the uploader blocked the team member - the team's manage mode still lists it, masked
        EventPhotoSeeding::block($connection, self::UPLOADER, self::TEAM);
        self::assertSame([], $this->uploads($photos->community(self::EVENT, false, 30, 0, self::TEAM)), 'As a player: invisible');
        $team = $this->uploads($photos->community(self::EVENT, true, 30, 0, self::TEAM));
        self::assertCount(1, $team);
        self::assertTrue($team[0]->isMasked());
        self::assertTrue($team[0]->blocked);
        self::assertNull($team[0]->uploaderName);
        self::assertNull($team[0]->uploaderCode);
    }

    public function testAPrivateUploaderIsAPuzzlerForAnybodyWhoMayNotSeeThem(): void
    {
        self::bootKernel();
        EventPhotoSeeding::community($this->connection(), self::EVENT, PlayerFixture::PLAYER_PRIVATE);
        $photos = self::getContainer()->get(GetEventPhotos::class);

        foreach ([null, PlayerFixture::PLAYER_WITH_STRIPE] as $viewer) {
            $upload = $this->uploads($photos->community(self::EVENT, false, 30, 0, $viewer))[0];
            self::assertTrue($upload->isMasked());
            self::assertSame([null, null, null, null], [$upload->uploaderId, $upload->uploaderName, $upload->uploaderCode, $upload->uploaderAvatar]);
        }

        // The team is no admin of profiles: masked by the same rule
        self::assertTrue($this->uploads($photos->community(self::EVENT, true, 30, 0, self::TEAM))[0]->isMasked());

        // Their own photo is theirs
        $own = $this->uploads($photos->community(self::EVENT, false, 30, 0, PlayerFixture::PLAYER_PRIVATE))[0];
        self::assertFalse($own->isMasked());
        self::assertSame(PlayerFixture::PLAYER_PRIVATE, $own->uploaderId);
    }

    public function testTheTeamHidesAnUploadAndItsUploaderSeesItMarked(): void
    {
        self::bootKernel();
        $photoId = EventPhotoSeeding::community($this->connection(), self::EVENT, self::UPLOADER);
        $photos = self::getContainer()->get(GetEventPhotos::class);

        $this->assertRefused(new HideEventPhoto(self::EVENT, $photoId, self::STRANGER), EventPhotosNotManageable::class);
        $this->dispatch(new HideEventPhoto(self::EVENT, $photoId, self::TEAM));
        $this->dispatch(new HideEventPhoto(self::EVENT, $photoId, self::TEAM));

        self::assertSame([], $this->uploads($photos->community(self::EVENT, false, 30, 0, self::STRANGER)));
        self::assertSame([], $this->uploads($photos->community(self::EVENT, false, 30, 0)));
        self::assertNull($photos->seenBy($photoId, self::STRANGER));
        $own = $this->uploads($photos->community(self::EVENT, false, 30, 0, self::UPLOADER));
        self::assertTrue($own[0]->hidden, 'Its uploader sees it marked');
        $team = $photos->summary(self::EVENT, true, self::TEAM);
        self::assertSame([1, 1, 0], [$team->community, $team->hiddenCommunity, $team->shownCommunity()]);

        $this->dispatch(new ShowEventPhotoAgain(self::EVENT, $photoId, self::TEAM));
        self::assertCount(1, $this->uploads($photos->community(self::EVENT, false, 30, 0, self::STRANGER)));

        // Another event's id: not found
        $this->assertRefused(new HideEventPhoto(OfficialResultsFixture::COMPETITION_RESULTS_CUP, $photoId, self::TEAM), EventPhotoNotFound::class);
    }

    public function testTheUploaderDeletesTheirPhotoAndTheObjectGoesOnceCommitted(): void
    {
        self::bootKernel();
        $photoId = EventPhotoSeeding::community($this->connection(), self::EVENT, self::UPLOADER);
        $path = EventPhotoSeeding::pathOf($this->connection(), $photoId);

        // Neither another player nor the team deletes it (the team hides it)
        $this->assertRefused(new DeleteEventPhoto($photoId, self::STRANGER), EventPhotoNotFound::class);
        $this->dispatch(new DeleteEventPhoto($photoId, self::UPLOADER));

        self::assertSame(0, $this->rows(self::EVENT));
        self::assertSame([[$path]], $this->queuedFileDeletions());
    }

    public function testAPhotoDeletedWhileAReportWaitsStaysAsEvidenceUntilTheReportIsResolved(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $photoId = EventPhotoSeeding::community($connection, self::EVENT, self::UPLOADER);
        $path = EventPhotoSeeding::pathOf($connection, $photoId);
        $photos = self::getContainer()->get(GetEventPhotos::class);

        $this->dispatch(new ReportContent(self::STRANGER, ReportedContentType::EventPhoto, $photoId, ContentReportReason::Privacy, 'This is me'));

        /** @var array{id: string, reported_player_id: string, photo_path: string, content_snapshot: string} $report */
        $report = $connection->fetchAssociative("SELECT id, reported_player_id, photo_path, content_snapshot FROM content_report WHERE subject_type = 'event_photo' AND subject_id = :id", ['id' => $photoId]);
        self::assertSame([self::UPLOADER, $path], [$report['reported_player_id'], $report['photo_path']]);
        self::assertStringContainsString('WJPC 2024', $report['content_snapshot']);

        $this->dispatch(new DeleteEventPhoto($photoId, self::UPLOADER));

        self::assertNotNull($connection->fetchOne('SELECT removed_by_uploader_at FROM event_photo WHERE id = :id', ['id' => $photoId]), 'Kept as evidence');
        self::assertSame([], $this->queuedFileDeletions());
        self::assertSame([], $this->uploads($photos->community(self::EVENT, false, 30, 0, self::UPLOADER)), 'Gone for everybody, its uploader too');
        self::assertSame([], $this->uploads($photos->community(self::EVENT, true, 30, 0, self::TEAM)));

        $this->dispatch(new ResolveContentReport($report['id'], self::TEAM, ReportStatus::Dismissed));

        self::assertSame(0, $this->rows(self::EVENT));
        self::assertSame([[$path]], $this->queuedFileDeletions());
    }

    public function testTheModeratorsRemoveAPhotoWithARecordOnTheUploadersHistory(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $photoId = EventPhotoSeeding::community($connection, self::EVENT, self::UPLOADER);
        $path = EventPhotoSeeding::pathOf($connection, $photoId);

        $this->dispatch(new RemoveEventPhotoByModerators($photoId, self::TEAM, 'Reported: privacy'));

        self::assertSame(0, $this->rows(self::EVENT));
        self::assertSame([[$path]], $this->queuedFileDeletions());
        /** @var array{target_player_id: string, reason: string} $action */
        $action = $connection->fetchAssociative("SELECT target_player_id, reason FROM moderation_action WHERE action_type = 'event_photo_removed'");
        self::assertSame(self::UPLOADER, $action['target_player_id']);
        self::assertStringContainsString($path, $action['reason']);
    }

    public function testOnlyAPhotoTheReporterSeesAndIsNotTheirOwnIsReported(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $photoId = EventPhotoSeeding::community($connection, self::EVENT, self::UPLOADER);
        $official = EventPhotoSeeding::official($connection, self::EVENT, self::TEAM, 1);

        $this->assertRefused(new ReportContent(self::UPLOADER, ReportedContentType::EventPhoto, $photoId, ContentReportReason::Spam, null), ReportedContentNotFound::class);
        $this->assertRefused(new ReportContent(self::STRANGER, ReportedContentType::EventPhoto, Uuid::uuid7()->toString(), ContentReportReason::Spam, null), ReportedContentNotFound::class);

        // An Official photo is the event's: reported with nobody named
        $this->dispatch(new ReportContent(self::STRANGER, ReportedContentType::EventPhoto, $official, ContentReportReason::InappropriatePhoto, null));
        self::assertNull($connection->fetchOne("SELECT reported_player_id FROM content_report WHERE subject_id = :id", ['id' => $official]));
    }

    /**
     * Q 9: one unread per organiser and event, naming no uploader, never to the uploader themselves
     */
    public function testTheOrganisersGetOneUnreadNotificationPerEventNamingNobody(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $event = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $organiser = PlayerFixture::PLAYER_WITH_STRIPE;

        $this->dispatch($this->add($event, self::UPLOADER));
        $this->dispatch($this->add($event, self::STRANGER));

        $rows = $this->notifications($event);
        self::assertSame([[$organiser, null, null]], $rows, 'One, no actor, unread');

        // The organiser's own upload tells nobody new (they are the only organiser)
        $this->dispatch($this->add($event, $organiser));
        self::assertCount(1, $this->notifications($event));

        // Read: the next upload tells them again
        $connection->executeStatement("UPDATE notification SET read_at = " . \SpeedPuzzling\Web\Tests\TestClock::SQL_NOW . " WHERE type = 'EventCommunityPhotosAdded'");
        $this->dispatch($this->add($event, self::UPLOADER));
        self::assertCount(2, $this->notifications($event));
    }

    private function add(string $competitionId, string $playerId, null|string $photoId = null, bool $rights = true): AddEventPhoto
    {
        return new AddEventPhoto(
            $photoId ?? Uuid::uuid7()->toString(),
            $competitionId,
            $playerId,
            EventPhotoKind::Community,
            EventPhotoSeeding::stashed(self::getContainer(), $playerId, ExifPhotos::jpeg(64, 48, null)),
            rightsConfirmed: $rights,
        );
    }

    /**
     * @param list<mixed> $items
     * @return list<CommunityEventPhoto>
     */
    private function uploads(array $items): array
    {
        return array_values(array_filter($items, static fn (mixed $item): bool => $item instanceof CommunityEventPhoto));
    }

    /**
     * @return list<array{0: string, 1: null|string, 2: null|string}> player, actor, read at
     */
    private function notifications(string $competitionId): array
    {
        /** @var list<array{player_id: string, actor_player_id: null|string, read_at: null|string}> $rows */
        $rows = $this->connection()->fetchAllAssociative(
            "SELECT player_id, actor_player_id, read_at FROM notification WHERE type = 'EventCommunityPhotosAdded' AND target_competition_id = :event ORDER BY notified_at",
            ['event' => $competitionId],
        );

        return array_map(static fn (array $row): array => [$row['player_id'], $row['actor_player_id'], $row['read_at']], $rows);
    }

    /**
     * @return list<list<string>>
     */
    private function queuedFileDeletions(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        $paths = [];

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof DeleteEventPhotoFiles) {
                $paths[] = $message->paths;
            }
        }

        return $paths;
    }

    private function rows(string $competitionId): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM event_photo WHERE competition_id = :event', ['event' => $competitionId]);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    private function assertRefused(object $message, string $expected): void
    {
        try {
            $this->dispatch($message);
        } catch (\Throwable $exception) {
            if ($exception instanceof HandlerFailedException) {
                $exception = $exception->getWrappedExceptions()[0] ?? $exception;
            }

            self::assertInstanceOf($expected, $exception);

            return;
        }

        self::fail("{$expected} was expected");
    }

    private function dispatch(object $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    private function filesystem(): Filesystem
    {
        return self::getContainer()->get(Filesystem::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

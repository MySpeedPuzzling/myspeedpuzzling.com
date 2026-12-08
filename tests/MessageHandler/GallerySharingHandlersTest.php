<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\GalleryViewer;
use SpeedPuzzling\Web\Exceptions\GalleryNotFound;
use SpeedPuzzling\Web\Exceptions\GalleryViewersLimitReached;
use SpeedPuzzling\Web\Exceptions\ReportedContentNotFound;
use SpeedPuzzling\Web\Message\AddResultsToGallery;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Message\HideGalleryByModerators;
use SpeedPuzzling\Web\Message\ReportContent;
use SpeedPuzzling\Web\Message\ResetGalleryLink;
use SpeedPuzzling\Web\Message\ShareGalleryWith;
use SpeedPuzzling\Web\Message\ShowGalleryAgainByModerators;
use SpeedPuzzling\Web\Message\ShowResultsPhotosToOthers;
use SpeedPuzzling\Web\Message\StopSharingGalleryWith;
use SpeedPuzzling\Web\Query\GetContentReports;
use SpeedPuzzling\Web\Query\GetGalleryShareReadiness;
use SpeedPuzzling\Web\Services\Gallery\GalleryReportProof;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\ReportedContentType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Galleries G3 (docs/features/galleries.md §4.1, §4.3, §10.3): the people an album is shared with, "Show these photos to
 * others?" (only the owner's own tracked finishes of this album), a gallery's report (the proof for a link, the matrix
 * for chosen / profile, decided for the reporter) and the moderators' hide.
 *
 * John (PLAYER_REGULAR, public) tracked TIME_06/07/08 alone and TIME_12 with Jane (PLAYER_PRIVATE, private; Michael -
 * PLAYER_WITH_FAVORITES - is on her allow list); Jane tracked TIME_02.
 */
final class GallerySharingHandlersTest extends KernelTestCase
{
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string JANE = PlayerFixture::PLAYER_PRIVATE;
    private const string MICHAEL = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;
    private const string SARAH = PlayerFixture::PLAYER_WITH_STRIPE;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testChoosingPeopleSkipsYourselfAndRepeatsAndStopsAtTheCap(): void
    {
        $album = $this->album(self::JOHN, GalleryVisibility::Chosen);

        $this->bus()->dispatch(new ShareGalleryWith($album, self::JOHN, self::MICHAEL));
        $this->bus()->dispatch(new ShareGalleryWith($album, self::JOHN, self::MICHAEL));
        $this->bus()->dispatch(new ShareGalleryWith($album, self::JOHN, self::JOHN));
        self::assertSame([self::MICHAEL], $this->chosen($album));

        // No block check on write: an admin's block must never be given away by an error (GalleryAccess ignores the row)
        $this->bus()->dispatch(new BlockUser(self::SARAH, self::JOHN));
        $this->bus()->dispatch(new ShareGalleryWith($album, self::JOHN, self::SARAH));
        self::assertCount(2, $this->chosen($album));

        $this->bus()->dispatch(new StopSharingGalleryWith($album, self::JOHN, self::MICHAEL));
        $this->bus()->dispatch(new StopSharingGalleryWith($album, self::JOHN, self::MICHAEL));
        self::assertSame([self::SARAH], $this->chosen($album));

        // Somebody else's album is not there
        try {
            $this->bus()->dispatch(new ShareGalleryWith($album, self::MICHAEL, self::ADMIN));
            self::fail('Only the owner chooses people');
        } catch (GalleryNotFound) {
        }

        // The cap: 200 people
        $this->bus()->dispatch(new StopSharingGalleryWith($album, self::JOHN, self::SARAH));
        $this->connection()->executeStatement(
            "INSERT INTO player (id, code, registered_at) SELECT gen_random_uuid(), 'gshare' || n, " . TestClock::SQL_NOW . ' FROM generate_series(1, :count) AS n',
            ['count' => GalleryViewer::MAX_PER_GALLERY],
        );
        $this->connection()->executeStatement(
            "INSERT INTO gallery_viewer (id, owner_id, gallery_id, viewer_id, added_at) SELECT gen_random_uuid(), :owner, :gallery, id, " . TestClock::SQL_NOW . " FROM player WHERE code LIKE 'gshare%'",
            ['owner' => self::JOHN, 'gallery' => $album],
        );
        self::assertCount(GalleryViewer::MAX_PER_GALLERY, $this->chosen($album));

        try {
            $this->bus()->dispatch(new ShareGalleryWith($album, self::JOHN, self::MICHAEL));
            self::fail('At most 200 people');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(GalleryViewersLimitReached::class, $exception->getPrevious());
        }
    }

    /**
     * §10.3 G3 acceptance: "the prompt switches only tracked results of this gallery" - the owner's own finishes with
     * the switch off; a teammate's result (its switch is theirs), the owner's finishes outside this album and anything a
     * browser could name stay as they were. "Keep them only mine" (no dispatch) writes nothing.
     */
    public function testThePromptSwitchesOnlyTheOwnersOwnTrackedFinishesOfThisAlbum(): void
    {
        $janes = $this->trackedWithoutTeam(self::JANE);
        self::assertGreaterThanOrEqual(2, count($janes), 'No canary: Jane needs two finishes of her own');
        [$first, $second] = $janes;
        $outside = $janes[2] ?? null;

        foreach ([$first, $second, PuzzleSolvingTimeFixture::TIME_12, ...($outside === null ? [] : [$outside])] as $timeId) {
            $this->photo($timeId);
        }

        // TIME_12: John added it with Jane - in her album, its switch is John's (off)
        $album = $this->album(self::JANE, GalleryVisibility::Profile, [$first, $second, PuzzleSolvingTimeFixture::TIME_12]);
        $readiness = self::getContainer()->get(GetGalleryShareReadiness::class)->of($album, self::JANE);
        self::assertEqualsCanonicalizing([$first, $second], $readiness->switchableResultIds);
        self::assertSame(2, $readiness->switchablePhotos);
        self::assertTrue($readiness->othersDecide, 'The pair result somebody else added is explained, never counted');

        $envelope = $this->bus()->dispatch(new ShowResultsPhotosToOthers(self::JANE, $album));
        self::assertSame(2, $envelope->last(HandledStamp::class)?->getResult());

        self::assertTrue($this->isPublic($first));
        self::assertTrue($this->isPublic($second));
        self::assertNull($this->switchOf(PuzzleSolvingTimeFixture::TIME_12), 'Never a teammate\'s result');

        if ($outside !== null) {
            self::assertNull($this->switchOf($outside), 'Never a finish of another gallery / outside this one');
        }

        // Nothing left to switch: a second tap changes nothing
        $envelope = $this->bus()->dispatch(new ShowResultsPhotosToOthers(self::JANE, $album));
        self::assertSame(0, $envelope->last(HandledStamp::class)?->getResult());

        // Somebody else cannot switch the owner's finishes through her album
        try {
            $this->bus()->dispatch(new ShowResultsPhotosToOthers(self::JOHN, $album));
            self::fail('Only the owner answers the prompt');
        } catch (GalleryNotFound) {
        }
    }

    public function testModeratorsHideAGalleryAndShowItAgainWithARecordEachTime(): void
    {
        $album = $this->album(self::JOHN, GalleryVisibility::Link);

        $this->bus()->dispatch(new HideGalleryByModerators($album, self::ADMIN, 'Reported: offensive'));
        $this->bus()->dispatch(new HideGalleryByModerators($album, self::ADMIN));
        self::assertNotNull($this->connection()->fetchOne('SELECT hidden_by_moderators_at FROM gallery WHERE id = :id', ['id' => $album]));

        $this->bus()->dispatch(new ShowGalleryAgainByModerators($album, self::ADMIN));
        self::assertNull($this->connection()->fetchOne('SELECT hidden_by_moderators_at FROM gallery WHERE id = :id', ['id' => $album]));

        /** @var list<array{action_type: string, target_player_id: string}> $actions */
        $actions = $this->connection()->fetchAllAssociative(
            "SELECT action_type, target_player_id FROM moderation_action WHERE reason LIKE :gallery ORDER BY performed_at, action_type",
            ['gallery' => '%' . $album . '%'],
        );
        self::assertSame(['gallery_hidden', 'gallery_shown_again'], array_column($actions, 'action_type'), 'A second hide is no second record');
        self::assertSame([self::JOHN, self::JOHN], array_column($actions, 'target_player_id'));
    }

    /**
     * §4.3 / §10.3: a gallery's report lands in admin with its words, never its token; an id without the proof is
     * refused, and so is a proof after a reset; chosen and profile follow the matrix for the reporter; nobody reports
     * their own; a hidden or blocked gallery is not there
     */
    public function testAGalleryIsReportedOnlyByWhoeverMaySeeIt(): void
    {
        $link = $this->album(self::JOHN, GalleryVisibility::Link, title: 'Rude <title>');
        $token = $this->tokenOf($link);
        $proof = self::getContainer()->get(GalleryReportProof::class);

        $this->assertRefused(self::MICHAEL, $link, null, 'a link by id without proof');
        $this->assertRefused(self::MICHAEL, $link, 'abcdef0123456789', 'a made-up proof');
        $this->assertRefused(self::JOHN, $link, $proof->of($link, $token), 'one\'s own gallery');

        $this->report(self::MICHAEL, $link, $proof->of($link, $token));
        $report = $this->reportOf($link);
        self::assertSame(self::JOHN, $report->reportedPlayerId);
        self::assertStringContainsString('Rude <title>', $report->contentSnapshot);
        self::assertStringNotContainsString($token, $report->contentSnapshot, 'The copy never keeps the token');
        self::assertNotNull($report->gallery);
        self::assertSame($token, $report->gallery->shareToken, 'The dashboard reads the current link live');
        self::assertQueuedEmailCount(1);

        // A reset closes the old proof
        $oldProof = $proof->of($link, $token);
        $this->bus()->dispatch(new ResetGalleryLink($link, self::JOHN));
        $this->assertRefused(self::ADMIN, $link, $oldProof, 'a proof of a reset link');

        // Chosen: the chosen person only
        $chosen = $this->album(self::JOHN, GalleryVisibility::Chosen);
        $this->assertRefused(self::ADMIN, $chosen, null, 'chosen, not chosen');
        $this->bus()->dispatch(new ShareGalleryWith($chosen, self::JOHN, self::ADMIN));
        $this->report(self::ADMIN, $chosen, null);
        self::assertSame(self::JOHN, $this->reportOf($chosen)->reportedPlayerId);

        // Profile of a private owner: her allow list only
        $janes = $this->album(self::JANE, GalleryVisibility::Profile);
        $this->assertRefused(self::ADMIN, $janes, null, 'a private owner\'s profile gallery, not on her list');
        $this->report(self::MICHAEL, $janes, null);
        self::assertSame(self::JANE, $this->reportOf($janes)->reportedPlayerId);

        // Hidden by moderators, blocked (either way)
        $profile = $this->album(self::JOHN, GalleryVisibility::Profile);
        $this->bus()->dispatch(new HideGalleryByModerators($profile, self::ADMIN));
        $this->assertRefused(self::SARAH, $profile, null, 'hidden by moderators');
        $this->bus()->dispatch(new ShowGalleryAgainByModerators($profile, self::ADMIN));
        $this->bus()->dispatch(new BlockUser(self::JOHN, self::SARAH));
        $this->assertRefused(self::SARAH, $profile, null, 'the owner blocked the reporter');
    }

    private function assertRefused(string $reporterId, string $galleryId, null|string $proof, string $case): void
    {
        try {
            $this->report($reporterId, $galleryId, $proof);
            self::fail('Refused: ' . $case);
        } catch (ReportedContentNotFound) {
        }
    }

    private function report(string $reporterId, string $galleryId, null|string $proof): void
    {
        $this->bus()->dispatch(new ReportContent(
            reporterId: $reporterId,
            subjectType: ReportedContentType::Gallery,
            subjectId: $galleryId,
            reason: ContentReportReason::Offensive,
            details: null,
            galleryProof: $proof,
        ));
    }

    private function reportOf(string $galleryId): \SpeedPuzzling\Web\Results\ContentReportOverview
    {
        $reports = array_values(array_filter(
            self::getContainer()->get(GetContentReports::class)->pending(),
            static fn (\SpeedPuzzling\Web\Results\ContentReportOverview $report): bool => $report->subjectType === ReportedContentType::Gallery && $report->subjectId === $galleryId,
        ));
        self::assertCount(1, $reports);

        return $reports[0];
    }

    /**
     * @param list<string> $resultIds
     */
    private function album(string $ownerId, GalleryVisibility $visibility, array $resultIds = [], string $title = 'Album'): string
    {
        $galleryId = Uuid::uuid7()->toString();
        $this->connection()->executeStatement('UPDATE player SET is_private = false WHERE id = :id AND id <> :jane', ['id' => $ownerId, 'jane' => self::JANE]);
        $this->bus()->dispatch(new CreateGallery($galleryId, $ownerId, $title, null, $visibility, privateOwnerConfirmed: true));

        if ($resultIds !== []) {
            $this->bus()->dispatch(new AddResultsToGallery($galleryId, $ownerId, $resultIds));
        }

        return $galleryId;
    }

    private function tokenOf(string $galleryId): string
    {
        $token = $this->connection()->fetchOne('SELECT share_token FROM gallery WHERE id = :id', ['id' => $galleryId]);
        self::assertIsString($token);

        return $token;
    }

    /**
     * @phpstan-impure
     * @return list<string>
     */
    private function chosen(string $galleryId): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection()->fetchFirstColumn('SELECT viewer_id FROM gallery_viewer WHERE gallery_id = :id ORDER BY added_at', ['id' => $galleryId]);

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function trackedWithoutTeam(string $playerId): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection()->fetchFirstColumn(
            "SELECT id FROM puzzle_solving_time WHERE player_id = :id AND team IS NULL AND suspicious = false AND created_via IS DISTINCT FROM 'event_import' ORDER BY id",
            ['id' => $playerId],
        );

        return $ids;
    }

    private function photo(string $timeId): void
    {
        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/' . $timeId . '.jpg', 'id' => $timeId]);
        $this->connection()->executeStatement('DELETE FROM result_media WHERE puzzle_solving_time_id = :id', ['id' => $timeId]);
    }

    private function isPublic(string $timeId): bool
    {
        return $this->switchOf($timeId) === true;
    }

    private function switchOf(string $timeId): null|bool
    {
        $value = $this->connection()->fetchOne('SELECT photos_public FROM result_media WHERE puzzle_solving_time_id = :id', ['id' => $timeId]);

        return $value === false ? null : (bool) $value;
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

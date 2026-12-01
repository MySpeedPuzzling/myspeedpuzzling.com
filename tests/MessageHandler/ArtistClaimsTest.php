<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\ArtistClaimRefused;
use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidArtistChange;
use SpeedPuzzling\Web\Exceptions\InvalidArtistProfile;
use SpeedPuzzling\Web\Message\ApproveArtistClaim;
use SpeedPuzzling\Web\Message\ClaimArtist;
use SpeedPuzzling\Web\Message\DeleteArtist;
use SpeedPuzzling\Web\Message\EditArtistProfile;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Message\MergeArtists;
use SpeedPuzzling\Web\Message\RejectArtistClaim;
use SpeedPuzzling\Web\Message\RemoveArtistMaintainer;
use SpeedPuzzling\Web\Message\RequestArtistPage;
use SpeedPuzzling\Web\Query\GetArtistMaintainers;
use SpeedPuzzling\Web\Query\GetStoredFileReferences;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ImagesWithMetadata;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ArtistClaimStatus;
use SpeedPuzzling\Web\Value\ArtistName;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Claims and requests of artist pages, the admins' decisions, maintainers and the page's own details
 * (docs/features/artists/README.md "P6").
 */
final class ArtistClaimsTest extends KernelTestCase
{
    private const string CLAIMER = PlayerFixture::PLAYER_REGULAR;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function testAClaimWaitsForAnAdmin(): void
    {
        $claimId = $this->claim(ArtistFixture::ARTIST_CLARA, note: "  I painted it.\r\nSee my site.  ", proofUrl: ' https://clara.example/about ');

        $row = $this->claimRow($claimId);
        self::assertSame(ArtistClaimStatus::Pending->value, $row['status']);
        self::assertSame(ArtistFixture::ARTIST_CLARA, $row['artist_id']);
        self::assertSame(self::CLAIMER, $row['player_id']);
        self::assertNull($row['proposed_name']);
        self::assertSame("I painted it.\nSee my site.", $row['note']);
        self::assertSame('https://clara.example/about', $row['proof_url']);
        self::assertFalse($this->maintainers()->isMaintainer(ArtistFixture::ARTIST_CLARA, self::CLAIMER));
    }

    public function testTheSameClaimSentTwiceIsSavedOnce(): void
    {
        $claimId = Uuid::uuid7()->toString();
        $this->claim(ArtistFixture::ARTIST_CLARA, claimId: $claimId);
        $this->claim(ArtistFixture::ARTIST_CLARA, claimId: $claimId);

        self::assertSame(1, $this->countClaims());
    }

    public function testASecondPendingClaimOfTheSameArtistIsRefused(): void
    {
        $this->claim(ArtistFixture::ARTIST_CLARA);

        $this->expectRefusal(ArtistClaimRefused::ALREADY_PENDING);
        $this->claim(ArtistFixture::ARTIST_CLARA);
    }

    public function testAMaintainerCannotClaimTheirOwnPage(): void
    {
        $this->approve($this->claim(ArtistFixture::ARTIST_CLARA));

        $this->expectRefusal(ArtistClaimRefused::ALREADY_MAINTAINER);
        $this->claim(ArtistFixture::ARTIST_CLARA);
    }

    public function testAPlayerWaitsOnAtMostThreeClaimsAndRequests(): void
    {
        $this->claim(ArtistFixture::ARTIST_CLARA);
        $this->claim(ArtistFixture::ARTIST_MILO);
        $this->request('Iris Charcoal');

        try {
            $this->claim(ArtistFixture::ARTIST_ONDREJ);
            self::fail('A fourth waiting claim was taken.');
        } catch (ArtistClaimRefused $refused) {
            self::assertSame(ArtistClaimRefused::TOO_MANY_PENDING, $refused->reason);
        }

        // Another player is not limited by them
        $this->claim(ArtistFixture::ARTIST_ONDREJ, playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame(4, $this->countClaims());
    }

    public function testANoteIsRequired(): void
    {
        $this->expectRefusal(ArtistClaimRefused::NOTE_REQUIRED);
        $this->claim(ArtistFixture::ARTIST_CLARA, note: "  \n ");
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnsafeProofUrls(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data' => ['data:text/html,<script>alert(1)</script>'];
        yield 'no scheme' => ['clara.example'];
        yield 'quote inside' => ['https://clara.example/"onmouseover="x'];
        yield 'no host' => ['https:///path'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideUnsafeProofUrls')]
    public function testOnlyAWebAddressIsAProof(string $url): void
    {
        $this->expectRefusal(ArtistClaimRefused::PROOF_URL_INVALID);
        $this->claim(ArtistFixture::ARTIST_CLARA, proofUrl: $url);
    }

    public function testAnArtistOnlySecretPuzzlesHaveCannotBeClaimed(): void
    {
        $this->connection()->executeStatement(
            "UPDATE puzzle SET hide_until = '2099-01-01' WHERE id IN (SELECT puzzle_id FROM puzzle_artist WHERE artist_id = :artist)",
            ['artist' => ArtistFixture::ARTIST_CLARA],
        );

        $this->expectException(ArtistNotFound::class);
        $this->claim(ArtistFixture::ARTIST_CLARA);
    }

    public function testApprovingAClaimMakesThePlayerAMaintainerAndTellsThem(): void
    {
        $claimId = $this->claim(ArtistFixture::ARTIST_CLARA);

        $this->approve($claimId, note: 'Welcome aboard!');

        self::assertTrue($this->maintainers()->isMaintainer(ArtistFixture::ARTIST_CLARA, self::CLAIMER));
        $row = $this->claimRow($claimId);
        self::assertSame(ArtistClaimStatus::Approved->value, $row['status']);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $row['decided_by_id']);
        self::assertSame('Welcome aboard!', $row['decision_note']);

        $email = self::getMailerMessage() ?? self::fail('No e-mail');
        self::assertEmailAddressContains($email, 'To', PlayerFixture::PLAYER_REGULAR_EMAIL);
        self::assertEmailHtmlBodyContains($email, ArtistFixture::ARTIST_CLARA_NAME);
        self::assertEmailHtmlBodyContains($email, 'Welcome aboard!');
        self::assertEmailHtmlBodyContains($email, '/en/edit-artist-page/' . ArtistFixture::ARTIST_CLARA);
    }

    public function testOnlyAnAdminDecidesAndOnlyOnce(): void
    {
        $claimId = $this->claim(ArtistFixture::ARTIST_CLARA);
        $this->bus()->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_WITH_FAVORITES));

        try {
            $this->bus()->dispatch(new ApproveArtistClaim($claimId, PlayerFixture::PLAYER_WITH_FAVORITES));
            self::fail('A moderator approved a claim.');
        } catch (ArtistClaimRefused $refused) {
            self::assertSame(ArtistClaimRefused::NOT_ADMIN, $refused->reason);
        }

        try {
            $this->bus()->dispatch(new RejectArtistClaim($claimId, self::CLAIMER));
            self::fail('The claimer rejected a claim.');
        } catch (ArtistClaimRefused $refused) {
            self::assertSame(ArtistClaimRefused::NOT_ADMIN, $refused->reason);
        }

        $this->approve($claimId);

        $this->expectRefusal(ArtistClaimRefused::NOT_PENDING);
        $this->bus()->dispatch(new RejectArtistClaim($claimId, PlayerFixture::PLAYER_ADMIN));
    }

    public function testARequestMakesNoArtistUntilItIsApproved(): void
    {
        $claimId = $this->request('  Iris   Charcoal ');

        self::assertSame('Iris Charcoal', $this->claimRow($claimId)['proposed_name']);
        self::assertFalse($this->artistIdByName('Iris Charcoal'));

        $this->approve($claimId);

        $artistId = $this->artistIdByName('Iris Charcoal');
        self::assertIsString($artistId);
        self::assertSame($artistId, $this->claimRow($claimId)['artist_id']);
        self::assertTrue($this->maintainers()->isMaintainer($artistId, self::CLAIMER));
        self::assertSame(self::CLAIMER, $this->connection()->fetchOne('SELECT added_by_player_id FROM artist WHERE id = :id', ['id' => $artistId]));
    }

    public function testARequestOfANameAnArtistHasHandsOverThatArtist(): void
    {
        // Folded the same as "Ondřej Paletka" - accents and case do not make another artist
        $claimId = $this->request('ondrej PALETKA');
        $artistsBefore = $this->fetchInt('SELECT COUNT(*) FROM artist');

        $this->approve($claimId);

        self::assertSame($artistsBefore, $this->fetchInt('SELECT COUNT(*) FROM artist'));
        self::assertSame(ArtistFixture::ARTIST_ONDREJ, $this->claimRow($claimId)['artist_id']);
        self::assertTrue($this->maintainers()->isMaintainer(ArtistFixture::ARTIST_ONDREJ, self::CLAIMER));
    }

    public function testTheSameRequestTwiceIsRefused(): void
    {
        $this->request('Iris Charcoal');

        $this->expectRefusal(ArtistClaimRefused::ALREADY_PENDING);
        $this->request('IRIS  charcoal');
    }

    public function testARejectedRequestLeavesNothingAndTellsThePlayer(): void
    {
        $claimId = $this->request('Iris Charcoal');

        $this->bus()->dispatch(new RejectArtistClaim($claimId, PlayerFixture::PLAYER_ADMIN, 'We could not find your work.'));

        self::assertSame(ArtistClaimStatus::Rejected->value, $this->claimRow($claimId)['status']);
        self::assertFalse($this->artistIdByName('Iris Charcoal'));

        $email = self::getMailerMessage() ?? self::fail('No e-mail');
        self::assertEmailAddressContains($email, 'To', PlayerFixture::PLAYER_REGULAR_EMAIL);
        self::assertEmailHtmlBodyContains($email, 'Iris Charcoal');
        self::assertEmailHtmlBodyContains($email, 'We could not find your work.');
    }

    public function testApprovingASecondClaimAddsNobodyTwice(): void
    {
        // A request that turns out to be an artist the player already looks after
        $this->approve($this->claim(ArtistFixture::ARTIST_ONDREJ));
        $claimId = $this->request('Ondřej Paletka');

        $this->approve($claimId);

        self::assertSame(1, $this->fetchInt('SELECT COUNT(*) FROM artist_maintainer WHERE artist_id = :artist', ['artist' => ArtistFixture::ARTIST_ONDREJ]));
    }

    public function testAMaintainerEditsThePage(): void
    {
        $this->approve($this->claim(ArtistFixture::ARTIST_CLARA));

        $this->bus()->dispatch(new EditArtistProfile(
            artistId: ArtistFixture::ARTIST_CLARA,
            editorPlayerId: self::CLAIMER,
            bio: "  Painter of quiet harbours.\r\nLives by the sea.  ",
            countryCode: 'PT',
            links: ['https://clara.example', ' https://instagram.com/clara ', '', 'https://clara.example'],
        ));

        $row = $this->artistRow(ArtistFixture::ARTIST_CLARA);
        self::assertSame("Painter of quiet harbours.\nLives by the sea.", $row['bio']);
        self::assertSame('pt', $row['country_code']);
        self::assertSame(['https://clara.example', 'https://instagram.com/clara'], json_decode(is_string($row['links']) ? $row['links'] : '', true));
        self::assertSame(TestClock::FROZEN_NOW, $row['updated_at']);
    }

    public function testAdminsAndModeratorsEditAnyPageAndNobodyElse(): void
    {
        $this->editBio(PlayerFixture::PLAYER_ADMIN, 'By an admin.');
        self::assertSame('By an admin.', $this->artistRow(ArtistFixture::ARTIST_CLARA)['bio']);

        $this->bus()->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_WITH_FAVORITES));
        $this->editBio(PlayerFixture::PLAYER_WITH_FAVORITES, 'By a moderator.');
        self::assertSame('By a moderator.', $this->artistRow(ArtistFixture::ARTIST_CLARA)['bio']);

        // A maintainer of another page is nobody here
        $this->approve($this->claim(ArtistFixture::ARTIST_MILO));

        try {
            $this->editBio(self::CLAIMER, 'Not mine.');
            self::fail('A stranger edited an artist page.');
        } catch (InvalidArtistProfile $refused) {
            self::assertSame(InvalidArtistProfile::NOT_ALLOWED, $refused->reason);
        }

        self::assertSame('By a moderator.', $this->artistRow(ArtistFixture::ARTIST_CLARA)['bio']);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function provideRefusedLinks(): iterable
    {
        yield 'javascript' => [['javascript:alert(1)'], InvalidArtistProfile::INVALID_LINK];
        yield 'no scheme' => [['clara.example'], InvalidArtistProfile::INVALID_LINK];
        yield 'six' => [array_map(static fn (int $i): string => "https://clara{$i}.example", range(1, 6)), InvalidArtistProfile::TOO_MANY_LINKS];
    }

    /**
     * @param list<string> $links
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideRefusedLinks')]
    public function testARefusedLinkSavesNothing(array $links, string $reason): void
    {
        try {
            $this->bus()->dispatch(new EditArtistProfile(ArtistFixture::ARTIST_CLARA, PlayerFixture::PLAYER_ADMIN, 'New bio', null, $links));
            self::fail('A refused link was saved.');
        } catch (InvalidArtistProfile $refused) {
            self::assertSame($reason, $refused->reason);
        }

        self::assertNull($this->artistRow(ArtistFixture::ARTIST_CLARA)['bio']);
    }

    public function testATooLongBioAndAnUnknownCountryAreRefused(): void
    {
        try {
            $this->bus()->dispatch(new EditArtistProfile(ArtistFixture::ARTIST_CLARA, PlayerFixture::PLAYER_ADMIN, str_repeat('a', 2001), null, []));
            self::fail('A bio over 2000 characters was saved.');
        } catch (InvalidArtistProfile $refused) {
            self::assertSame(InvalidArtistProfile::BIO_TOO_LONG, $refused->reason);
        }

        $this->expectExceptionObject(new InvalidArtistProfile(InvalidArtistProfile::UNKNOWN_COUNTRY));
        $this->bus()->dispatch(new EditArtistProfile(ArtistFixture::ARTIST_CLARA, PlayerFixture::PLAYER_ADMIN, null, 'xx', []));
    }

    public function testAPhotoIsStoredUnderANewKeyAndCanBeRemoved(): void
    {
        $this->bus()->dispatch(new EditArtistProfile(
            artistId: ArtistFixture::ARTIST_CLARA,
            editorPlayerId: PlayerFixture::PLAYER_ADMIN,
            bio: null,
            countryCode: null,
            links: [],
            photo: $this->upload(ImagesWithMetadata::png(800, 600), 'clara.png'),
        ));

        $photo = $this->artistRow(ArtistFixture::ARTIST_CLARA)['photo'];
        self::assertIsString($photo);
        self::assertMatchesRegularExpression('~^artists/' . ArtistFixture::ARTIST_CLARA . '-\d+\.png$~', $photo);
        self::assertTrue(self::getContainer()->get(Filesystem::class)->fileExists($photo));
        // The stored-files cleanup sees the artist's photo as used
        self::assertSame([$photo => true], self::getContainer()->get(GetStoredFileReferences::class)->referencedAmong([$photo, 'artists/nobody.png']));

        // Saving without a new photo keeps it
        $this->editBio(PlayerFixture::PLAYER_ADMIN, 'Still with a photo.');
        self::assertSame($photo, $this->artistRow(ArtistFixture::ARTIST_CLARA)['photo']);

        $this->bus()->dispatch(new EditArtistProfile(ArtistFixture::ARTIST_CLARA, PlayerFixture::PLAYER_ADMIN, null, null, [], removePhoto: true));
        self::assertNull($this->artistRow(ArtistFixture::ARTIST_CLARA)['photo']);
    }

    public function testAMaintainerLeavesAndAnAdminRemovesOneButNobodyElse(): void
    {
        $this->approve($this->claim(ArtistFixture::ARTIST_CLARA));
        $this->approve($this->claim(ArtistFixture::ARTIST_CLARA, playerId: PlayerFixture::PLAYER_WITH_FAVORITES));

        try {
            $this->bus()->dispatch(new RemoveArtistMaintainer(ArtistFixture::ARTIST_CLARA, PlayerFixture::PLAYER_WITH_FAVORITES, self::CLAIMER));
            self::fail('A maintainer removed another one.');
        } catch (InvalidArtistProfile $refused) {
            self::assertSame(InvalidArtistProfile::NOT_ALLOWED, $refused->reason);
        }

        $this->bus()->dispatch(new RemoveArtistMaintainer(ArtistFixture::ARTIST_CLARA, self::CLAIMER, self::CLAIMER));
        self::assertFalse($this->maintainers()->isMaintainer(ArtistFixture::ARTIST_CLARA, self::CLAIMER));

        $this->bus()->dispatch(new RemoveArtistMaintainer(ArtistFixture::ARTIST_CLARA, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_ADMIN));
        self::assertFalse($this->maintainers()->isMaintainer(ArtistFixture::ARTIST_CLARA, PlayerFixture::PLAYER_WITH_FAVORITES));
    }

    public function testAMergeHandsTheMaintainersAndClaimsToTheSurvivor(): void
    {
        // Both look after Ondřej, one of them after Clara already; a third waits on Ondřej
        $this->approve($this->claim(ArtistFixture::ARTIST_ONDREJ));
        $this->approve($this->claim(ArtistFixture::ARTIST_ONDREJ, playerId: PlayerFixture::PLAYER_WITH_FAVORITES));
        $this->approve($this->claim(ArtistFixture::ARTIST_CLARA, playerId: PlayerFixture::PLAYER_WITH_FAVORITES));
        $waiting = $this->claim(ArtistFixture::ARTIST_ONDREJ, playerId: PlayerFixture::PLAYER_WITH_STRIPE);

        $this->bus()->dispatch(new MergeArtists(ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_CLARA, PlayerFixture::PLAYER_ADMIN));

        $maintainers = $this->connection()->fetchFirstColumn(
            'SELECT player_id FROM artist_maintainer WHERE artist_id = :artist ORDER BY player_id',
            ['artist' => ArtistFixture::ARTIST_CLARA],
        );
        self::assertSame([self::CLAIMER, PlayerFixture::PLAYER_WITH_FAVORITES], $maintainers);
        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM artist_maintainer WHERE artist_id = :artist', ['artist' => ArtistFixture::ARTIST_ONDREJ]));
        self::assertSame(ArtistFixture::ARTIST_CLARA, $this->claimRow($waiting)['artist_id']);
        self::assertSame(ArtistClaimStatus::Pending->value, $this->claimRow($waiting)['status']);
        // Decided claims stay as the record, about the survivor
        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM artist_claim WHERE artist_id = :artist', ['artist' => ArtistFixture::ARTIST_ONDREJ]));
        self::assertSame(4, $this->fetchInt('SELECT COUNT(*) FROM artist_claim WHERE artist_id = :artist', ['artist' => ArtistFixture::ARTIST_CLARA]));
    }

    public function testAPageSomebodyLooksAfterIsNotDeletedAsUnused(): void
    {
        $this->approve($this->claim(ArtistFixture::ARTIST_ONDREJ));

        $this->expectException(InvalidArtistChange::class);
        $this->bus()->dispatch(new DeleteArtist(ArtistFixture::ARTIST_ONDREJ, PlayerFixture::PLAYER_ADMIN));
    }

    public function testAPageAPlayerWaitsOnIsNotDeletedAsUnused(): void
    {
        $this->claim(ArtistFixture::ARTIST_ONDREJ);

        $this->expectException(InvalidArtistChange::class);
        $this->bus()->dispatch(new DeleteArtist(ArtistFixture::ARTIST_ONDREJ, PlayerFixture::PLAYER_ADMIN));
    }

    public function testTheHeaderLinkListsOnlyPagesThatExist(): void
    {
        $this->approve($this->claim(ArtistFixture::ARTIST_CLARA));
        $this->approve($this->claim(ArtistFixture::ARTIST_ONDREJ));

        $names = static fn (array $pages): array => array_map(static fn (\SpeedPuzzling\Web\Results\MaintainedArtistPage $page): string => $page->name, $pages);
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME, ArtistFixture::ARTIST_ONDREJ_NAME], $names($this->maintainers()->pagesOf(self::CLAIMER)));

        // Clara's only puzzle kept secret: her page does not exist for now
        $this->connection()->executeStatement(
            "UPDATE puzzle SET hide_image_until = '2099-01-01' WHERE id IN (SELECT puzzle_id FROM puzzle_artist WHERE artist_id = :artist)",
            ['artist' => ArtistFixture::ARTIST_CLARA],
        );

        self::assertSame([ArtistFixture::ARTIST_ONDREJ_NAME], $names($this->maintainers()->pagesOf(self::CLAIMER)));
    }

    private function claim(
        string $artistId,
        string $note = 'I painted the picture.',
        null|string $proofUrl = null,
        string $playerId = self::CLAIMER,
        null|string $claimId = null,
    ): string {
        $claimId ??= Uuid::uuid7()->toString();
        $this->bus()->dispatch(new ClaimArtist($claimId, $playerId, $artistId, $note, $proofUrl));

        return $claimId;
    }

    private function request(string $name, string $playerId = self::CLAIMER): string
    {
        $claimId = Uuid::uuid7()->toString();
        $this->bus()->dispatch(new RequestArtistPage($claimId, $playerId, $name, 'My puzzles come out next year.', null));

        return $claimId;
    }

    private function approve(string $claimId, null|string $note = null): void
    {
        $this->bus()->dispatch(new ApproveArtistClaim($claimId, PlayerFixture::PLAYER_ADMIN, $note));
    }

    private function editBio(string $editorId, string $bio): void
    {
        $this->bus()->dispatch(new EditArtistProfile(ArtistFixture::ARTIST_CLARA, $editorId, $bio, null, []));
    }

    private function expectRefusal(string $reason): void
    {
        $this->expectExceptionObject(new ArtistClaimRefused($reason));
    }

    /**
     * @return array<string, mixed>
     */
    private function claimRow(string $claimId): array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM artist_claim WHERE id = :id', ['id' => $claimId]);
        self::assertIsArray($row, 'No claim saved.');

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function artistRow(string $artistId): array
    {
        $row = $this->connection()->fetchAssociative('SELECT * FROM artist WHERE id = :id', ['id' => $artistId]);
        self::assertIsArray($row);

        return $row;
    }

    private function artistIdByName(string $name): false|string
    {
        $id = $this->connection()->fetchOne('SELECT id FROM artist WHERE name_key = :key', ['key' => ArtistName::key($name)]);
        assert($id === false || is_string($id));

        return $id;
    }

    private function countClaims(): int
    {
        return $this->fetchInt('SELECT COUNT(*) FROM artist_claim');
    }

    private function upload(string $content, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'artist_');
        assert(is_string($path));
        file_put_contents($path, $content);
        $this->files[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function maintainers(): GetArtistMaintainers
    {
        return self::getContainer()->get(GetArtistMaintainers::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function fetchInt(string $query, array $parameters = []): int
    {
        $value = self::getContainer()->get(Connection::class)->fetchOne($query, $parameters);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }
}

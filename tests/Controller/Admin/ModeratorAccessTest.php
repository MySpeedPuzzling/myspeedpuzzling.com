<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Query\GetModerators;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A community moderator reaches the puzzle review queues, a puzzle's direct edit and
 * its history, the time verification queue, and nothing else under /admin - least of
 * all the page that appoints moderators.
 */
final class ModeratorAccessTest extends WebTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function moderatorPages(): iterable
    {
        yield 'puzzle change requests' => ['/admin/puzzle-change-requests'];
        yield 'picture proposals' => ['/admin/puzzle-change-requests/pictures'];
        yield 'puzzle merge requests' => ['/admin/puzzle-merge-requests'];
        yield 'puzzle approvals' => ['/admin/puzzle-approvals'];
        yield 'puzzle approval detail' => ['/admin/puzzle-approvals/' . PuzzleFixture::PUZZLE_UNAPPROVED];
        yield 'puzzle merge request detail' => ['/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING];
        yield 'add puzzle' => ['/admin/puzzles/add'];
        yield 'puzzle edit' => ['/admin/puzzles/' . PuzzleFixture::PUZZLE_500_01 . '/edit'];
        yield 'puzzle history' => ['/admin/puzzles/' . PuzzleFixture::PUZZLE_500_01 . '/history'];
        yield 'time verification' => ['/admin/time-verification'];
        yield 'passed to the team' => ['/admin/escalations'];
        yield 'artists' => ['/admin/artists'];
        yield 'artist search' => ['/admin/artists?q=clara'];
        yield 'artist detail' => ['/admin/artists/' . ArtistFixture::ARTIST_CLARA];
        yield 'unknown barcodes' => ['/admin/unknown-barcodes'];
        yield 'unknown barcodes resolved' => ['/admin/unknown-barcodes?tab=resolved'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adminOnlyPages(): iterable
    {
        yield 'moderators' => ['/admin/moderators'];
        yield 'moderation' => ['/admin/moderation'];
        yield 'referrals' => ['/admin/referrals'];
        yield 'competition approvals' => ['/admin/competition-approvals'];
        yield 'email audit' => ['/admin/email-audit'];
        yield 'oauth2 requests' => ['/admin/oauth2-requests'];
        yield 'vouchers' => ['/admin/vouchers'];
        // Artist page claims are decided by admins only (docs/features/artists/README.md "P6") - not under ^/admin/artists
        yield 'artist claims' => ['/admin/artist-claims'];
    }

    #[DataProvider('moderatorPages')]
    public function testModeratorReachesThePuzzleReviewQueues(string $path): void
    {
        $browser = $this->signedInModerator();

        $browser->request('GET', $path);

        self::assertResponseIsSuccessful();
        // The colours of these pages, dark enough to read (_moderators.scss)
        self::assertSelectorExists('main.moderators-page');
    }

    public function testModeratorRenamesAnArtist(): void
    {
        $browser = $this->signedInModerator();

        $crawler = $browser->request('GET', '/admin/artists/' . ArtistFixture::ARTIST_CLARA);
        $form = $crawler->filter('form[action$="/rename"]')->form(['name' => 'Clara Brushwood-Lee']);
        $browser->submit($form);

        self::assertResponseRedirects('/admin/artists/' . ArtistFixture::ARTIST_CLARA);
        $artist = $browser->getContainer()->get(ArtistRepository::class)->get(ArtistFixture::ARTIST_CLARA);
        self::assertSame('Clara Brushwood-Lee', $artist->name);
    }

    public function testModeratorGivesAnArtistOtherNamesAndThePagesFindIt(): void
    {
        $browser = $this->signedInModerator();

        $crawler = $browser->request('GET', '/admin/artists/' . ArtistFixture::ARTIST_CLARA);
        $token = $crawler->filter('[data-artist-other-names-card] input[name="_token"]')->attr('value');
        $browser->request('POST', '/admin/artists/' . ArtistFixture::ARTIST_CLARA . '/other-names', [
            '_token' => $token,
            'otherNames' => ['Tom Shifter Wood', ''],
        ]);

        self::assertResponseRedirects('/admin/artists/' . ArtistFixture::ARTIST_CLARA);
        $crawler = $browser->followRedirect();
        self::assertSame('Tom Shifter Wood', $crawler->filter('[data-artist-other-names-card] input[name="otherNames[]"]')->attr('value'));

        // The public page says so, the list's search finds it by that name
        $crawler = $browser->request('GET', '/en/puzzle/artist/' . ArtistFixture::ARTIST_CLARA_SLUG);
        self::assertStringContainsString('Tom Shifter Wood', $crawler->filter('[data-artist-other-names]')->text());
        self::assertStringContainsString('"alternateName"', (string) $browser->getResponse()->getContent());

        $crawler = $browser->request('GET', '/en/puzzle/artists?q=shifter');
        self::assertSame(['/en/puzzle/artist/' . ArtistFixture::ARTIST_CLARA_SLUG], $crawler->filter('[data-artist-entry]:not([hidden]) a')->extract(['href']));
    }

    public function testAPlayerIsForbiddenTheArtistTools(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/admin/artists');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $browser->request('POST', '/admin/artists/' . ArtistFixture::ARTIST_ONDREJ . '/delete');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testModeratorDecidesARequestAndIsCreditedAsReviewer(): void
    {
        $browser = $this->signedInModerator();

        $browser->request('GET', '/admin/puzzle-change-requests/' . PuzzleReportFixture::CHANGE_REQUEST_PENDING);
        self::assertResponseIsSuccessful();

        $browser->request('POST', '/admin/puzzle-change-requests/' . PuzzleReportFixture::CHANGE_REQUEST_PENDING . '/reject', [
            'rejection_reason' => 'Not the same edition',
        ]);
        self::assertResponseRedirects('/admin/puzzle-change-requests');

        $changeRequest = $browser->getContainer()->get(PuzzleChangeRequestRepository::class)->get(PuzzleReportFixture::CHANGE_REQUEST_PENDING);
        self::assertSame(PuzzleReportStatus::Rejected, $changeRequest->status);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $changeRequest->reviewedBy?->id->toString());
    }

    #[DataProvider('adminOnlyPages')]
    public function testModeratorIsForbiddenEverywhereElseInAdmin(string $path): void
    {
        $browser = $this->signedInModerator();

        $browser->request('GET', $path);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testModeratorCannotAppointModerators(): void
    {
        $browser = $this->signedInModerator();

        $browser->request('POST', '/admin/moderators', [
            'add_moderators_form' => ['players' => PlayerFixture::PLAYER_PRIVATE],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertCount(1, $browser->getContainer()->get(GetModerators::class)->all());
    }

    public function testModeratorCannotRevokeModerators(): void
    {
        $browser = $this->signedInModerator();

        $browser->request('POST', '/admin/moderators/' . PlayerFixture::PLAYER_REGULAR . '/revoke');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertCount(1, $browser->getContainer()->get(GetModerators::class)->all());
    }

    public function testModeratorSeesTheRoleNotification(): void
    {
        $browser = $this->signedInModerator();

        $browser->request('GET', '/en/notifications');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'You are now a community moderator');
    }

    public function testModeratorSeesOnlyTheReviewQueuesInTheMenu(): void
    {
        $browser = $this->signedInModerator();

        $crawler = $browser->request('GET', '/admin/puzzle-change-requests');

        // The phones' menu and the shield of the computer's top bar
        foreach (['header .dropdown-menu', '#desk-shield'] as $menu) {
            foreach (['puzzle-merge-requests', 'puzzle-approvals', 'time-verification', 'artists'] as $queue) {
                self::assertCount(1, $crawler->filter($menu . ' a[href="/admin/' . $queue . '"]'), $menu . ': ' . $queue);
            }
        }

        self::assertCount(0, $crawler->filter('a[href="/admin/box-text-mismatches"]'));
        self::assertCount(0, $crawler->filter('a[href="/admin/moderators"]'));
        self::assertCount(0, $crawler->filter('a[href="/admin/vouchers"]'));
    }

    public function testAdminInvitesAModeratorWhoAcceptsAndIsRevokedLater(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/admin/moderators');
        self::assertResponseIsSuccessful();

        $browser->submitForm('Send invitation', [
            'add_moderators_form[players]' => PlayerFixture::PLAYER_REGULAR . ',' . PlayerFixture::PLAYER_PRIVATE,
        ]);
        self::assertResponseRedirects('/admin/moderators');

        // An invitation is not the role: nobody is a moderator before agreeing to the guide
        self::assertCount(0, $browser->getContainer()->get(GetModerators::class)->all());
        $crawler = $browser->followRedirect();
        self::assertCount(2, $crawler->filter('form[action*="/admin/moderator-invitations/"][action$="/withdraw"]'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/moderator-guide');
        self::assertResponseIsSuccessful();
        $browser->submitForm('Accept and become a moderator', ['accept_moderator_invitation_form[pledge]' => '1']);
        self::assertResponseRedirects('/en/moderator-guide#tools');

        $moderators = $browser->getContainer()->get(GetModerators::class)->all();
        self::assertCount(1, $moderators);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $moderators[0]->playerId);
        self::assertNotNull($moderators[0]->agreedAt);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/moderators');
        $browser->submit($crawler->filter('form[action$="/' . PlayerFixture::PLAYER_REGULAR . '/revoke"]')->form());
        self::assertResponseRedirects('/admin/moderators');

        self::assertCount(0, $browser->getContainer()->get(GetModerators::class)->all());
    }

    public function testAPrivateModeratorKeepsTheNameButShowsNeitherPhotoNorCountry(): void
    {
        $browser = self::createClient();
        $database = $browser->getContainer()->get(Connection::class);
        $database->executeStatement(
            "UPDATE player SET avatar = 'avatars/walk.jpg', country = 'cz' WHERE id IN (:private, :open)",
            ['private' => PlayerFixture::PLAYER_PRIVATE, 'open' => PlayerFixture::PLAYER_REGULAR],
        );
        $bus = $browser->getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_PRIVATE));
        $bus->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_REGULAR));
        $name = $database->fetchOne('SELECT name FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        self::assertIsString($name);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/moderators');

        $private = $crawler->filter('.happened-rows a.player-line[href$="/' . PlayerFixture::PLAYER_PRIVATE . '"]');
        self::assertCount(1, $private);
        self::assertStringContainsString($name, $private->text());
        self::assertCount(1, $private->filter('.lb-avatar-private'));
        self::assertCount(0, $private->filter('img, .fi'));

        $open = $crawler->filter('.happened-rows a.player-line[href$="/' . PlayerFixture::PLAYER_REGULAR . '"]');
        self::assertCount(1, $open->filter('img'));
        self::assertCount(1, $open->filter('.fi'));
    }

    public function testEmptySelectionIsRejected(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/admin/moderators');
        $browser->submitForm('Send invitation', ['add_moderators_form[players]' => '']);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testModeratorApprovesANewPuzzleAndIsCreditedAsApprover(): void
    {
        $browser = $this->signedInModerator();

        $crawler = $browser->request('GET', '/admin/puzzle-approvals/' . PuzzleFixture::PUZZLE_UNAPPROVED);
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Approve puzzle')->form([
            'approve_puzzle_form[names][name]' => 'Puzzle 20 corrected',
            'approve_puzzle_form[brandChoice]' => 'approve',
        ]);
        $browser->submit($form);
        self::assertResponseRedirects('/admin/puzzle-approvals');

        $puzzle = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_UNAPPROVED);
        self::assertTrue($puzzle->approved);
        self::assertSame('Puzzle 20 corrected', $puzzle->name);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $puzzle->approvedBy?->id->toString());
    }

    public function testMergeFromTheApprovalQueueOpensTheMergeReview(): void
    {
        $browser = $this->signedInModerator();

        $crawler = $browser->request('GET', '/admin/puzzle-approvals/' . PuzzleFixture::PUZZLE_UNAPPROVED);
        $form = $crawler->filter('form[action$="/merge"]')->last()->form([
            'target_puzzle' => 'https://myspeedpuzzling.com/en/puzzle/' . PuzzleFixture::PUZZLE_1000_01,
            'name_language' => 'cs',
        ]);
        $browser->submit($form);

        self::assertResponseRedirects();
        $location = (string) $browser->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/admin/puzzle-merge-requests/', $location);

        // The moderator said the new puzzle's name is Czech
        $mergeRequestId = substr((string) parse_url($location, PHP_URL_PATH), strlen('/admin/puzzle-merge-requests/'));
        $mergeRequest = $browser->getContainer()->get(PuzzleMergeRequestRepository::class)->get($mergeRequestId);
        self::assertSame([PuzzleFixture::PUZZLE_UNAPPROVED => 'cs'], $mergeRequest->reportedNameLanguages);

        $browser->followRedirect();
        self::assertResponseIsSuccessful();
        // The review posts back to its own address - the way back to the approval queue rides along
        self::assertSelectorExists('form[data-controller~="merge-review"][action*="return=/admin/puzzle-approvals"]');
    }

    private function signedInModerator(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }
}

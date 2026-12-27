<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Gallery;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Message\ShareGalleryWith;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Galleries G3 end to end (docs/features/galleries.md §10.3 G3): choosing people ("Who can see it", the private owner's
 * "won't see it" + "Add to my list"), "Shared with you", the profile's galleries row and `player_galleries`, "Show these
 * photos to others?", "Report gallery" (the proof, never the token), the moderators' hide and "Block this player".
 *
 * John (PLAYER_REGULAR, public) tracked TIME_06/07/08; Jane (PLAYER_PRIVATE) is private with Michael
 * (PLAYER_WITH_FAVORITES) on her allow list; Sarah (PLAYER_WITH_STRIPE) is a member.
 */
final class GallerySharingFlowTest extends WebTestCase
{
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string JANE = PlayerFixture::PLAYER_PRIVATE;
    private const string MICHAEL = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string SARAH = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;

    public function testChosenPeopleFindTheAlbumAndNobodyElseDoes(): void
    {
        $browser = $this->browser();
        $this->photo(PuzzleSolvingTimeFixture::TIME_08, 'eight', true);
        $album = $this->create(self::JOHN, 'For my friends', GalleryVisibility::OnlyMe, [PuzzleSolvingTimeFixture::TIME_08]);

        // The owner switches to Chosen people: on to choosing them
        TestingLogin::asPlayer($browser, self::JOHN);
        $manage = $this->page($browser, '/en/my-galleries/' . $album);
        $browser->submit($manage->filter('[data-testid="my-gallery-to-chosen"]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/my-galleries/' . $album . '/people', $browser->getResponse()->headers->get('Location'));
        $sharing = $browser->followRedirect();
        self::assertNoStore($browser);
        self::assertCount(1, $sharing->filter('[data-testid="gallery-sharing-empty"]'));
        $ownLabels = fn (): array => [
            trim($this->page($browser, '/en/my-galleries')->filter('[data-testid="my-galleries-gallery"] .label-pill')->text()),
            trim($this->page($browser, '/en/player-profile/' . self::JOHN . '/galleries')->filter('[data-testid="gallery-card"] .label-pill')->text()),
            trim($this->page($browser, '/en/player-profile/' . self::JOHN)->filter('[data-testid="profile-gallery-sharing"]')->text()),
        ];
        self::assertSame(array_fill(0, 3, 'Shared with nobody yet'), $ownLabels(), 'nobody chosen yet');

        // Add Michael with the player picker
        $form = $sharing->filter('[data-testid="gallery-sharing-submit"]')->form();
        $form['share_collection_form[players]'] = self::MICHAEL;
        $browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        $sharing = $browser->followRedirect();
        self::assertCount(1, $sharing->filter('[data-testid="gallery-sharing-person"]'));
        self::assertCount(0, $sharing->filter('[data-testid="gallery-sharing-wont-see"]'), 'A public owner: everybody chosen opens it');
        $token = $this->shareToken($album);
        $sharingPage = (string) $browser->getResponse()->getContent();
        self::assertSame(array_fill(0, 3, 'Shared with 1'), $ownLabels());
        self::assertStringNotContainsString($token, $sharingPage, 'The token is nowhere on the owner\'s pages but the link');

        // Michael: "Shared with you", the gallery page, the owner's profile row - never kept by a shared cache
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $mine = $this->page($browser, '/en/my-galleries');
        $shared = $mine->filter('[data-testid="my-galleries-shared-with-you"] [data-testid="gallery-card"]');
        self::assertCount(1, $shared);
        self::assertSame('/en/gallery/' . $token, $shared->attr('href'));
        self::assertSame('false', $shared->attr('data-turbo'));
        self::assertCount(0, $shared->filter('.label-pill'), 'how many others were chosen is the owner\'s to know');
        foreach (['', '/galleries'] as $page) {
            $card = $this->page($browser, '/en/player-profile/' . self::JOHN . $page)->filter('[data-testid="profile-gallery"], [data-testid="gallery-card"]');
            self::assertCount(1, $card);
            self::assertDoesNotMatchRegularExpression('/Shared with/', $card->text());
        }
        $this->page($browser, '/en/my-galleries');
        self::assertNoStore($browser);
        $this->page($browser, '/en/gallery/' . $token);
        self::assertStringContainsString('players/' . self::JOHN . '/eight-cover.jpg', (string) $browser->getResponse()->getContent());
        $profile = $this->page($browser, '/en/player-profile/' . self::JOHN);
        self::assertSame(['For my friends'], $profile->filter('[data-testid="profile-gallery-title"]')->each(static fn (Crawler $title): string => trim($title->text())));
        self::assertNoStore($browser);
        $all = $this->page($browser, '/en/player-profile/' . self::JOHN . '/galleries');
        self::assertCount(1, $all->filter('[data-testid="gallery-card"]'));

        // A guest and somebody not chosen: nothing - the one 404 and no row
        foreach ([null, self::ADMIN] as $viewer) {
            $this->as($browser, $viewer);
            $browser->request('GET', '/en/gallery/' . $token);
            self::assertResponseStatusCodeSame(404);
            $profile = $this->page($browser, '/en/player-profile/' . self::JOHN);
            self::assertCount(0, $profile->filter('[data-testid="profile-galleries"]'), ($viewer ?? 'guest') . ': no row');
            $mine = $viewer === null ? null : $this->page($browser, '/en/my-galleries');
            self::assertCount(0, $mine?->filter('[data-testid="my-galleries-shared-with-you"]') ?? new Crawler(), 'Not shared with them');
        }

        // A block either way outranks the choice: the gallery, the row and "Shared with you" are gone
        foreach ([[self::MICHAEL, self::JOHN], [self::JOHN, self::MICHAEL]] as [$blocker, $blocked]) {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new BlockUser($blocker, $blocked));
            TestingLogin::asPlayer($browser, self::MICHAEL);
            $browser->request('GET', '/en/gallery/' . $token);
            self::assertResponseStatusCodeSame(404, $blocker . ' blocked ' . $blocked);
            self::assertCount(0, $this->page($browser, '/en/my-galleries')->filter('[data-testid="my-galleries-shared-with-you"]'));
            $browser->request('GET', '/en/player-profile/' . self::JOHN);

            if ($browser->getResponse()->getStatusCode() === 200) {
                self::assertStringNotContainsString('For my friends', (string) $browser->getResponse()->getContent());
            } else {
                self::assertResponseStatusCodeSame(404);
            }

            $this->connection()->executeStatement('DELETE FROM user_block WHERE blocker_id = :blocker', ['blocker' => $blocker]);
        }

        // Removed from the list: gone
        TestingLogin::asPlayer($browser, self::JOHN);
        $sharing = $this->page($browser, '/en/my-galleries/' . $album . '/people');
        $browser->submit($sharing->filter('[data-testid="gallery-sharing-remove"]')->form());
        self::assertResponseStatusCodeSame(303);
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAPrivateOwnerSeesWhoWillNotSeeItAndAddsThemToHerList(): void
    {
        $browser = $this->browser();
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::SARAH]);
        $album = $this->create(self::SARAH, 'Sarah\'s', GalleryVisibility::Chosen);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ShareGalleryWith($album, self::SARAH, self::JOHN));
        $token = $this->shareToken($album);

        // Chosen, not on her list: the page says so - nothing is unmasked behind her back
        TestingLogin::asPlayer($browser, self::JOHN);
        $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, self::SARAH);
        $sharing = $this->page($browser, '/en/my-galleries/' . $album . '/people');
        self::assertSame(['gallery-sharing-private-profile'], $sharing->filter('.notice')->extract(['data-testid']));
        self::assertStringContainsString('John Doe won’t see it', $sharing->filter('[data-testid="gallery-sharing-wont-see"]')->text());
        $browser->submit($sharing->filter('[data-testid="gallery-sharing-allow"]')->form());
        self::assertResponseStatusCodeSame(303);
        $sharing = $browser->followRedirect();
        self::assertCount(0, $sharing->filter('[data-testid="gallery-sharing-wont-see"]'));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM private_profile_viewer WHERE owner_id = :owner AND viewer_id = :viewer', ['owner' => self::SARAH, 'viewer' => self::JOHN]));

        TestingLogin::asPlayer($browser, self::JOHN);
        $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseIsSuccessful();
        self::assertNoStore($browser);
    }

    /**
     * Chosen by her code, private to the owner: the row says "Hidden Puzzler" and leads nowhere
     */
    public function testAHiddenPlayersRowLeadsNowhere(): void
    {
        $browser = $this->browser();
        $this->connection()->executeStatement("UPDATE player SET avatar = 'avatars/jane.jpg', country = 'gb' WHERE id = :id", ['id' => self::JANE]);
        $album = $this->create(self::JOHN, 'For two', GalleryVisibility::Chosen);

        foreach ([self::JANE, self::MICHAEL] as $chosen) {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new ShareGalleryWith($album, self::JOHN, $chosen));
        }

        TestingLogin::asPlayer($browser, self::JOHN);
        $people = $this->page($browser, '/en/my-galleries/' . $album . '/people')->filter('[data-testid="gallery-sharing-person"]');
        self::assertCount(2, $people);
        $row = $people->reduce(static fn (Crawler $person): bool => $person->filter('[data-testid="gallery-sharing-masked"]')->count() === 1);
        self::assertCount(1, $row);
        self::assertSame('Hidden Puzzler', trim($row->filter('[data-testid="gallery-sharing-masked"]')->text()));
        self::assertCount(0, $row->filter('a, .fi, [data-player-card]'));

        // Her id stands only in the owner's own forms
        $shown = (string) preg_replace('~<form\b.*?</form>~s', '', $row->html());

        foreach (['Jane Smith', 'jane.jpg', self::JANE] as $needle) {
            self::assertStringNotContainsString($needle, $shown);
        }

        // Somebody public is a link to the profile
        self::assertCount(1, $people->filter('a[href="/en/player-profile/' . self::MICHAEL . '"]'));
    }

    public function testTheProfileRowFollowsTheProfilesGates(): void
    {
        $browser = $this->browser();
        $this->photo(PuzzleSolvingTimeFixture::TIME_08, 'eight', true);
        $this->create(self::JOHN, 'On John\'s profile', GalleryVisibility::Profile, [PuzzleSolvingTimeFixture::TIME_08]);
        $janesTime = $this->ownFinishOf(self::JANE);
        $this->photo($janesTime, 'jane', true);
        $this->create(self::JANE, 'On Jane\'s profile', GalleryVisibility::Profile, [$janesTime]);

        // A public owner's row: for everybody, guests included; See all
        $this->as($browser, null);
        $profile = $this->page($browser, '/en/player-profile/' . self::JOHN);
        self::assertSame(['On John\'s profile'], $profile->filter('[data-testid="profile-gallery-title"]')->each(static fn (Crawler $title): string => trim($title->text())));
        self::assertSame('false', $profile->filter('[data-testid="profile-gallery"]')->attr('data-turbo'));
        $all = $this->page($browser, '/en/player-profile/' . self::JOHN . '/galleries');
        self::assertCount(1, $all->filter('[data-testid="gallery-card"]'));
        self::assertSame('noindex, follow', $browser->getResponse()->headers->get('X-Robots-Tag'));

        // A private owner's: her allow list only; strangers get no row and `player_galleries` 404s like her photos
        foreach ([null, self::ADMIN] as $viewer) {
            $this->as($browser, $viewer);
            $browser->request('GET', '/en/player-profile/' . self::JANE);
            self::assertStringNotContainsString('On Jane', (string) $browser->getResponse()->getContent());
            $browser->request('GET', '/en/player-profile/' . self::JANE . '/galleries');
            self::assertResponseStatusCodeSame(404);
        }

        TestingLogin::asPlayer($browser, self::MICHAEL);
        $profile = $this->page($browser, '/en/player-profile/' . self::JANE);
        self::assertSame(['On Jane\'s profile'], $profile->filter('[data-testid="profile-gallery-title"]')->each(static fn (Crawler $title): string => trim($title->text())));

        // Her own profile: her row with New gallery / My galleries, though her photo row stays hidden for her
        TestingLogin::asPlayer($browser, self::JANE);
        $profile = $this->page($browser, '/en/player-profile/' . self::JANE);
        self::assertCount(1, $profile->filter('[data-testid="profile-galleries-new"]'));
        self::assertCount(1, $profile->filter('[data-testid="profile-gallery"]'));

        // Without one there is no row, for the owner neither: sharing a gallery starts at the photos and in My galleries
        TestingLogin::asPlayer($browser, self::SARAH);
        $profile = $this->page($browser, '/en/player-profile/' . self::SARAH);
        self::assertCount(0, $profile->filter('[data-testid="profile-galleries"]'));
        TestingLogin::asPlayer($browser, self::JOHN);
        self::assertCount(0, $this->page($browser, '/en/player-profile/' . self::SARAH)->filter('[data-testid="profile-galleries"]'));
    }

    /**
     * §10.3 G3 walk: "prompt with 2 private + 1 teammate-tracked result" - Jane's own two (switch off) are counted and
     * switched, John's pair result with her is explained only
     */
    public function testSharingAnAlbumWithPrivateFinishesAsksToShowThem(): void
    {
        $browser = $this->browser();
        $janes = $this->ownFinishesOf(self::JANE);
        self::assertGreaterThanOrEqual(2, count($janes));
        [$first, $second] = $janes;
        $this->photo($first, 'first', false);
        $this->photo($second, 'second', false);
        $this->photo(PuzzleSolvingTimeFixture::TIME_12, 'pair', false);
        $album = $this->create(self::JANE, 'Ours', GalleryVisibility::OnlyMe, [$first, $second, PuzzleSolvingTimeFixture::TIME_12]);

        TestingLogin::asPlayer($browser, self::JANE);
        $manage = $this->page($browser, '/en/my-galleries/' . $album);
        self::assertCount(0, $manage->filter('[data-testid="my-gallery-show-photos-dialog"]'), 'Only me: nothing to ask');
        $browser->submit($manage->filter('[data-testid="my-gallery-to-profile"]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/my-galleries/' . $album . '?prompt=1', $browser->getResponse()->headers->get('Location'));
        $manage = $browser->followRedirect();
        $dialog = $manage->filter('[data-testid="my-gallery-show-photos-dialog"]');
        self::assertSame('autoshow-modal', $dialog->attr('data-controller'), 'It opens at once');
        self::assertSame('2 photos · 2 finishes', trim($dialog->filter('[data-testid="gallery-show-photos-counts"]')->text()));
        self::assertCount(1, $dialog->filter('[data-testid="gallery-show-photos-others"]'));
        self::assertStringContainsString('2 photos are only yours', $manage->filter('[data-testid="my-gallery-readiness"]')->text());

        // Keep them only mine: nothing written
        $browser->submit($dialog->filter('[data-testid="gallery-show-photos-keep"]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM result_media WHERE puzzle_solving_time_id IN (:a, :b, :c)', ['a' => $first, 'b' => $second, 'c' => PuzzleSolvingTimeFixture::TIME_12]));

        // The owner's bar on the gallery page counts them too
        $page = $this->page($browser, '/en/gallery/' . $this->shareToken($album));
        self::assertStringContainsString('2 photos are only yours', $page->filter('[data-testid="gallery-owner-readiness"]')->text());

        // Show them: only her own two
        $manage = $this->page($browser, '/en/my-galleries/' . $album);
        $browser->submit($manage->filter('[data-testid="my-gallery-show-photos-dialog"] [data-testid="gallery-show-photos-show"]')->form());
        self::assertResponseStatusCodeSame(303);
        $manage = $browser->followRedirect();
        self::assertStringContainsString('2 finishes now show their photos to others.', (string) $browser->getResponse()->getContent());
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM result_media WHERE photos_public AND puzzle_solving_time_id IN (:a, :b)', ['a' => $first, 'b' => $second]));
        self::assertFalse($this->connection()->fetchOne('SELECT 1 FROM result_media WHERE puzzle_solving_time_id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_12]), 'John\'s switch stays John\'s');
        self::assertCount(0, $manage->filter('[data-testid="my-gallery-readiness"]'));
    }

    /**
     * "Add to gallery" in the page's modal (`Turbo-Frame: modal-frame`): a private finish into a shared album turns the
     * modal into "Show these photos to others?"; its answer through the frame closes the modal and refreshes the page
     */
    public function testAddingAPrivateFinishInTheModalTurnsItIntoThePrompt(): void
    {
        $browser = $this->browser();
        [$first] = $this->ownFinishesOf(self::JANE);
        $this->photo($first, 'first', false);
        $album = $this->create(self::JANE, 'Shared already', GalleryVisibility::Profile);

        TestingLogin::asPlayer($browser, self::JANE);
        $token = (string) $this->page($browser, '/en/my-galleries/' . $album)->filter('[data-testid="my-gallery-delete"]')->closest('form')?->filter('input[name="_token"]')->attr('value');
        $frame = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html'];

        $prompt = $browser->request('POST', '/en/my-galleries/' . $album . '/add', ['_token' => $token, 'results' => [$first]], server: $frame);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $prompt->filter('turbo-frame#modal-frame [data-testid="gallery-show-photos"]'), 'The modal turned into the prompt');
        self::assertSame('1 photo · 1 finish', trim($prompt->filter('[data-testid="gallery-show-photos-counts"]')->text()));
        self::assertSame('modal-frame', $prompt->filter('[data-testid="gallery-show-photos-show"]')->closest('form')?->attr('data-turbo-frame'));

        $browser->request('POST', '/en/my-galleries/' . $album . '/show-photos', ['_token' => $token, 'decision' => 'show'], server: $frame);
        self::assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<turbo-stream action="update" target="modal-frame">', $stream, 'The modal closes');
        self::assertStringContainsString('<turbo-stream action="refresh">', $stream, 'The page refreshes with the flash');
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM result_media WHERE photos_public AND puzzle_solving_time_id = :id', ['id' => $first]));

        // Nothing left to ask: the same add in the modal closes it as before
        $browser->request('POST', '/en/my-galleries/' . $album . '/add', ['_token' => $token, 'results' => [$first]], server: $frame);
        self::assertStringContainsString('<turbo-stream action="refresh">', (string) $browser->getResponse()->getContent());
    }

    public function testAGalleryIsReportedWithItsProofAndModeratorsHideIt(): void
    {
        $browser = $this->browser();
        $this->photo(PuzzleSolvingTimeFixture::TIME_08, 'eight', true);
        $album = $this->create(self::JOHN, 'Reported words', GalleryVisibility::Link, [PuzzleSolvingTimeFixture::TIME_08]);
        $token = $this->shareToken($album);

        // A guest: "Report gallery" goes to sign in and comes back to the report - never to the token page
        $this->as($browser, null);
        $page = $this->page($browser, '/en/gallery/' . $token);
        $report = (string) $page->filter('[data-testid="gallery-report"]')->attr('href');
        self::assertStringStartsWith('/login', $report);
        self::assertStringNotContainsString($token, $report);
        self::assertStringContainsString('return=/en/report/gallery/' . $album, rawurldecode($report));
        self::assertCount(0, $page->filter('[data-testid="gallery-block"]'));

        // Signed in: the report URL carries the proof; without it (or with a made-up one) the form is not there
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $page = $this->page($browser, '/en/gallery/' . $token);
        $reportUrl = (string) $page->filter('[data-testid="gallery-report"]')->attr('href');
        self::assertMatchesRegularExpression('~^/en/report/gallery/' . $album . '\?proof=[0-9a-f]{16}$~', $reportUrl);
        self::assertStringNotContainsString($token, $reportUrl);
        $browser->request('GET', '/en/report/gallery/' . $album);
        self::assertResponseStatusCodeSame(404);
        $refused = $browser->request('GET', '/en/report/gallery/' . $album . '?proof=0123456789abcdef');
        self::assertResponseStatusCodeSame(404);
        self::assertCount(0, $refused->filter('[data-testid="content-report-form"]'), 'Nothing of the form before the check');

        $form = $this->page($browser, $reportUrl)->filter('[data-testid="content-report-form"]');
        self::assertCount(0, $form->filter('input[value="inappropriate_photo"]'), 'A gallery\'s words; its photos are reported as results');
        $submit = $form->form();
        $submit['content_report_form[reason]'] = 'offensive';
        $browser->submit($submit);
        self::assertResponseStatusCodeSame(302);
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM content_report WHERE subject_type = 'gallery' AND subject_id = :id", ['id' => $album]));

        // The admin: the report with "Hide gallery"
        TestingLogin::asPlayer($browser, self::ADMIN);
        $dashboard = $this->page($browser, '/admin/moderation');
        $hide = $dashboard->filter('[data-testid="hide-gallery"]');
        self::assertCount(1, $hide);
        self::assertStringContainsString('Reported words', $dashboard->filter('[data-testid="content-reports"]')->text());
        $browser->submit($hide->form());
        self::assertResponseStatusCodeSame(302);

        // Hidden: the one 404 for others, a banner for the owner
        foreach ([null, self::MICHAEL] as $viewer) {
            $this->as($browser, $viewer);
            $browser->request('GET', '/en/gallery/' . $token);
            self::assertResponseStatusCodeSame(404);
        }

        TestingLogin::asPlayer($browser, self::JOHN);
        $page = $this->page($browser, '/en/gallery/' . $token);
        self::assertSame(['gallery-hidden-banner'], $page->filter('.notice')->extract(['data-testid']));
        self::assertCount(0, $page->filter('[data-testid="gallery-owner-bar"]'), 'The notice says that only the owner sees it, and has Manage');
        $manage = $this->page($browser, '/en/my-galleries/' . $album);
        self::assertSame(['my-gallery-hidden'], $manage->filter('.notice')->extract(['data-testid']));
        // Nothing to share while it is hidden, but whoever had shared it can stop
        self::assertCount(0, $manage->filter('[data-testid="my-gallery-sharing"]'));
        self::assertCount(1, $manage->filter('[data-testid="my-gallery-stop"]'));
        self::assertStringContainsString('feedback', (string) $manage->filter('[data-testid="gallery-hidden-write"]')->attr('href'));
        self::assertStringNotContainsString($token, $manage->html());
        self::assertStringNotContainsString($token, (string) $page->filter('[data-testid="gallery-hidden-write"]')->attr('href'), 'The report of a problem never carries the link');

        // Shown again by the admin
        TestingLogin::asPlayer($browser, self::ADMIN);
        $browser->submit($this->page($browser, '/admin/moderation')->filter('[data-testid="show-gallery-again"]')->form());
        $this->as($browser, null);
        $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseIsSuccessful();

        // Hidden once more, and the owner stops sharing: it stays theirs also when moderators show it again
        $this->connection()->executeStatement('UPDATE gallery SET hidden_by_moderators_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $album]);
        TestingLogin::asPlayer($browser, self::JOHN);
        $browser->submit($this->page($browser, '/en/my-galleries/' . $album)->filter('[data-testid="my-gallery-stop"]')->form());
        self::assertResponseRedirects();
        self::assertCount(0, $this->page($browser, '/en/my-galleries/' . $album)->filter('[data-testid="my-gallery-stop"], [data-testid="my-gallery-share"]'));
        $this->connection()->executeStatement('UPDATE gallery SET hidden_by_moderators_at = NULL WHERE id = :id', ['id' => $album]);
        $this->as($browser, null);
        $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Leaving "Anyone with the link" asks "Stop sharing?" only when the link stops: always for Chosen people, for the
     * profile only of a private owner - a public owner's album opens for everybody there, the old link too
     */
    public function testLeavingTheLinkAsksToStopItOnlyWhenTheLinkStops(): void
    {
        $browser = $this->browser();

        foreach ([self::JOHN => false, self::JANE => true] as $owner => $profileStopsTheLink) {
            $album = $this->create($owner, 'Linked', GalleryVisibility::Link);
            $this->as($browser, $owner);
            $manage = $this->page($browser, '/en/my-galleries/' . $album);
            $confirmOf = static fn (string $testid): null|string => $manage->filter('[data-testid="' . $testid . '"]')->ancestors()->first()->attr('data-turbo-confirm');

            self::assertNotNull($confirmOf('my-gallery-to-chosen'), "{$owner}: Chosen people end the link");
            self::assertSame($profileStopsTheLink, $confirmOf('my-gallery-to-profile') !== null, "{$owner}: the profile");
        }
    }

    public function testBlockThisPlayerBlocksTheOwnerOnlyFromWhatTheViewerSees(): void
    {
        $browser = $this->browser();
        $this->photo(PuzzleSolvingTimeFixture::TIME_08, 'eight', true);
        $album = $this->create(self::JOHN, 'Block me', GalleryVisibility::Link, [PuzzleSolvingTimeFixture::TIME_08]);
        $token = $this->shareToken($album);

        TestingLogin::asPlayer($browser, self::MICHAEL);
        $page = $this->page($browser, '/en/gallery/' . $token);
        $form = $page->filter('[data-testid="gallery-block"]')->closest('form');
        self::assertNotNull($form);
        $csrf = (string) $form->filter('input[name="_token"]')->attr('value');

        // A bare uuid (no proof) never blocks anybody - the blocklist page would name the owner
        $browser->request('POST', '/en/block/gallery/' . $album, ['_token' => $csrf]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM user_block WHERE blocker_id = :me', ['me' => self::MICHAEL]));

        $browser->submit($page->filter('[data-testid="gallery-block"]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/', $browser->getResponse()->headers->get('Location'), 'Home - never back to a token page');
        self::assertSame(self::JOHN, $this->connection()->fetchOne('SELECT blocked_id FROM user_block WHERE blocker_id = :me', ['me' => self::MICHAEL]));
        $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @param list<string> $resultIds
     */
    private function create(string $ownerId, string $title, GalleryVisibility $visibility, array $resultIds = []): string
    {
        $galleryId = Uuid::uuid7()->toString();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateGallery($galleryId, $ownerId, $title, null, $visibility, privateOwnerConfirmed: true, resultIds: $resultIds));

        return $galleryId;
    }

    private function shareToken(string $galleryId): string
    {
        $token = $this->connection()->fetchOne('SELECT share_token FROM gallery WHERE id = :id', ['id' => $galleryId]);
        self::assertIsString($token);

        return $token;
    }

    private function ownFinishOf(string $playerId): string
    {
        return $this->ownFinishesOf($playerId)[0];
    }

    /**
     * @return list<string>
     */
    private function ownFinishesOf(string $playerId): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection()->fetchFirstColumn(
            "SELECT id FROM puzzle_solving_time WHERE player_id = :id AND team IS NULL AND suspicious = false AND created_via IS DISTINCT FROM 'event_import' ORDER BY id",
            ['id' => $playerId],
        );

        return $ids;
    }

    private function photo(string $timeId, string $prefix, bool $public): void
    {
        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/' . self::JOHN . '/' . $prefix . '-cover.jpg', 'id' => $timeId]);

        if ($public) {
            $this->connection()->executeStatement(
                'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true',
                ['id' => $timeId],
            );
        } else {
            $this->connection()->executeStatement('DELETE FROM result_media WHERE puzzle_solving_time_id = :id', ['id' => $timeId]);
        }
    }

    /**
     * @param array<string, string> $parameters
     */
    private function rowCount(string $query, array $parameters): int
    {
        $count = $this->connection()->fetchOne($query, $parameters);
        self::assertTrue(is_int($count) || is_string($count));

        return (int) $count;
    }

    private function page(KernelBrowser $browser, string $url): Crawler
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return $crawler;
    }

    private function as(KernelBrowser $browser, null|string $viewer): void
    {
        $browser->getCookieJar()->clear();

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }
    }

    private static function assertNoStore(KernelBrowser $browser): void
    {
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

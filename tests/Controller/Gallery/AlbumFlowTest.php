<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Gallery;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\CreateGallery;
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
 * Albums end to end (docs/features/galleries.md §10.3 G2 acceptance): My galleries, New gallery, "Add to gallery",
 * the picker, the owner's page (order, cover, remove, greyed items, the link), the token page for a guest, the
 * 3-gallery lock (never-member / lapsed) and the entry points.
 *
 * John (PLAYER_REGULAR) tracked TIME_06/07/08 alone and TIME_12 with Jane (PLAYER_PRIVATE).
 */
final class AlbumFlowTest extends WebTestCase
{
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string JANE = PlayerFixture::PLAYER_PRIVATE;
    private const string MICHAEL = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;

    public function testANewPlayerCreatesAnAlbumFillsItArrangesItAndSharesItByLink(): void
    {
        $browser = $this->browser();
        $this->photos(PuzzleSolvingTimeFixture::TIME_06, 'six', 1, true);
        $this->photos(PuzzleSolvingTimeFixture::TIME_07, 'seven', 2, true);
        $this->photos(PuzzleSolvingTimeFixture::TIME_08, 'eight', 3, false); // only John's

        TestingLogin::asPlayer($browser, self::JOHN);
        $page = $this->page($browser, '/en/my-galleries');
        self::assertCount(1, $page->filter('[data-testid="my-galleries-explainer"]'), 'The first-run explainer');
        self::assertCount(1, $page->filter('[data-testid="my-galleries-new"]'));
        self::assertCount(0, $page->filter('[data-testid="gallery-lock"]'));
        self::assertNoStore($browser);

        // New gallery (the full page; the modal is the same form)
        $page = $this->page($browser, '/en/my-galleries/new');
        $form = $page->filter('[data-testid="gallery-form-submit"]')->form();
        // From everybody to nobody else, as everywhere - and nobody else is what a new one starts with
        self::assertSame(['profile', 'link', 'chosen', 'only_me'], $page->filter('[name="gallery_form[visibility]"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')));
        self::assertSame(['only_me'], $page->filter('[name="gallery_form[visibility]"][checked]')->each(static fn (Crawler $input): string => (string) $input->attr('value')));
        $form['gallery_form[title]'] = 'Wasgij nights';
        $form['gallery_form[description]'] = "Every Wasgij\nwe finished";
        $browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        $galleryId = $this->galleryIdOf(self::JOHN, 'Wasgij nights');
        self::assertSame('/en/my-galleries/' . $galleryId, $browser->getResponse()->headers->get('Location'));

        // An empty album: Add photos
        $manage = $browser->followRedirect();
        self::assertCount(1, $manage->filter('[data-testid="my-gallery-empty"] [data-testid="my-gallery-add-photos"]'));
        self::assertCount(1, $manage->filter('[data-testid="my-gallery-add-photos"]'));
        self::assertStringContainsString('Only you see this gallery.', $manage->filter('[data-testid="my-gallery-sharing"]')->text());

        // Leaving with a change asks over a saved one only, in the window and on the page
        $asks = '[data-controller~="leave-question"] form[name="gallery_form"]';
        self::assertCount(0, $page->filter($asks));
        self::assertCount(1, $this->page($browser, '/en/my-galleries/' . $galleryId . '/edit')->filter($asks));
        self::assertCount(0, $browser->request('GET', '/en/my-galleries/new', server: ['HTTP_TURBO_FRAME' => 'modal-frame'])->filter($asks));
        self::assertCount(1, $browser->request('GET', '/en/my-galleries/' . $galleryId . '/edit', server: ['HTTP_TURBO_FRAME' => 'modal-frame'])->filter($asks));

        // The picker: every finish with a photo, the private one marked "Only me"
        $pick = $this->page($browser, '/en/my-galleries/' . $galleryId . '/add-photos');
        self::assertCount(3, $pick->filter('[data-testid="gallery-select-tile"]'));
        self::assertStringContainsString('Only me', $pick->filter('[data-testid="gallery-select-tile"]')->eq(0)->text(), 'TIME_08, newest first, is John\'s alone');
        $form = $pick->filter('[data-testid="gallery-select-form"]');
        $browser->request('POST', (string) $form->attr('action'), [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'results' => $form->filter('input[name="results[]"]')->each(static fn (Crawler $box): string => (string) $box->attr('value')),
        ]);
        self::assertResponseStatusCodeSame(303);
        $manage = $browser->followRedirect();
        self::assertStringContainsString('3 finishes added to the gallery.', (string) $browser->getResponse()->getContent());
        self::assertSame([PuzzleSolvingTimeFixture::TIME_08, PuzzleSolvingTimeFixture::TIME_07, PuzzleSolvingTimeFixture::TIME_06], $this->items($manage));
        self::assertSame(['only_you'], $manage->filter('[data-testid="my-gallery-item-state"]')->each(static fn (Crawler $badge): string => (string) $badge->attr('data-state')));
        self::assertStringContainsString('3 finishes · 3 photos shown to others', $manage->filter('.page-head-facts')->text());

        // Arrange: the full order as JSON - survives a reload
        $token = (string) $manage->filter('[data-controller="photo-gallery-order"]')->attr('data-photo-gallery-order-token-value');
        $browser->request('POST', '/en/my-galleries/' . $galleryId . '/order', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], content: (string) json_encode(['order' => [PuzzleSolvingTimeFixture::TIME_06, PuzzleSolvingTimeFixture::TIME_08, PuzzleSolvingTimeFixture::TIME_07]]));
        self::assertResponseStatusCodeSame(204);
        $browser->request('POST', '/en/my-galleries/' . $galleryId . '/order', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'wrong'], content: (string) json_encode(['order' => []]));
        self::assertResponseStatusCodeSame(403);
        $manage = $this->page($browser, '/en/my-galleries/' . $galleryId);
        self::assertSame([PuzzleSolvingTimeFixture::TIME_06, PuzzleSolvingTimeFixture::TIME_08, PuzzleSolvingTimeFixture::TIME_07], $this->items($manage));

        // The cover: the first finish until one is picked
        self::assertSame(0, $this->coverIndex($manage));
        $browser->submit($manage->filter('[data-testid="my-gallery-make-cover"]')->eq(1)->form());
        self::assertResponseStatusCodeSame(303);
        $manage = $browser->followRedirect();
        self::assertSame(2, $this->coverIndex($manage), 'The second "Make it the cover" is TIME_07\'s (TIME_06 is the cover)');

        // Share by link: back on the page the link waits with Share and Copy
        $browser->submit($manage->filter('[data-testid="my-gallery-share"]')->form());
        self::assertResponseStatusCodeSame(303);
        $manage = $browser->followRedirect();
        $link = (string) $manage->filter('[data-testid="my-gallery-link"]')->attr('value');
        self::assertMatchesRegularExpression('~^http://localhost/g/[1-9A-HJ-NP-Za-km-z]{22}$~', $link);
        self::assertCount(1, $manage->filter('[data-controller="share-link"]'));
        self::assertSame('false', $manage->filter('[data-testid="my-gallery-open"]')->attr('data-turbo'));
        $shareToken = substr($link, strlen('http://localhost/g/'));
        self::assertStringNotContainsString($shareToken, (string) $browser->getRequest()->getUri(), 'The owner\'s page is keyed by the id (D15)');

        // A guest with the link: the album's shown finishes in the owner's order, the cover first on the card
        $browser->getCookieJar()->clear();
        $guest = $browser->request('GET', '/en/gallery/' . $shareToken);
        self::assertResponseIsSuccessful();
        self::assertSame('Wasgij nights', trim($guest->filter('h1')->text()));
        self::assertStringContainsString('Every Wasgij', $guest->filter('.gallery-page')->text());
        self::assertCount(1, $guest->filter('.gallery-page br'), 'The description\'s line break');
        self::assertSame(['six-cover', 'seven-cover', 'seven-second'], self::tiles($guest), 'TIME_08 is only John\'s: absent');
        self::assertSame('noindex, nofollow', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // Remove one: the photos stay on the result
        TestingLogin::asPlayer($browser, self::JOHN);
        $manage = $this->page($browser, '/en/my-galleries/' . $galleryId);
        $browser->submit($manage->filter('[data-testid="my-gallery-remove"]')->eq(0)->form());
        $manage = $browser->followRedirect();
        self::assertSame([PuzzleSolvingTimeFixture::TIME_08, PuzzleSolvingTimeFixture::TIME_07], $this->items($manage));

        // Delete
        $browser->submit($manage->filter('[data-testid="my-gallery-delete"]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/my-galleries', $browser->getResponse()->headers->get('Location'));
        $browser->getCookieJar()->clear();
        $browser->request('GET', '/en/gallery/' . $shareToken);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAddToGalleryFromTheViewerTheResultAndTheSelectPage(): void
    {
        $browser = $this->browser();
        $this->photos(PuzzleSolvingTimeFixture::TIME_08, 'eight', 1, true);
        $this->photos(PuzzleSolvingTimeFixture::TIME_02, 'jane', 1, true); // Jane's
        $galleryId = $this->create(self::JOHN, 'Mine');

        TestingLogin::asPlayer($browser, self::JOHN);
        // The own grid: "Select" and the viewer's "Add to gallery"
        $grid = $this->page($browser, '/en/player-profile/' . self::JOHN . '/photos');
        self::assertCount(1, $grid->filter('[data-testid="result-photos-select"]'));
        self::assertSame('/en/add-to-gallery?results=' . PuzzleSolvingTimeFixture::TIME_08, $grid->filter('[data-photo-viewer-add-url-value]')->attr('data-photo-viewer-add-url-value'));

        // Somebody else's grid: no "Add to gallery"
        $janes = $this->page($browser, '/en/puzzle/' . $this->puzzleOf(PuzzleSolvingTimeFixture::TIME_02) . '/photos');
        self::assertCount(0, $janes->filter('[data-photo-viewer-add-url-value]'));

        // The modal: the albums, "New gallery"; somebody else's result is nothing to add
        $modal = $browser->request('GET', '/en/add-to-gallery?results=' . PuzzleSolvingTimeFixture::TIME_08 . ',' . PuzzleSolvingTimeFixture::TIME_02, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $modal->filter('turbo-frame#modal-frame [data-modal-scrollable]:not([data-modal-sheet])'));
        self::assertStringContainsString('1 finish with its photos.', $modal->text());
        self::assertSame('/en/my-galleries/new?results=' . PuzzleSolvingTimeFixture::TIME_08, $modal->filter('[data-testid="gallery-add-new"]')->attr('href'));
        $button = $modal->filter('[data-testid="gallery-add-to-' . $galleryId . '"]');
        self::assertSame([PuzzleSolvingTimeFixture::TIME_08], $button->closest('form')?->filter('input[name="results[]"]')->each(static fn (Crawler $field): string => (string) $field->attr('value')));
        $form = $button->form();

        // Added from the modal: it closes and the page refreshes with the flash
        $browser->submit($form, [], ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<turbo-stream action="refresh">', (string) $browser->getResponse()->getContent());
        self::assertSame([PuzzleSolvingTimeFixture::TIME_08], $this->itemIds($galleryId));

        // Already there: the check
        $modal = $browser->request('GET', '/en/add-to-gallery?results=' . PuzzleSolvingTimeFixture::TIME_08, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertStringContainsString('Already in it', $modal->filter('div[data-testid="gallery-add-to-' . $galleryId . '"]')->text(), 'A line, nothing to press');

        // The result itself
        $result = $this->page($browser, '/en/result/' . PuzzleSolvingTimeFixture::TIME_08);
        self::assertCount(1, $result->filter('[data-testid="result-add-to-gallery"]'));

        // The select page: a GET form into the modal
        $select = $this->page($browser, '/en/my-photos/select');
        $form = $select->filter('[data-testid="gallery-select-form"]');
        self::assertSame('get', strtolower((string) $form->attr('method')));
        self::assertSame('modal-frame', $form->attr('data-turbo-frame'));
        self::assertSame('/en/add-to-gallery', $form->attr('action'));

        // New gallery with the picked finish, from the modal: it closes and the new gallery opens
        $new = $browser->request('GET', '/en/my-galleries/new?results=' . PuzzleSolvingTimeFixture::TIME_08, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertStringContainsString('1 finish goes into it.', $new->text());
        // As high as its fields on a phone; Android keeps its full screen with the button in the top bar
        self::assertCount(1, $new->filter('turbo-frame#modal-frame > [data-modal-scrollable]:not([data-modal-sheet]):not([data-modal-fullscreen]) .modal-footer [data-testid="gallery-form-submit"]'));
        $android = $browser->request('GET', '/en/my-galleries/new', server: [
            'HTTP_TURBO_FRAME' => 'modal-frame',
            'HTTP_USER_AGENT' => 'MySpeedPuzzling Android/1.3.1; Hotwire Native Android; Turbo Native Android; bridge-components: [button auth-state top-bar nav-badges]',
        ]);
        self::assertCount(1, $android->filter('turbo-frame#modal-frame > [data-modal-fullscreen] .modal-header [data-testid="gallery-form-submit"]'));
        $form = $new->filter('[data-testid="gallery-form-submit"]')->form();
        $form['gallery_form[title]'] = 'Second';
        $browser->submit($form, [], ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        $second = $this->galleryIdOf(self::JOHN, 'Second');
        self::assertStringContainsString('<turbo-stream action="visit" url="/en/my-galleries/' . $second . '">', (string) $browser->getResponse()->getContent());
        self::assertSame([PuzzleSolvingTimeFixture::TIME_08], $this->itemIds($second));
    }

    public function testTheOwnersPageGreysWhatOthersAreNotShownAndAnItemNoLongerTheirsGoesForOthers(): void
    {
        $browser = $this->browser();
        $this->photos(PuzzleSolvingTimeFixture::TIME_08, 'eight', 3, true);
        $this->photos(PuzzleSolvingTimeFixture::TIME_12, 'pair', 1, true); // with Jane, who is private
        $this->photos(PuzzleSolvingTimeFixture::TIME_41, 'team', 1, true); // with Jane
        $this->connection()->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::JANE]);
        $galleryId = $this->create(self::JOHN, 'Mixed', GalleryVisibility::Link, [PuzzleSolvingTimeFixture::TIME_08, PuzzleSolvingTimeFixture::TIME_12, PuzzleSolvingTimeFixture::TIME_41]);
        $shareToken = $this->shareToken($galleryId);

        $browser->request('GET', '/en/gallery/' . $shareToken);
        self::assertSame(['eight-cover', 'eight-second', 'eight-third', 'pair-cover', 'team-cover'], self::tiles($browser->getCrawler()));

        // A moderator takes a photo off: the item stays with its other photos
        $this->connection()->executeStatement("DELETE FROM result_photo WHERE puzzle_solving_time_id = :id AND path LIKE '%eight-second%'", ['id' => PuzzleSolvingTimeFixture::TIME_08]);
        // John is edited out of the team result (D3 on read)
        $this->connection()->executeStatement(
            "UPDATE puzzle_solving_time SET player_id = :jane, team = jsonb_build_object('team_id', NULL, 'puzzlers', jsonb_build_array(jsonb_build_object('player_id', CAST(:jane AS TEXT), 'player_name', 'Jane', 'player_code', 'jane', 'player_country', NULL, 'is_private', false), jsonb_build_object('player_id', NULL, 'player_name', 'Guest', 'player_code', NULL, 'player_country', NULL, 'is_private', false)))::json WHERE id = :id",
            ['jane' => self::JANE, 'id' => PuzzleSolvingTimeFixture::TIME_41],
        );
        // Jane turns private again: the pair result is masked for everybody else
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::JANE]);

        $browser->request('GET', '/en/gallery/' . $shareToken);
        self::assertSame(['eight-cover', 'eight-third'], self::tiles($browser->getCrawler()));

        TestingLogin::asPlayer($browser, self::JOHN);
        $manage = $this->page($browser, '/en/my-galleries/' . $galleryId);
        self::assertSame([PuzzleSolvingTimeFixture::TIME_08, PuzzleSolvingTimeFixture::TIME_12, PuzzleSolvingTimeFixture::TIME_41], $this->items($manage));
        self::assertSame(['private_teammate', 'not_yours'], $manage->filter('[data-testid="my-gallery-item-state"]')->each(static fn (Crawler $badge): string => (string) $badge->attr('data-state')));
        self::assertStringContainsString('No longer your result', $manage->filter('[data-testid="my-gallery-item"]')->eq(2)->text());
        self::assertStringContainsString('the link shows 2 photos', $manage->filter('[data-testid="my-gallery-sharing"]')->text());

        // An album whose only finish John was edited out of: no cover of it in My galleries nor in the modal
        $only = $this->create(self::JOHN, 'Only the team');
        $this->connection()->executeStatement(
            'INSERT INTO gallery_item (id, gallery_id, puzzle_solving_time_id, sort, added_at) VALUES (gen_random_uuid(), :gallery, :result, 1, ' . TestClock::SQL_NOW . ')',
            ['gallery' => $only, 'result' => PuzzleSolvingTimeFixture::TIME_41],
        );

        foreach (['/en/my-galleries', '/en/add-to-gallery?results=' . PuzzleSolvingTimeFixture::TIME_08] as $url) {
            $content = (string) $browser->request('GET', $url)->html();
            self::assertResponseIsSuccessful($url);
            self::assertStringContainsString('Only the team', $content, $url);
            self::assertStringNotContainsString('team-cover.jpg', $content, $url . ': a result John is no longer in, shown as a cover');
        }
    }

    public function testOnlyTheOwnerOpensTheOwnersPages(): void
    {
        $browser = $this->browser();
        $galleryId = $this->create(self::JOHN, 'Mine', GalleryVisibility::Link);

        foreach ([self::JANE, self::ADMIN] as $player) {
            TestingLogin::asPlayer($browser, $player);
            $token = $this->csrf($browser, $player);

            foreach (['/en/my-galleries/' . $galleryId, '/en/my-galleries/' . $galleryId . '/add-photos', '/en/my-galleries/' . $galleryId . '/edit'] as $url) {
                $browser->request('GET', $url);
                self::assertResponseStatusCodeSame(404, $player . ' ' . $url);
            }

            $browser->request('POST', '/en/my-galleries/' . $galleryId . '/delete', ['_token' => $token]);
            self::assertResponseStatusCodeSame(404, $player . ' delete');
        }

        self::assertNotFalse($this->connection()->fetchOne('SELECT 1 FROM gallery WHERE id = :id', ['id' => $galleryId]));

        $browser->getCookieJar()->clear();
        $browser->request('GET', '/en/my-galleries/' . $galleryId);
        self::assertResponseRedirects();
    }

    public function testAFreePlayerAtTheCapMeetsTheLockAndALapsedMemberTheLapsedLine(): void
    {
        $browser = $this->browser();

        for ($i = 1; $i <= 3; $i++) {
            $this->create(self::JOHN, 'Album ' . $i);
        }

        TestingLogin::asPlayer($browser, self::JOHN);
        $page = $this->page($browser, '/en/my-galleries');
        self::assertCount(0, $page->filter('[data-testid="my-galleries-new"]'));
        self::assertStringContainsString('Free players make up to 3 galleries. Members have unlimited galleries.', $page->filter('[data-testid="gallery-lock"]')->text());
        self::assertSame('/en/membership', $page->filter('[data-testid="gallery-lock-membership"]')->attr('href'));

        // In the apps without in-app purchase: the plain text, no way to membership
        $app = ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button auth-state top-bar nav-badges]'];
        $native = $browser->request('GET', '/en/my-galleries', server: $app);
        self::assertCount(1, $native->filter('[data-testid="gallery-lock"]'));
        self::assertCount(0, $native->filter('[data-testid="gallery-lock-membership"]'));

        $new = $browser->request('GET', '/en/my-galleries/new', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertCount(1, $new->filter('[data-testid="gallery-lock"]'));
        self::assertCount(0, $new->filter('form'), 'No form at the cap');

        // No fields to give the whole screen to: a low window on Android too
        $android = $browser->request('GET', '/en/my-galleries/new', server: [
            'HTTP_TURBO_FRAME' => 'modal-frame',
            'HTTP_USER_AGENT' => 'MySpeedPuzzling Android/1.3.1; Hotwire Native Android; Turbo Native Android; bridge-components: [button auth-state top-bar nav-badges]',
        ]);
        self::assertCount(1, $android->filter('[data-modal-scrollable]:not([data-modal-fullscreen]) [data-testid="gallery-lock"]'));

        // A lapsed member with five
        $this->connection()->executeStatement(
            "INSERT INTO membership (id, player_id, created_at, ends_at, platform) VALUES (gen_random_uuid(), :player, " . TestClock::SQL_NOW . " - INTERVAL '1 year', " . TestClock::SQL_NOW . " + INTERVAL '30 days', 'web')",
            ['player' => self::MICHAEL],
        );

        for ($i = 1; $i <= 5; $i++) {
            $this->create(self::MICHAEL, 'Album ' . $i);
        }

        $this->connection()->executeStatement('UPDATE membership SET ends_at = ' . TestClock::SQL_NOW . " - INTERVAL '1 day' WHERE player_id = :player", ['player' => self::MICHAEL]);
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $page = $this->page($browser, '/en/my-galleries');
        self::assertStringContainsString('5 galleries · free players make up to 3. Your galleries stay as they are.', $page->filter('[data-testid="gallery-lock"]')->text());
        self::assertCount(5, $page->filter('[data-testid="my-galleries-gallery"]'));
    }

    public function testAPrivatePlayersNewLinkGalleryAsksForTheWarningInTheDialog(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::JANE);
        $form = $this->page($browser, '/en/my-galleries/new')->filter('[data-testid="gallery-form-submit"]')->form();
        $form['gallery_form[title]'] = 'Hers';
        $form['gallery_form[visibility]'] = 'link';
        $page = $browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $page->filter('[data-testid="gallery-private-warning"][role="alert"]'));
        self::assertCount(1, $page->filter('form > [data-testid="gallery-private-warning"] ~ .field [name="gallery_form[title]"]'), 'The warning comes before the first field');
        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM gallery WHERE owner_id = :id', ['id' => self::JANE]));

        // The window, on the web and with Android's button in the top bar: the first thing in its body
        $app = 'MySpeedPuzzling Android/1.3.1; Hotwire Native Android; Turbo Native Android; bridge-components: [button auth-state top-bar nav-badges]';

        foreach (['Mozilla/5.0', $app] as $userAgent) {
            $window = $browser->submit($form, [], ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_USER_AGENT' => $userAgent]);
            self::assertResponseStatusCodeSame(422);
            self::assertCount(1, $window->filter('.modal-body > [data-testid="gallery-private-warning"][role="alert"]:first-child ~ .field [name="gallery_form[title]"]'));
        }

        $browser->submit($page->filter('[data-testid="gallery-form-submit"]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertTrue($this->connection()->fetchOne('SELECT link_shared_while_private FROM gallery WHERE owner_id = :id', ['id' => self::JANE]));
    }

    /**
     * New gallery from "Add to gallery" (D5, §6.6): a private player's warning names how many photos of the picked
     * finishes a guest with the link would see - here 2 of TIME_37 (shown to others), none of TIME_02 ("Only you"); John's
     * TIME_06 does not go in at all, so "2 finishes go into it." - and the new gallery shows exactly that many
     */
    public function testAPrivatePlayersWarningNamesHowManyPhotosOfThePickedFinishesGoOut(): void
    {
        $browser = $this->browser();
        $this->photos(PuzzleSolvingTimeFixture::TIME_37, 'jane', 2, true);
        $this->photos(PuzzleSolvingTimeFixture::TIME_02, 'jane-only', 1, false);
        $this->photos(PuzzleSolvingTimeFixture::TIME_06, 'six', 1, true);
        TestingLogin::asPlayer($browser, self::JANE);

        $page = $this->page($browser, '/en/my-galleries/new?results=' . implode(',', [PuzzleSolvingTimeFixture::TIME_37, PuzzleSolvingTimeFixture::TIME_02, PuzzleSolvingTimeFixture::TIME_06]));
        self::assertStringContainsString('2 finishes go into it.', $page->text());
        $form = $page->filter('[data-testid="gallery-form-submit"]')->form();
        $form['gallery_form[title]'] = 'Hers';
        $form['gallery_form[visibility]'] = 'link';
        $page = $browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('will see these 2 photos', $page->filter('[data-testid="gallery-private-warning"]')->text());

        $browser->submit($page->filter('[data-testid="gallery-form-submit"]')->form());
        self::assertResponseStatusCodeSame(303);
        $manage = $browser->followRedirect();
        self::assertStringContainsString('2 photos', $manage->filter('.page-head-facts')->text(), 'The warning\'s N is what the link shows');
        self::assertSame([PuzzleSolvingTimeFixture::TIME_37, PuzzleSolvingTimeFixture::TIME_02], $this->itemIds($this->galleryIdOf(self::JANE, 'Hers')));
    }

    /**
     * @param list<string> $resultIds
     */
    private function create(string $ownerId, string $title, GalleryVisibility $visibility = GalleryVisibility::OnlyMe, array $resultIds = []): string
    {
        $galleryId = Uuid::uuid7()->toString();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateGallery($galleryId, $ownerId, $title, null, $visibility, resultIds: $resultIds));

        return $galleryId;
    }

    private function shareToken(string $galleryId): string
    {
        $token = $this->connection()->fetchOne('SELECT share_token FROM gallery WHERE id = :id', ['id' => $galleryId]);
        self::assertIsString($token);

        return $token;
    }

    private function galleryIdOf(string $ownerId, string $title): string
    {
        $id = $this->connection()->fetchOne('SELECT id FROM gallery WHERE owner_id = :owner AND title = :title', ['owner' => $ownerId, 'title' => $title]);
        self::assertIsString($id);

        return $id;
    }

    private function puzzleOf(string $timeId): string
    {
        $id = $this->connection()->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * The signed-in player's own valid token (one per session): read from the page of an album of theirs
     */
    private function csrf(KernelBrowser $browser, string $playerId): string
    {
        $own = $this->create($playerId, 'Own');
        $token = $this->page($browser, '/en/my-galleries/' . $own)->filter('[data-testid="my-gallery-delete"]')->closest('form')?->filter('input[name="_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    /**
     * @return list<string>
     */
    private function items(Crawler $page): array
    {
        return $page->filter('[data-testid="my-gallery-item"]')->each(static fn (Crawler $item): string => (string) $item->attr('data-result-id'));
    }

    /**
     * @return list<string>
     */
    private function itemIds(string $galleryId): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection()->fetchFirstColumn('SELECT puzzle_solving_time_id FROM gallery_item WHERE gallery_id = :id ORDER BY sort', ['id' => $galleryId]);

        return $ids;
    }

    private function coverIndex(Crawler $page): int
    {
        $index = -1;
        $page->filter('[data-testid="my-gallery-item"]')->each(static function (Crawler $item, int $i) use (&$index): void {
            if ($item->filter('[data-testid="my-gallery-cover"]')->count() === 1) {
                $index = $i;
            }
        });

        return $index;
    }

    private function photos(string $timeId, string $prefix, int $count, bool $public): void
    {
        $connection = $this->connection();
        $names = ['cover', 'second', 'third'];
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/' . self::JOHN . '/' . $prefix . '-cover.jpg', 'id' => $timeId]);

        for ($position = 2; $position <= $count; $position++) {
            $connection->executeStatement(
                'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (gen_random_uuid(), :id, :path, :position, NULL, ' . TestClock::SQL_NOW . ')',
                ['id' => $timeId, 'path' => 'players/' . self::JOHN . '/' . $prefix . '-' . $names[$position - 1] . '.jpg', 'position' => $position],
            );
        }

        if ($public) {
            $connection->executeStatement(
                'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true',
                ['id' => $timeId],
            );
        }
    }

    /**
     * @return list<string>
     */
    private static function tiles(Crawler $crawler): array
    {
        return $crawler->filter('.rp-tile img')->each(static function (Crawler $img): string {
            self::assertSame(1, preg_match('~/players/[0-9a-f-]+/([a-z0-9-]+)\.jpg$~', (string) $img->attr('src'), $match));

            return $match[1];
        });
    }

    private function page(KernelBrowser $browser, string $url): Crawler
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return $crawler;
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

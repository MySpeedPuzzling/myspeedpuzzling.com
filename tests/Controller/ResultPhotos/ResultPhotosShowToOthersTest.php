<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultPhotos;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Message\SetResultPhotosPublic;
use SpeedPuzzling\Web\Query\GetOlderPrivateResultPhotos;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultCardPhoto;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * docs/features/result-photos.md, phase 2 - "Show to others" (the form's switch, the player's default, the opt-in for
 * older photos), who sees the photos, "Report photo" and the moderators' "Remove photo".
 *
 * Seeded photos: TIME_08 of PLAYER_REGULAR (a row of their profile's first page), a cover and two more photos.
 */
final class ResultPhotosShowToOthersTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use OverridesFeatureFlagEnv;

    private const string TIME = PuzzleSolvingTimeFixture::TIME_08;
    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string VISITOR = PlayerFixture::PLAYER_ADMIN;
    private const string COVER = 'players/' . self::OWNER . '/visible-cover.jpg';
    private const string SECOND = 'players/' . self::OWNER . '/visible-second.jpg';
    private const string THIRD = 'players/' . self::OWNER . '/visible-third.jpg';
    private const string IOS = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.3.1; build/1300; Hotwire Native iOS; bridge-components: []';
    private const string ANDROID = 'Mozilla/5.0 (Linux; Android 16) MySpeedPuzzling Android/1.3.1; build/1300; Hotwire Native Android; bridge-components: []';

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheSwitchIsThePlayersAndStartsFromTheirDefault(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $switch = $crawler->filter('input[type="checkbox"][name="result_photos_public"]');
        self::assertCount(1, $switch);
        self::assertNull($switch->attr('checked'), 'Off unless the player chose otherwise');
        // Shown by the script once a photo is in; the hidden 0 comes first, so an unticked switch says "off"
        self::assertNotNull($crawler->filter('[data-result-photos-target="publicSwitch"]')->attr('hidden'));
        self::assertSame('0', $crawler->filter('input[type="hidden"][name="result_photos_public"]')->attr('value'));
        self::assertCount(1, $crawler->filter('.result-photos-public-web .form-switch'));

        $this->connection()->executeStatement('UPDATE player SET show_new_result_photos = true WHERE id = :id', ['id' => self::OWNER]);
        $crawler = $browser->request('GET', '/en/puzzle-add');
        self::assertNotNull($crawler->filter('input[type="checkbox"][name="result_photos_public"]')->attr('checked'));

        // Each platform its own switch
        $crawler = $browser->request('GET', '/en/puzzle-add', server: ['HTTP_USER_AGENT' => self::IOS]);
        self::assertCount(1, $crawler->filter('.result-photos-public-ios input.result-photos-public-switch[role="switch"]'));
        $crawler = $browser->request('GET', '/en/puzzle-add', server: ['HTTP_USER_AGENT' => self::ANDROID]);
        self::assertCount(1, $crawler->filter('.result-photos-public-android input.result-photos-public-switch[role="switch"]'));

        // An older result with photos and no decision: the default never switches it on
        $this->seedPhotos();
        $crawler = $browser->request('GET', '/en/edit-time/' . self::TIME);
        $this->assertResponseIsSuccessful();
        self::assertNull($crawler->filter('input[type="checkbox"][name="result_photos_public"]')->attr('checked'));
        self::assertNull($crawler->filter('[data-result-photos-target="publicSwitch"]')->attr('hidden'));
    }

    public function testATeammateNeitherSeesNorChangesTheSwitch(): void
    {
        $browser = $this->browser();
        // TIME_12: PLAYER_REGULAR's pair with PLAYER_PRIVATE
        $this->seedPhotos(PuzzleSolvingTimeFixture::TIME_12);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $crawler = $browser->request('GET', '/en/edit-time/' . PuzzleSolvingTimeFixture::TIME_12);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-controller="result-photos"]'), 'The teammate edits the photos');
        self::assertCount(0, $crawler->filter('input[name="result_photos_public"]'), '... but the switch is the tracker\'s');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SetResultPhotosPublic(PuzzleSolvingTimeFixture::TIME_12, PlayerFixture::PLAYER_PRIVATE, true));
        self::assertNull($this->photosPublic(PuzzleSolvingTimeFixture::TIME_12));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SetResultPhotosPublic(PuzzleSolvingTimeFixture::TIME_12, self::OWNER, true));
        self::assertTrue($this->photosPublic(PuzzleSolvingTimeFixture::TIME_12));
    }

    public function testShowToOthersOnTheAddFormShowsThePhotosAndOffHidesThemAgain(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('GET', '/en/puzzle-add');
        $cover = $this->uploadedPhoto($browser);
        $second = $this->uploadedPhoto($browser);
        $ids = $this->ids($crawler);
        $request = [
            'puzzle_add_form' => $this->newPuzzleSubmission($crawler, 'Shown Photos Puzzle'),
            'photo_stash' => ['finishedPuzzlesPhoto' => $cover],
            'result_photos_present' => '1',
            'result_photos' => ['form', 'upload:' . $second],
            'result_photos_left_out' => '0',
            'result_photos_public' => '1',
            ...$ids,
        ];

        $browser->request('POST', '/en/puzzle-add', $request);
        $this->assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertTrue($this->photosPublic($ids['time_id']));

        // The automatic resend changes nothing
        $browser->request('POST', '/en/puzzle-add', $request);
        $this->assertResponseRedirects('/en/time-added/' . $ids['time_id']);
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM result_media WHERE puzzle_solving_time_id = :id', ['id' => $ids['time_id']]));

        $extra = $this->connection()->fetchOne('SELECT path FROM result_photo WHERE puzzle_solving_time_id = :id', ['id' => $ids['time_id']]);
        self::assertIsString($extra);

        TestingLogin::asPlayer($browser, self::VISITOR);
        $browser->request('GET', '/en/result/' . $ids['time_id']);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString($extra, (string) $browser->getResponse()->getContent());

        // Switched off on the edit form: private again
        TestingLogin::asPlayer($browser, self::OWNER);
        $crawler = $browser->request('GET', '/en/edit-time/' . $ids['time_id']);
        self::assertNotNull($crawler->filter('input[type="checkbox"][name="result_photos_public"]')->attr('checked'));
        $browser->request('POST', '/en/edit-time/' . $ids['time_id'], [
            'edit_puzzle_solving_time_form' => $this->editSubmission($crawler, $ids['new_puzzle_id']),
            'result_photos_public' => '0',
        ]);
        $this->assertResponseRedirects();
        self::assertFalse($this->photosPublic($ids['time_id']));

        TestingLogin::asPlayer($browser, self::VISITOR);
        $browser->request('GET', '/en/result/' . $ids['time_id']);
        self::assertStringNotContainsString($extra, (string) $browser->getResponse()->getContent());
    }

    /**
     * Review of #649: an older result's switch opens off because nobody decided - saving the edit form for something else
     * (the comment) must not turn that into an "off" decision that "Show all older photos" then skips
     */
    public function testEditingAnOlderResultWithoutTouchingTheSwitchLeavesItsPhotosUndecided(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::OWNER);
        $this->seedPhotos();
        $older = self::getContainer()->get(GetOlderPrivateResultPhotos::class)->countFor(self::OWNER);
        $puzzleId = $this->connection()->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => self::TIME]);
        self::assertIsString($puzzleId);

        $crawler = $browser->request('GET', '/en/edit-time/' . self::TIME);
        self::assertNull($crawler->filter('input[type="checkbox"][name="result_photos_public"]')->attr('checked'));
        $edit = [
            'edit_puzzle_solving_time_form' => $this->editSubmission($crawler, $puzzleId),
            'result_photos_present' => '1',
            'result_photos' => ['stored:' . self::COVER, 'stored:' . self::SECOND, 'stored:' . self::THIRD],
            'result_photos_left_out' => '0',
            // What the untouched switch sends: the hidden 0 alone
            'result_photos_public' => '0',
        ];

        $browser->request('POST', '/en/edit-time/' . self::TIME, $edit);
        $this->assertResponseRedirects();
        self::assertNull($this->photosPublic(self::TIME), 'No decision was made');
        self::assertSame($older, self::getContainer()->get(GetOlderPrivateResultPhotos::class)->countFor(self::OWNER));

        // Switched on by hand: a decision
        $crawler = $browser->request('GET', '/en/edit-time/' . self::TIME);
        $browser->request('POST', '/en/edit-time/' . self::TIME, ['edit_puzzle_solving_time_form' => $this->editSubmission($crawler, $puzzleId), 'result_photos_public' => '1'] + $edit);
        self::assertTrue($this->photosPublic(self::TIME));

        // ... and off again from there: a decision too, kept off by "Show all older photos"
        $crawler = $browser->request('GET', '/en/edit-time/' . self::TIME);
        $browser->request('POST', '/en/edit-time/' . self::TIME, ['edit_puzzle_solving_time_form' => $this->editSubmission($crawler, $puzzleId)] + $edit);
        self::assertFalse($this->photosPublic(self::TIME));
        self::assertSame($older - 3, self::getContainer()->get(GetOlderPrivateResultPhotos::class)->countFor(self::OWNER));
    }

    /**
     * Review of #649: a result whose last photo goes keeps no "on" - a cover it gets later (a duplicate merge) would be
     * shown without anybody switching it on
     */
    public function testRemovingEveryPhotoForgetsTheSwitch(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::OWNER);
        $this->seedPhotos(public: true);
        $puzzleId = $this->connection()->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => self::TIME]);
        self::assertIsString($puzzleId);

        $crawler = $browser->request('GET', '/en/edit-time/' . self::TIME);
        $browser->request('POST', '/en/edit-time/' . self::TIME, [
            'edit_puzzle_solving_time_form' => $this->editSubmission($crawler, $puzzleId),
            'result_photos_present' => '1',
            'result_photos' => [],
            'result_photos_left_out' => '0',
            // The hidden switch still says what it said
            'result_photos_public' => '1',
        ]);
        $this->assertResponseRedirects();

        self::assertNull($this->connection()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => self::TIME]));
        self::assertNull($this->photosPublic(self::TIME));
    }

    /**
     * Review of #649: `/result-image/{timeId}` is public - its card shows the cover to whoever may edit the result (their
     * `?e=` link), and to anybody else only while the result shows its photos to others
     */
    public function testTheShareCardShowsTheCoverToOthersOnlyWhenTheResultDoes(): void
    {
        $browser = $this->browser();
        $this->seedPhotos();
        $card = self::getContainer()->get(ResultCardPhoto::class);
        $time = self::getContainer()->get(GetPlayerSolvedPuzzles::class)->byTimeId(self::TIME);
        $box = $time->puzzleImage;
        self::assertNotSame(self::COVER, $box);

        self::assertSame(self::COVER, $card->pathFor($time, forEditor: true));
        self::assertSame($box, $card->pathFor($time, forEditor: false), 'Never decided: private');

        $this->connection()->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')', ['id' => self::TIME]);
        self::assertSame(self::COVER, $card->pathFor($time, forEditor: false), 'Shown to others');

        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);
        self::assertSame($box, $card->pathFor($time, forEditor: false), 'A private player\'s photos go to nobody else\'s card');
        $this->connection()->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => self::OWNER]);

        $this->connection()->executeStatement('UPDATE puzzle SET hide_image_until = ' . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id = :id", ['id' => $time->puzzleId]);
        self::assertNull($card->pathFor($time, forEditor: false), 'A hidden puzzle: neither the photo nor the box');
        $this->connection()->executeStatement('UPDATE puzzle SET hide_image_until = NULL WHERE id = :id', ['id' => $time->puzzleId]);

        $this->connection()->executeStatement('UPDATE result_media SET photos_public = false WHERE puzzle_solving_time_id = :id', ['id' => self::TIME]);
        self::assertSame($box, $card->pathFor($time, forEditor: false), 'Switched off');

        // The key is the result's own: the editors' card of one result opens no other
        self::assertTrue($card->isEditorKey(self::TIME, $card->editorKey(self::TIME)));
        self::assertFalse($card->isEditorKey(PuzzleSolvingTimeFixture::TIME_01, $card->editorKey(self::TIME)));
        self::assertFalse($card->isEditorKey(self::TIME, ''));

        // The owner's menu opens their share sheet, which shows their card; somebody else's page has no link with the key
        TestingLogin::asPlayer($browser, self::OWNER);
        $link = (new Crawler($this->profileResults($browser)))->filter('[data-testid="result-share-open"][href*="' . strtolower(self::TIME) . '/share"]');
        self::assertCount(1, $link);
        $sheet = $browser->request('GET', (string) $link->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('e=' . $card->editorKey(self::TIME), (string) $sheet->filter('[data-result-share-target="preview"]')->attr('src'));
        TestingLogin::asPlayer($browser, self::VISITOR);
        self::assertStringNotContainsString($card->editorKey(self::TIME), $this->profileResults($browser));
    }

    public function testVisitorsSeePublicPhotosInTheViewerOnTheProfileAndTheResult(): void
    {
        $browser = $this->browser();
        $this->seedPhotos(public: true);

        // A guest too: the photos are shown to everybody who sees the result
        $guest = $this->profileResults($browser);
        self::assertStringContainsString('visible-second.jpg', $guest);
        // Once behind the small cover, once behind the camera of the row on phones (docs/features/result-row.md)
        $viewers = (new Crawler($guest))->filter('[data-controller="photo-viewer"]');
        self::assertCount(2, $viewers);
        self::assertSame(['', ''], $viewers->extract(['data-photo-viewer-report-url-value']), 'A guest cannot report');
        self::assertCount(3, $viewers->eq(0)->filter('[data-photo-viewer-target="item"]'));
        self::assertCount(3, $viewers->eq(1)->filter('[data-photo-viewer-target="item"]'));
        self::assertStringContainsString('+2', $viewers->filter('.ps-photo')->text());

        TestingLogin::asPlayer($browser, self::VISITOR);
        $viewers = (new Crawler($this->profileResults($browser)))->filter('[data-controller="photo-viewer"]');
        self::assertSame(array_fill(0, 2, '/en/report/result/' . self::TIME), $viewers->extract(['data-photo-viewer-report-url-value']));
        self::assertSame(array_fill(0, 2, '/en/result/' . self::TIME), $viewers->extract(['data-photo-viewer-result-url-value']));

        $crawler = $browser->request('GET', '/en/result/' . self::TIME);
        $this->assertResponseIsSuccessful();
        $strip = $crawler->filter('.pr-photos[data-controller="photo-viewer"]');
        self::assertCount(1, $strip);
        self::assertCount(3, $strip->filter('img'));
        self::assertSame('', $strip->attr('data-photo-viewer-result-url-value'), 'No "Open the result" on the result itself');

        // The owner: every photo, nothing to report
        TestingLogin::asPlayer($browser, self::OWNER);
        $viewers = (new Crawler($this->profileResults($browser)))->filter('[data-controller="photo-viewer"]');
        self::assertSame(['', ''], $viewers->extract(['data-photo-viewer-report-url-value']));
    }

    public function testAHiddenPuzzleAndAnImportedResultShowNoPhotos(): void
    {
        $browser = $this->browser();
        $this->seedPhotos(public: true);
        TestingLogin::asPlayer($browser, self::VISITOR);
        $puzzleId = $this->connection()->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => self::TIME]);

        foreach (['hide_until', 'hide_image_until'] as $column) {
            $this->connection()->executeStatement("UPDATE puzzle SET {$column} = " . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = :id", ['id' => $puzzleId]);
            self::assertStringNotContainsString('visible-', $this->profileResults($browser), $column);
            $this->connection()->executeStatement("UPDATE puzzle SET {$column} = NULL WHERE id = :id", ['id' => $puzzleId]);
        }

        // Revealed: shown again
        self::assertStringContainsString('visible-second.jpg', $this->profileResults($browser));

        $this->connection()->executeStatement("UPDATE puzzle_solving_time SET created_via = 'event_import' WHERE id = :id", ['id' => self::TIME]);
        $browser->request('GET', '/en/result/' . self::TIME);
        self::assertStringNotContainsString('visible-', (string) $browser->getResponse()->getContent());
    }

    public function testReportPhotoNamesThePhotoForTheModerators(): void
    {
        $browser = $this->browser();
        $this->seedPhotos(public: true);
        TestingLogin::asPlayer($browser, self::VISITOR);

        $crawler = $browser->request('GET', '/en/report/result/' . self::TIME . '?photo=2', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('Report this photo', $crawler->filter('.modal-title')->text());
        self::assertSame('inappropriate_photo', $crawler->filter('input[type="radio"][checked]')->attr('value'));
        $form = $crawler->filter('form[data-testid="content-report-form"]');
        self::assertStringContainsString('photo=2', (string) $form->attr('action'));

        // Sent without a reason: refused, and the photo is still the one reported
        $browser->request('POST', (string) $form->attr('action'), ['content_report_form' => ['details' => '']]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('photo=2', (string) (new Crawler((string) $browser->getResponse()->getContent()))->filter('form[data-testid="content-report-form"]')->attr('action'));

        $browser->submit($form->form(), ['content_report_form[reason]' => 'inappropriate_photo']);
        $this->assertResponseRedirects();

        $report = $this->connection()->fetchAssociative('SELECT photo_path, content_snapshot, reason FROM content_report WHERE subject_id = :id', ['id' => self::TIME]);
        self::assertIsArray($report);
        self::assertSame(self::SECOND, $report['photo_path']);
        self::assertSame('inappropriate_photo', $report['reason']);
        self::assertIsString($report['content_snapshot']);
        self::assertStringContainsString('Reported photo: #2 of 3: ' . self::SECOND, $report['content_snapshot']);

        // The dashboard shows every photo of the result, the reported one marked, each with "Remove photo"
        $crawler = $browser->request('GET', '/admin/moderation');
        $this->assertResponseIsSuccessful();
        $photos = $crawler->filter('[data-testid="content-report-photos"]');
        self::assertCount(1, $photos);
        self::assertCount(3, $photos->filter('[data-testid="remove-result-photo"]'));
        self::assertStringContainsString('Photo 2 - reported', $photos->text());
    }

    public function testRemovePhotoTakesItOffTheResultAndOutOfStorage(): void
    {
        $browser = $this->browser();
        $this->seedPhotos(public: true);
        $filesystem = self::getContainer()->get(Filesystem::class);

        foreach ([self::COVER, self::SECOND, self::THIRD] as $path) {
            $filesystem->write($path, 'photo');
        }

        TestingLogin::asPlayer($browser, self::VISITOR);
        $crawler = $browser->request('GET', '/en/report/result/' . self::TIME . '?photo=1');
        $browser->submit($crawler->filter('form[data-testid="content-report-form"]')->form(), ['content_report_form[reason]' => 'inappropriate_photo']);

        // The cover goes: photo 2 becomes the cover, photo 3 moves up
        $this->removePhoto($browser, self::COVER);
        self::assertSame(self::SECOND, $this->connection()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => self::TIME]));
        self::assertSame([['path' => self::THIRD, 'position' => 2]], $this->connection()->fetchAllAssociative('SELECT path, position FROM result_photo WHERE puzzle_solving_time_id = :id', ['id' => self::TIME]));
        self::assertFalse($filesystem->fileExists(self::COVER));
        self::assertTrue($filesystem->fileExists(self::SECOND));
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM moderation_action WHERE action_type = 'result_photo_removed' AND target_player_id = :player", ['player' => self::OWNER]));

        // A photo the result no longer has changes nothing
        $this->removePhoto($browser, self::COVER);
        self::assertSame(1, $this->number("SELECT COUNT(*) FROM moderation_action WHERE action_type = 'result_photo_removed'"));

        // One of the others goes
        $this->removePhoto($browser, self::THIRD);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM result_photo WHERE puzzle_solving_time_id = :id', ['id' => self::TIME]));
        self::assertFalse($filesystem->fileExists(self::THIRD));
        self::assertTrue($this->photosPublic(self::TIME));

        // The last one goes: no photo, no "Show to others" - a cover the result gets later is decided again
        $this->removePhoto($browser, self::SECOND);
        self::assertNull($this->connection()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => self::TIME]));
        self::assertNull($this->photosPublic(self::TIME));

        // A player cannot
        TestingLogin::asPlayer($browser, self::OWNER);
        $browser->request('POST', '/admin/moderation/result/' . self::TIME . '/remove-photo', ['path' => self::SECOND, '_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testEditProfileSetsTheDefaultAndShowsOlderPhotosOnRequest(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::OWNER);
        $olderBefore = self::getContainer()->get(GetOlderPrivateResultPhotos::class)->countFor(self::OWNER);

        $this->seedPhotos();
        // Switched off by hand: the bulk leaves it off
        $this->seedPhotos(PuzzleSolvingTimeFixture::TIME_01, public: false, prefix: 'off');
        self::assertSame($olderBefore + 3, self::getContainer()->get(GetOlderPrivateResultPhotos::class)->countFor(self::OWNER));

        $crawler = $browser->request('GET', '/en/settings/privacy');
        $this->assertResponseIsSuccessful();
        $card = $crawler->filter('[data-testid="result-photos-settings"]');
        self::assertCount(1, $card);
        self::assertNull($card->filter('input[type="checkbox"][name="show_new_photos"]')->attr('checked'));

        // The default: publishes nothing by itself
        $browser->submit($card->filter('form')->first()->form(), ['show_new_photos' => '1']);
        $this->assertResponseRedirects('/en/settings/privacy#result-photos');
        self::assertTrue((bool) $this->connection()->fetchOne('SELECT show_new_result_photos FROM player WHERE id = :id', ['id' => self::OWNER]));
        self::assertNull($this->photosPublic(self::TIME));

        // The switch submits itself through Turbo: a toast, the page stays where it is (no redirect to its top)
        $crawler = $browser->request('GET', '/en/settings/privacy');
        $token = $crawler->filter('[data-testid="result-photos-settings"] form')->first()->filter('input[name="_token"]')->attr('value');
        $browser->request('POST', '/en/result-photos/default', ['show_new_photos' => '0', '_token' => $token], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('text/vnd.turbo-stream.html', (string) $browser->getResponse()->headers->get('Content-Type'));
        self::assertStringContainsString('target="toast-container"', (string) $browser->getResponse()->getContent());
        self::assertFalse((bool) $this->connection()->fetchOne('SELECT show_new_result_photos FROM player WHERE id = :id', ['id' => self::OWNER]));
        $browser->request('POST', '/en/result-photos/default', ['show_new_photos' => '1', '_token' => $token], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertTrue((bool) $this->connection()->fetchOne('SELECT show_new_result_photos FROM player WHERE id = :id', ['id' => self::OWNER]));

        $crawler = $browser->request('GET', '/en/settings/privacy');
        $button = $crawler->filter('[data-testid="show-older-result-photos"]');
        self::assertStringContainsString((string) ($olderBefore + 3), $button->closest('form')?->filter('.ns-row-label')->text() ?? '');
        $browser->submit($button->form());
        $this->assertResponseRedirects('/en/settings/privacy#result-photos');

        self::assertTrue($this->photosPublic(self::TIME));
        self::assertFalse($this->photosPublic(PuzzleSolvingTimeFixture::TIME_01));
        self::assertSame(0, self::getContainer()->get(GetOlderPrivateResultPhotos::class)->countFor(self::OWNER));
        // Only their own results as the tracker
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM result_media rm JOIN puzzle_solving_time pst ON pst.id = rm.puzzle_solving_time_id WHERE pst.player_id <> :id', ['id' => self::OWNER]));

        $crawler = $browser->followRedirect();
        self::assertCount(0, $crawler->filter('[data-testid="show-older-result-photos"]'));
        self::assertStringContainsString('are now shown to others', $crawler->text());
    }

    private function removePhoto(KernelBrowser $browser, string $path): void
    {
        $crawler = $browser->request('GET', '/admin/moderation');
        $token = $crawler->filter('[data-testid="content-report-photos"] input[name="_token"]')->first()->attr('value');

        $browser->request('POST', '/admin/moderation/result/' . self::TIME . '/remove-photo', ['path' => $path, '_token' => $token]);
        $this->assertResponseRedirects();
    }

    private function seedPhotos(string $timeId = self::TIME, null|bool $public = null, string $prefix = 'visible'): void
    {
        $connection = $this->connection();
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :cover WHERE id = :id', [
            'cover' => 'players/' . self::OWNER . '/' . $prefix . '-cover.jpg',
            'id' => $timeId,
        ]);

        foreach (['second' => 2, 'third' => 3] as $name => $position) {
            $connection->executeStatement(
                'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (gen_random_uuid(), :id, :path, :position, NULL, ' . TestClock::SQL_NOW . ')',
                ['id' => $timeId, 'path' => 'players/' . self::OWNER . '/' . $prefix . '-' . $name . '.jpg', 'position' => $position],
            );
        }

        if ($public !== null) {
            $connection->executeStatement(
                'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, :public, ' . TestClock::SQL_NOW . ')',
                ['id' => $timeId, 'public' => $public ? 'true' : 'false'],
            );
        }
    }

    private function photosPublic(string $timeId): null|bool
    {
        // pdo_pgsql answers a boolean false as false - the same as "no row"
        $value = $this->connection()->fetchOne('SELECT photos_public::int FROM result_media WHERE puzzle_solving_time_id = :id', ['id' => $timeId]);

        return $value === false ? null : $value === 1 || $value === '1';
    }

    private function profileResults(KernelBrowser $browser): string
    {
        $component = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => self::OWNER], $browser);
        $component->setRouteLocale('en');

        return $component->render()->toString();
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    private function uploadedPhoto(KernelBrowser $browser): string
    {
        $image = imagecreatetruecolor(40, 30);
        assert($image !== false);
        imagefilledrectangle($image, 0, 0, 39, 29, (int) imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        ob_start();
        imagejpeg($image);
        $photo = (string) ob_get_clean();

        $browser->request('POST', '/en/photo-upload', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/en/puzzle-add',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: (string) json_encode(['bytes' => strlen($photo), 'type' => 'image/jpeg', 'name' => 'finished.jpg']));
        $this->assertResponseIsSuccessful();

        /** @var array{token: string, url: string} $answer */
        $answer = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertSame(1, preg_match('~/tmp-uploads/([0-9a-f-]{36})/~', $answer['url'], $match));
        $container = self::getContainer();
        $container->get(Filesystem::class)->write($container->get(PhotoStash::class)->objectKey($match[1], $answer['token']), $photo);

        return $answer['token'];
    }

    /**
     * @return array<string, string>
     */
    private function newPuzzleSubmission(Crawler $crawler, string $name): array
    {
        return [
            '_token' => (string) $crawler->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => $name,
            'puzzlePiecesCount' => '500',
            'timeHours' => '0',
            'timeMinutes' => '41',
            'timeSeconds' => '13',
            'finishedAt' => '12.07.2026',
            'collection' => '__system_collection__',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function editSubmission(Crawler $crawler, string $puzzleId): array
    {
        return [
            '_token' => (string) $crawler->filter('input[name="edit_puzzle_solving_time_form[_token]"]')->attr('value'),
            'mode' => 'speed_puzzling',
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => $puzzleId,
            'timeHours' => '0',
            'timeMinutes' => '41',
            'timeSeconds' => '13',
            'finishedAt' => '12.07.2026',
        ];
    }

    /**
     * @return array{time_id: string, new_puzzle_id: string}
     */
    private function ids(Crawler $crawler): array
    {
        return [
            'time_id' => (string) $crawler->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => (string) $crawler->filter('input[name="new_puzzle_id"]')->attr('value'),
        ];
    }

    /**
     * @param array<string, string> $parameters
     */
    private function number(string $sql, array $parameters = []): int
    {
        $value = $this->connection()->fetchOne($sql, $parameters);
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}

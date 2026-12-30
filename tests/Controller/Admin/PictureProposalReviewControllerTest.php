<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Results\ModerationBrandOption;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use SpeedPuzzling\Web\Tests\ScriptHarnessProcess;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Component\DomCrawler\Crawler;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Entity\PuzzleModerationDecision;
use SpeedPuzzling\Web\Message\EscalateModerationItem;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Query\GetAdminQueueCounts;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Query\GetPuzzleChangeRequests;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Controller\Admin\DecidePictureProposalController;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\ProposedPicturePlace;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestFilter;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/puzzle-approvals.md "Picture proposals": the queue's source / tag filters, the picture review grid
 * (moderators only, surest first) and its decisions - the existing approve / reject messages, one card at a time.
 */
final class PictureProposalReviewControllerTest extends WebTestCase
{
    private const string SCRIPT = __DIR__ . '/../../puzzle-record-harness.mjs';

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_03;

    private const string OTHER_PUZZLE = PuzzleFixture::PUZZLE_1000_04;

    private const array IMAGES = [
        PuzzleFixture::PUZZLE_1000_03 => 'box-1000-03-018d0003-cccc0001.jpg',
        PuzzleFixture::PUZZLE_1000_04 => 'box-1000-04-018d0003-cccc0002.jpg',
    ];

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // One container for the whole test - the in-memory storage keeps what a request wrote
        $this->browser->disableReboot();

        foreach (self::IMAGES as $puzzleId => $image) {
            self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => $image, 'id' => $puzzleId]);
            $this->filesystem()->write($image, 'original picture of ' . $puzzleId);
        }
    }

    public function testAnonymousIsSentToSignIn(): void
    {
        $this->browser->request('GET', '/admin/puzzle-change-requests/pictures');

        self::assertResponseRedirects('/login?return=/admin/puzzle-change-requests/pictures');
    }

    public function testAPlayerIsForbidden(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/admin/puzzle-change-requests/pictures');
        self::assertResponseStatusCodeSame(403);

        $this->browser->request('POST', '/admin/puzzle-change-requests/' . Uuid::uuid7()->toString() . '/picture-decision', ['decision' => 'approve']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheQueueFiltersBySourceAndTag(): void
    {
        $crop = $this->pipelineProposal(self::PUZZLE, 0.93);
        $this->signInModerator();

        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests?source=image_pipeline');
        self::assertResponseIsSuccessful();
        self::assertSame([$crop], $this->listedRequestIds($crawler->filter('.list-group-item')->extract(['href'])));
        self::assertSelectorTextContains('[data-role="source-badge"]', 'Image pipeline');
        self::assertSelectorTextContains('[data-role="confidence"]', '93.0 %');
        // The tabs keep the filter
        self::assertSelectorExists('[data-testid="queue-states"] a[href*="tab=rejected"][href*="source=image_pipeline"]');

        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests?tag=artwork_crop');
        self::assertSame([$crop], $this->listedRequestIds($crawler->filter('.list-group-item')->extract(['href'])));

        // A player's proposals only - the fixtures' pending ones, not the crop
        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests?source=player');
        $listed = $this->listedRequestIds($crawler->filter('.list-group-item')->extract(['href']));
        self::assertNotContains($crop, $listed);
        self::assertNotEmpty($listed);

        // Unknown values switch the filter off instead of failing
        $this->browser->request('GET', '/admin/puzzle-change-requests?source=robot&tag=' . urlencode('not a tag'));
        self::assertResponseIsSuccessful();
    }

    public function testTheGridShowsTheSurestProposalFirstWithBothPictures(): void
    {
        $unsure = $this->pipelineProposal(self::OTHER_PUZZLE, 0.61);
        $sure = $this->pipelineProposal(self::PUZZLE, 0.98);
        $this->signInModerator();

        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['picture-proposal-' . $sure, 'picture-proposal-' . $unsure],
            $crawler->filter('[data-testid="picture-proposal"]')->extract(['id']),
        );
        self::assertSelectorExists('#picture-proposal-' . $sure . ' [data-role="current-picture"] img[loading="lazy"]');
        self::assertSelectorExists('#picture-proposal-' . $sure . ' [data-role="proposed-picture"] img[loading="lazy"]');
        self::assertSelectorTextContains('#picture-proposal-' . $sure . ' [data-role="model-version"]', 'artwork-crop 1.0.0');
        self::assertSelectorExists('[data-controller="picture-review"]');
        self::assertSelectorTextContains('[data-role="key-hints"]', '1 to 5');
        // One tap each, always in the same order, and none of them stands out
        self::assertSame(['1', '2', '3', '4'], $crawler->filter('#picture-proposal-' . $sure . ' button[data-picture-review-number]')->extract(['data-picture-review-number']));
        self::assertSame(['proposed', 'proposed_old_is_box', 'proposed_is_box', 'keep'], $crawler->filter('#picture-proposal-' . $sure . ' button[name="decision"]')->extract(['value']));
        self::assertSelectorNotExists('#picture-proposal-' . $sure . ' .btn-primary, #picture-proposal-' . $sure . ' .btn-success');
        // The player's proposal of a picture in the fixtures has no tag - not among the artwork crops
        self::assertSelectorTextContains('[data-role="picture-total"]', '2 pending');
    }

    public function testACardSaysWhenAnotherPictureWaitsForThePuzzle(): void
    {
        $this->signInModerator();
        $this->pipelineProposal(PuzzleFixture::PUZZLE_1000_03, 0.9);
        $this->browser->request('GET', '/admin/puzzle-change-requests/pictures');
        self::assertSelectorNotExists('[data-role="another-picture-waits"]');

        // A player's photo of the same box
        $other = $this->pipelineProposal(PuzzleFixture::PUZZLE_1000_03, 0.8);
        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures');
        self::assertCount(2, $crawler->filter('[data-role="another-picture-waits"]'));

        // Side by side on the request's own page
        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/' . $other);
        self::assertCount(1, $crawler->filter('[data-label="Image"] [data-role="other-proposal"]'));
    }

    public function testApprovingFromTheGridAppliesOnlyThePictureAndAnswersWithTheCard(): void
    {
        $changeRequestId = $this->pipelineProposal(self::PUZZLE, 0.95);
        $nameBefore = $this->puzzles()->get(self::PUZZLE)->name;
        $this->signInModerator();

        $form = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures')
            ->filter('#picture-proposal-' . $changeRequestId . ' button[name="decision"][value="proposed"]')
            ->form();
        $this->browser->submit($form, [], ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml']);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        $answer = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('<turbo-stream action="replace" target="picture-proposal-' . $changeRequestId . '">', $answer);
        self::assertStringContainsString('data-status="approved"', $answer);

        $changeRequest = $this->changeRequests()->get($changeRequestId);
        self::assertSame(PuzzleReportStatus::Approved, $changeRequest->status);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $changeRequest->reviewedBy?->id->toString());

        $puzzle = $this->puzzles()->get(self::PUZZLE);
        self::assertNotSame(self::IMAGES[self::PUZZLE], $puzzle->image);
        self::assertSame($nameBefore, $puzzle->name);
        // The old picture stays, and its archive copy was kept
        self::assertTrue($this->filesystem()->fileExists(self::IMAGES[self::PUZZLE]));
        self::assertNotNull($changeRequest->originalArchivePath);

        $decision = $this->decisionOf($changeRequestId, PuzzleModerationAction::ChangeRequestApproved);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $decision->decidedById?->toString());
        self::assertSame(MergeDecisionSource::AdminUi, $decision->source);
    }

    public function testRejectingWithoutJavascriptUsesTheDefaultReasonAndReturnsToTheGrid(): void
    {
        $changeRequestId = $this->pipelineProposal(self::PUZZLE, 0.7);
        $this->signInModerator();

        $form = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures?page=1')
            ->filter('#picture-proposal-' . $changeRequestId . ' button[data-picture-review-number="4"]')
            ->form();
        $this->browser->submit($form);

        self::assertResponseRedirects('/admin/puzzle-change-requests/pictures?tag=artwork_crop', 303);

        $changeRequest = $this->changeRequests()->get($changeRequestId);
        self::assertSame(PuzzleReportStatus::Rejected, $changeRequest->status);
        self::assertSame(DecidePictureProposalController::DEFAULT_REJECTION_REASON, $changeRequest->rejectionReason);
        self::assertSame(self::IMAGES[self::PUZZLE], $this->puzzles()->get(self::PUZZLE)->image);
        $this->decisionOf($changeRequestId, PuzzleModerationAction::ChangeRequestRejected);
    }

    public function testADecidedCardIsNotDecidedAgain(): void
    {
        $changeRequestId = $this->pipelineProposal(self::PUZZLE, 0.7);
        $this->signInModerator();

        $form = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures')
            ->filter('#picture-proposal-' . $changeRequestId . ' button[name="decision"][value="proposed"]')
            ->form();
        $this->browser->submit($form, [], ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();

        // The same card again (another tab) - refused, the decision stands
        $this->browser->submit($form, ['decision' => 'keep'], ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('data-role="decision-message"', (string) $this->browser->getResponse()->getContent());
        self::assertSame(PuzzleReportStatus::Approved, $this->changeRequests()->get($changeRequestId)->status);
    }

    public function testAProposalOfAnOlderPictureCannotBeApprovedFromTheGrid(): void
    {
        $changeRequestId = $this->pipelineProposal(self::PUZZLE, 0.99, fingerprint: PuzzleImageFingerprint::of('an-older-picture.jpg'));
        $this->signInModerator();

        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures');
        self::assertSelectorExists('#picture-proposal-' . $changeRequestId . ' [data-role="picture-changed"]');
        self::assertSelectorExists('#picture-proposal-' . $changeRequestId . ' button[value="proposed"][disabled]');

        // Sent anyway - refused before anything is dispatched
        foreach (['proposed', 'proposed_old_is_box', 'proposed_is_box'] as $answer) {
            $this->decide($crawler, $changeRequestId, $answer);
            self::assertResponseStatusCodeSame(422);
        }

        self::assertSame(PuzzleReportStatus::Pending, $this->changeRequests()->get($changeRequestId)->status);

        // Keeping the newer picture is the one answer left
        self::assertSelectorExists('#picture-proposal-' . $changeRequestId . ' button[value="keep"]:not([disabled])');
        $this->decide($crawler, $changeRequestId, 'keep');
        self::assertResponseIsSuccessful();
        self::assertSame(PuzzleReportStatus::Rejected, $this->changeRequests()->get($changeRequestId)->status);
    }

    public function testARequestProposingMoreThanAPictureIsDecidedOnItsOwnPageOnly(): void
    {
        $changeRequestId = $this->pipelineProposal(self::PUZZLE, 0.9, proposedName: 'A better name');
        $this->signInModerator();

        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures');
        $card = '#picture-proposal-' . $changeRequestId;
        self::assertSelectorTextContains($card . ' [data-role="also-proposes"]', 'Also proposes: Name');
        self::assertSelectorExists($card . ' [data-role="also-proposes"] a[href$="/admin/puzzle-change-requests/' . $changeRequestId . '"]');
        self::assertCount(4, $crawler->filter($card . ' button[data-picture-review-number][disabled]'));
        self::assertSelectorExists($card . ' button[data-role="reject-with-reason"][disabled]');
        self::assertSelectorExists($card . ' textarea[name="rejection_reason"][disabled]');

        // Sent anyway - neither approve (the name would be dropped) nor reject (the name would be refused) goes through
        foreach (['proposed', 'proposed_is_box', 'keep'] as $answer) {
            $this->decide($crawler, $changeRequestId, $answer);
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString('proposes more than a picture', (string) $this->browser->getResponse()->getContent());
        }

        self::assertSame(PuzzleReportStatus::Pending, $this->changeRequests()->get($changeRequestId)->status);
    }

    public function testTheCardSaysWhatGoesToTheHistoryAndTheBoxPictureTapTellsThePlayer(): void
    {
        $changeRequestId = $this->pipelineProposal(self::PUZZLE, 0.9);
        $this->signInModerator();
        $card = '#picture-proposal-' . $changeRequestId;

        $this->browser->request('GET', '/admin/puzzle-change-requests/pictures');
        self::assertSelectorTextContains($card . ' [data-role="box-picture-now"]', 'No box picture of its own yet');
        self::assertSelectorTextNotContains($card . ' button[value="proposed_is_box"]', 'history');

        PuzzlePictureSeeding::picture($this->database(), self::PUZZLE, 'the-box-of-today.jpg');
        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures');
        self::assertSelectorTextContains($card . ' [data-role="box-picture-now"]', 'Box picture now');

        foreach (['proposed_old_is_box', 'proposed_is_box'] as $answer) {
            self::assertSelectorTextContains($card . ' button[value="' . $answer . '"]', 'The current box picture goes to the history.');
        }

        // Somebody changed it after the card was shown: what the card said is not true any more
        $this->database()->executeStatement("UPDATE puzzle_picture SET path = 'another-one.jpg' WHERE path = 'the-box-of-today.jpg'");
        $this->decide($crawler, $changeRequestId, 'proposed_is_box');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('changed meanwhile', (string) $this->browser->getResponse()->getContent());
        self::assertSame(PuzzleReportStatus::Pending, $this->changeRequests()->get($changeRequestId)->status);

        // The card came back with the one there is now
        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures');
        $this->decide($crawler, $changeRequestId, 'proposed_is_box');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('as its box picture now', (string) $this->browser->getResponse()->getContent());
        self::assertSame(self::IMAGES[self::PUZZLE], $this->puzzles()->get(self::PUZZLE)->image);
        self::assertNotSame(['another-one.jpg'], array_column(PuzzlePictureSeeding::rows($this->database(), self::PUZZLE), 'path'));

        // The request's page: the picture was taken, beside the main one
        $this->browser->request('GET', '/admin/puzzle-change-requests/' . $changeRequestId);
        self::assertSelectorTextContains('body', 'Box picture');
        self::assertSelectorTextNotContains('body', 'The reviewer also changed');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'your picture is now the picture of the box');
    }

    /**
     * @return iterable<string, array{array<string, null|string>}>
     */
    public static function puzzlesThatGetNoBoxPicture(): iterable
    {
        yield 'its picture is hidden' => [['hide_image_until' => '2099-01-01 00:00:00']];
        yield 'kept secret by a competition' => [['hide_until' => '2099-01-01 00:00:00', 'approved' => 'false']];
        yield 'no main picture yet' => [['image' => null]];
    }

    /**
     * @param array<string, null|string> $puzzle
     */
    #[DataProvider('puzzlesThatGetNoBoxPicture')]
    public function testTwoAnswersAreLeftWithoutAPictureToStandBesideAndTheServerRefusesTheOthers(array $puzzle): void
    {
        $changeRequestId = $this->pipelineProposal(self::PUZZLE, 0.9, fromPlayer: true);
        $hidden = array_key_exists('image', $puzzle) === false;
        $this->database()->update('puzzle', $puzzle, ['id' => self::PUZZLE]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        // An admin, who sees and corrects a secret puzzle before its reveal
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures?tag=all');
        self::assertSame(['proposed', 'keep'], $crawler->filter('#picture-proposal-' . $changeRequestId . ' button[name="decision"]')->extract(['value']));

        if ($hidden === false) {
            return;
        }

        foreach (['proposed_old_is_box', 'proposed_is_box'] as $answer) {
            $this->decide($crawler, $changeRequestId, $answer);
            self::assertResponseStatusCodeSame(422, $answer);
        }

        self::assertSame(PuzzleReportStatus::Pending, $this->changeRequests()->get($changeRequestId)->status);
        self::assertSame([], PuzzlePictureSeeding::rows($this->database(), self::PUZZLE));
        self::assertSame(self::IMAGES[self::PUZZLE], $this->puzzles()->get(self::PUZZLE)->image);
    }

    public function testTheRequestsOwnPageHasTheSameAnswersAndTheHistoryPutsBothPicturesBack(): void
    {
        $changeRequestId = $this->pipelineProposal(self::PUZZLE, 0.9, proposedName: 'A better name');
        $this->signInModerator();

        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/' . $changeRequestId);
        self::assertResponseIsSuccessful();
        self::assertSame(['proposed', 'proposed_old_is_box', 'proposed_is_box', 'keep'], $crawler->filter('.picture-answers input[type="radio"]')->extract(['value']));
        self::assertSelectorExists('.picture-answers input[value="proposed"][checked]');

        // The page's summary counts the three ways the picture goes in, and nothing else of the puzzle
        $answer = static fn (string $value): array => ['tap' => '.picture-answers input[value="' . $value . '"]'];
        $steps = ScriptHarnessProcess::run(self::SCRIPT, [
            'html' => $crawler->filter('form[data-controller~="puzzle-record"]')->outerHtml(),
            'steps' => [
                $answer('proposed_old_is_box'),
                $answer('keep'),
                $answer('proposed_is_box'),
                $answer('proposed'),
                ['photo' => '[data-label="Image"] .file-drop-area'],
                $answer('proposed'),
            ],
        ]);
        self::assertIsArray($steps);
        $goesIn = ['Names Proposed', 'Image Proposed'];
        self::assertSame([$goesIn, $goesIn, ['Names Proposed'], $goesIn, $goesIn, ['Names Proposed', 'Image Your edit'], $goesIn], array_column($steps, 'changes'));
        self::assertSame([null, null, 'Image', null, null, null, null], array_column($steps, 'kept'));
        // "Use proposed" is the way back from the current picture and from an own photo - beside the second or third answer it
        // would change the pick. A tap on the answer already picked drops the own photo
        self::assertSame(
            [['Keep current'], ['Use proposed'], ['Keep current'], ['Keep current'], ['Use proposed', 'Keep current'], ['Keep current']],
            array_column($steps, 'offers'),
        );

        $form = $crawler->selectButton('Approve and save')->form();
        $name = $crawler->filter('.picture-answers input[type="radio"]')->first()->attr('name');
        self::assertNotNull($name);
        $this->browser->submit($form, [$name => 'proposed_old_is_box']);
        self::assertResponseRedirects('/admin/puzzle-change-requests');

        $now = $this->puzzles()->get(self::PUZZLE);
        self::assertSame('A better name', $now->name);
        self::assertNotSame(self::IMAGES[self::PUZZLE], $now->image);
        [$box] = PuzzlePictureSeeding::rows($this->database(), self::PUZZLE);
        self::assertSame('original picture of ' . self::PUZZLE, $this->filesystem()->read($box['path']));

        $crawler = $this->browser->request('GET', '/admin/puzzles/' . self::PUZZLE . '/history');
        $this->browser->submit($crawler->filter('[data-role="put-both-pictures-back"]')->form());
        self::assertResponseRedirects('/admin/puzzles/' . self::PUZZLE . '/history');
        $this->browser->followRedirect();
        self::assertSelectorTextContains('body', 'Both pictures are back');

        self::assertSame([], PuzzlePictureSeeding::rows($this->database(), self::PUZZLE));
        self::assertSame('original picture of ' . self::PUZZLE, $this->filesystem()->read((string) $this->puzzles()->get(self::PUZZLE)->image));
    }

    public function testTheCardsSayWhatThePlayerMeantAndTheOrderStays(): void
    {
        $crop = $this->pipelineProposal(self::PUZZLE, 0.98);
        $main = $this->pipelineProposal(self::PUZZLE, 0.9, fromPlayer: true);
        $box = $this->pipelineProposal(self::PUZZLE, 0.8, fromPlayer: true, place: ProposedPicturePlace::Box);
        $this->signInModerator();

        // Both pictures a player sent at once are two cards, each with its four answers
        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/pictures');
        $meant = static fn (string $id): array => $crawler->filter('#picture-proposal-' . $id . ' button[name="decision"]')->reduce(
            static fn (Crawler $button): bool => $button->filter('[data-role="player-suggestion"]')->count() === 1,
        )->extract(['value']);
        self::assertSame([[], ['proposed'], ['proposed_is_box']], [$meant($crop), $meant($main), $meant($box)]);
        self::assertSame(['1', '2', '3', '4'], $crawler->filter('#picture-proposal-' . $box . ' button[data-picture-review-number]')->extract(['data-picture-review-number']));
        self::assertSelectorTextContains('#picture-proposal-' . $box . ' [data-role="player-suggestion"]', "Player's suggestion");

        // The request's own page starts with it, and tells the other pictures apart
        $crawler = $this->browser->request('GET', '/admin/puzzle-change-requests/' . $box);
        self::assertSelectorExists('.picture-answers input[value="proposed_is_box"][checked]');
        self::assertStringContainsString('as the main picture', $crawler->filter('[data-label="Image"] [data-role="other-proposal"]')->text());
        self::assertSelectorNotExists('[data-role="changed-since"]');

        $answer = static fn (string $value): array => ['tap' => '.picture-answers input[value="' . $value . '"]'];
        $steps = ScriptHarnessProcess::run(self::SCRIPT, [
            'html' => $crawler->filter('form[data-controller~="puzzle-record"]')->outerHtml(),
            'steps' => [$answer('keep'), $answer('proposed'), $answer('proposed_is_box')],
        ]);
        self::assertIsArray($steps);
        self::assertSame(
            [['Image Proposed'], 'Nothing on the puzzle changes - approving only closes the request.Proposed, but not applied: Image', ['Image Proposed'], ['Image Proposed']],
            array_column($steps, 'changes'),
        );

        $this->browser->submit($crawler->selectButton('Approve and save')->form());
        self::assertResponseRedirects('/admin/puzzle-change-requests');
        self::assertSame(self::IMAGES[self::PUZZLE], $this->puzzles()->get(self::PUZZLE)->image);
        self::assertCount(1, PuzzlePictureSeeding::rows($this->database(), self::PUZZLE));
        self::assertSame('PuzzleChangeRequestApproved', $this->database()->fetchOne('SELECT type FROM notification WHERE target_change_request_id = ?', [$box]));
    }

    public function testAPhotoOfTheBoxOfAHiddenPuzzleWaitsOutsideTheQueueUntilThePuzzleIsShown(): void
    {
        $queue = '/admin/puzzle-change-requests/pictures?tag=all';
        $box = $this->pipelineProposal(self::PUZZLE, 0.8, fromPlayer: true, place: ProposedPicturePlace::Box);
        $main = $this->pipelineProposal(self::PUZZLE, 0.8, fromPlayer: true);
        // Admins see a secret puzzle too - nothing may ask them for an answer either
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $waiting = function () use ($queue): array {
            $cards = $this->listedRequestIds($this->browser->request('GET', $queue)->filter('[data-testid="picture-proposal"] a[href*="/admin/puzzle-change-requests/"]')->extract(['href']));
            $listed = $this->listedRequestIds($this->browser->request('GET', '/admin/puzzle-change-requests')->filter('a[href*="/admin/puzzle-change-requests/"]')->extract(['href']));

            $brandId = $this->puzzles()->get(self::PUZZLE)->manufacturer?->id->toString();
            $requests = self::getContainer()->get(GetPuzzleChangeRequests::class);
            $ofBrand = static fn (bool $pictures): int => array_find(
                $requests->brands(PuzzleReportStatus::Pending, new PuzzleChangeRequestFilter(), includeSecret: true, onlyWithProposedImage: $pictures),
                static fn (ModerationBrandOption $brand): bool => $brand->manufacturerId === $brandId,
            )->count ?? 0;

            return [$cards, $listed, [
                self::getContainer()->get(GetAdminQueueCounts::class)->forViewer(true)->changeRequests,
                $requests->countByStatus(includeSecret: true)['pending'],
                $requests->countPendingPictureProposals(new PuzzleChangeRequestFilter(), includeSecret: true),
                $ofBrand(false),
                $ofBrand(true),
                self::getContainer()->get(GetAdminQueueCounts::class)->forViewer(true)->escalations ?? 0,
                self::getContainer()->get(GetModerationEscalations::class)->countWaitingForTeam(),
                count(self::getContainer()->get(GetModerationEscalations::class)->waitingForTeam()),
            ]];
        };
        // "Not sure": the team's list must not ask about it either
        $messageBus = self::getContainer()->get(MessageBusInterface::class);
        $messageBus->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_REGULAR));
        $messageBus->dispatch(new EscalateModerationItem(Uuid::uuid7()->toString(), EscalationSubject::ChangeRequest, $box, PlayerFixture::PLAYER_REGULAR, null));
        [$cards, $listed, $counts] = $waiting();
        self::assertContains($box, $cards);
        self::assertContains($box, $listed);

        foreach (['hide_image_until', 'hide_until'] as $column) {
            $this->database()->update('puzzle', [$column => '2099-01-01 00:00:00'], ['id' => self::PUZZLE]);
            [$cardsNow, $listedNow, $countsNow] = $waiting();
            self::assertNotContains($box, $cardsNow, $column);
            self::assertNotContains($box, $listedNow, $column);
            self::assertContains($main, $cardsNow, 'A main picture may come');
            self::assertContains($main, $listedNow, 'A main picture may come');
            self::assertSame(array_map(static fn (int $count): int => $count - 1, $counts), $countsNow, $column);

            // Its own page says why it has to wait, and offers nothing by itself
            $this->browser->request('GET', '/admin/puzzle-change-requests/' . $box);
            self::assertSelectorTextContains('[data-role="box-picture-now"]', 'Leave it until the puzzle is out');
            self::assertSelectorNotExists('[data-role="player-suggestion"], [data-role="use-proposed"]');
            self::assertSelectorExists('.picture-answers input[value="keep"][checked]');
            // The time is over: back by itself, nobody touches the puzzle or the request
            $this->database()->update('puzzle', [$column => TestClock::now()->modify('-1 second')->format('Y-m-d H:i:s')], ['id' => self::PUZZLE]);
            self::assertSame([$cards, $listed, $counts], $waiting(), $column);
        }
    }

    public function testADecisionWithoutAValidTokenIsRefused(): void
    {
        $changeRequestId = $this->pipelineProposal(self::PUZZLE, 0.9);
        $this->signInModerator();

        $this->browser->request('POST', '/admin/puzzle-change-requests/' . $changeRequestId . '/picture-decision', [
            '_token' => 'not-the-token',
            'decision' => 'approve',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(PuzzleReportStatus::Pending, $this->changeRequests()->get($changeRequestId)->status);
    }

    public static function tearDownAfterClass(): void
    {
        ScriptHarnessProcess::stop(self::SCRIPT);
        parent::tearDownAfterClass();
    }

    /**
     * The card's form with this answer, also one the card does not offer.
     */
    private function decide(Crawler $page, string $changeRequestId, string $answer): void
    {
        $form = $page->filter('#picture-proposal-' . $changeRequestId . ' form.picture-answers');
        $fields = ['decision' => $answer];

        foreach ($form->filter('input[type="hidden"]') as $input) {
            assert($input instanceof \DOMElement);
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        $this->browser->request('POST', (string) $form->attr('action'), $fields, server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function signInModerator(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
    }

    private function pipelineProposal(string $puzzleId, float $confidence, null|string $fingerprint = null, null|string $proposedName = null, bool $fromPlayer = false, null|ProposedPicturePlace $place = null): string
    {
        $puzzle = $this->puzzles()->get($puzzleId);
        $id = Uuid::uuid7();
        $proposedImage = 'proposal-' . $id->toString() . '.jpg';
        $this->filesystem()->write($proposedImage, 'cropped picture of ' . $puzzleId);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new PuzzleChangeRequest(
            id: $id,
            puzzle: $puzzle,
            reporter: self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_ADMIN),
            submittedAt: TestClock::now(),
            proposedName: $proposedName ?? $puzzle->name,
            proposedManufacturer: $puzzle->manufacturer,
            proposedPiecesCount: $puzzle->piecesCount,
            proposedEan: $puzzle->ean,
            proposedIdentificationNumber: $puzzle->identificationNumber,
            proposedImage: $proposedImage,
            proposedImageRatio: 1.25,
            originalName: $puzzle->name,
            originalManufacturerId: $puzzle->manufacturer?->id,
            originalPiecesCount: $puzzle->piecesCount,
            originalEan: $puzzle->ean,
            originalIdentificationNumber: $puzzle->identificationNumber,
            originalImage: $puzzle->image,
            source: $fromPlayer ? PuzzleChangeRequestSource::Player : PuzzleChangeRequestSource::ImagePipeline,
            tags: ['artwork_crop'],
            confidence: $confidence,
            modelVersion: 'artwork-crop 1.0.0',
            sourceImageFingerprint: $fromPlayer ? null : ($fingerprint ?? PuzzleImageFingerprint::of(self::IMAGES[$puzzleId])),
            proposedImagePlace: $place,
        ));
        $entityManager->flush();

        return $id->toString();
    }

    /**
     * @param array<mixed> $hrefs
     *
     * @return list<string>
     */
    private function listedRequestIds(array $hrefs): array
    {
        return array_values(array_map(
            static fn (mixed $href): string => is_string($href) ? basename((string) parse_url($href, PHP_URL_PATH)) : '',
            $hrefs,
        ));
    }

    private function decisionOf(string $changeRequestId, PuzzleModerationAction $action): PuzzleModerationDecision
    {
        $decision = self::getContainer()->get(EntityManagerInterface::class)->getRepository(PuzzleModerationDecision::class)
            ->findOneBy(['changeRequestId' => Uuid::fromString($changeRequestId), 'action' => $action]);
        self::assertNotNull($decision);

        return $decision;
    }

    private function filesystem(): Filesystem
    {
        return self::getContainer()->get(Filesystem::class);
    }

    private function changeRequests(): PuzzleChangeRequestRepository
    {
        return self::getContainer()->get(PuzzleChangeRequestRepository::class);
    }

    private function puzzles(): PuzzleRepository
    {
        return self::getContainer()->get(PuzzleRepository::class);
    }
}

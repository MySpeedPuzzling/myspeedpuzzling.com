<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleMergeRequest;
use SpeedPuzzling\Web\Entity\PuzzleModerationDecision;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\DismissHint;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\HintType;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

final class PuzzleMergeRequestControllerTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string FORM = 'puzzle_merge_review_form';

    public function testListIsNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/admin/puzzle-merge-requests');

        $this->assertResponseRedirects('/login?return=/admin/puzzle-merge-requests');
    }

    public function testApproveIsNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);

        $this->assertResponseRedirects('/login');
    }

    public function testRejectIsNotAccessibleByAnonymous(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/admin/puzzle-merge-requests/00000000-0000-0000-0000-000000000000/reject');

        $this->assertResponseRedirects('/login');
    }

    public function testTheReviewKeepsThePuzzleWithTheMostTimesAndPrefillsTheMergedOne(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '[data-merge-review-target="card"]');

        $values = $crawler->filter('form[data-controller~="merge-review"]')->form()->getValues();
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $values[self::FORM . '[survivorPuzzleId]']);
        // The names editor: the survivor's main title, the other puzzle's one click from being the main title
        self::assertSame('Puzzle 1', $values[self::FORM . '[names][name]']);
        self::assertSame('Puzzle 2', $values[self::FORM . '[names][alternativeNames][0][name]']);
        self::assertSelectorExists('.names-editor [data-action="names-editor#makeMain"]');
        // Every reported puzzle says who added it
        self::assertSelectorCount(2, '[data-role="puzzle-added-by"]');
        self::assertSelectorTextContains('[data-role="puzzle-added-by"]', 'Admin User');
        // A new photo may replace the puzzles' images
        self::assertSelectorExists('.file-drop-area input[name="' . self::FORM . '[puzzlePhoto]"]');
    }

    public function testTheReviewListsTheChangesWaitingForItsPuzzles(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // PuzzleReportFixture: a change of the name and the EAN waits for PUZZLE_500_01, a picture for PUZZLE_500_02
        $crawler = $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);

        self::assertResponseIsSuccessful();
        $waiting = $crawler->filter('[data-role="waiting-changes"]');
        self::assertStringContainsString('Suggestions waiting for these puzzles (2)', $waiting->text());
        self::assertStringContainsString('Main title: Updated Puzzle Name, EAN: + 1234567890123 for Puzzle 1', $waiting->text());
        self::assertStringContainsString('Image for Puzzle 2', $waiting->text());
        self::assertCount(1, $waiting->filter('a[href^="/admin/puzzle-change-requests/' . PuzzleReportFixture::CHANGE_REQUEST_PENDING . '"]'));

        // Decided: nothing to keep in mind any more
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle_merge_request SET status = 'rejected' WHERE id = :id",
            ['id' => PuzzleReportFixture::MERGE_REQUEST_PENDING],
        );
        $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-role="waiting-changes"]');
    }

    public function testTheReviewSaysWhatTheMergeDoesWithPeopleOnBothPuzzles(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);

        self::assertResponseIsSuccessful();
        // Every fixture player has results on both puzzles, none the same time on both
        self::assertSelectorCount(5, '[data-role="merge-overlap-person"]');
        self::assertSelectorNotExists('[data-role="merge-overlap-duplicate"]');
        self::assertSelectorExists('[data-role="merge-overlap-first-try"]');
        // The private player is not revealed to this reviewer: a nameless row
        self::assertSelectorTextContains('[data-role="merge-overlap"]', 'A private player');
        self::assertSelectorTextNotContains('[data-role="merge-overlap"]', 'Jane Smith');
    }

    public function testTheReviewWarnsToVerifyAndMarksTheTrapsThatApply(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-role="merge-traps"]', 'Never assume the proposal is right');
        // Open until the reviewer clicks "Got it"
        self::assertSelectorExists('details[data-role="merge-traps"][open]');
        self::assertSelectorCount(3, '[data-role="merge-traps"] [data-trap]');
        // Both fixture puzzles: 500 pieces, no Wasgij - nothing marked
        self::assertSelectorNotExists('[data-role="merge-trap-applies"]');

        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET name = 'Wasgij Mystery 12', pieces_count = 1000 WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_500_02],
        );
        $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);

        self::assertSelectorExists('[data-trap="wasgij"] [data-role="merge-trap-applies"]');
        self::assertSelectorExists('[data-trap="pieces"] [data-role="merge-trap-applies"]');
        self::assertSelectorNotExists('[data-trap="ean"] [data-role="merge-trap-applies"]');
    }

    public function testTheVerifyBoxStaysCollapsedOnceTheReviewerClickedGotIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DismissHint(PlayerFixture::PLAYER_ADMIN, HintType::ModerationVerifyTraps));

        $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);

        self::assertResponseIsSuccessful();
        // Collapsed to its red line - a click opens it again
        self::assertSelectorExists('details[data-role="merge-traps"]');
        self::assertSelectorNotExists('details[data-role="merge-traps"][open]');
    }

    public function testADecidedRequestHasNoMergePreview(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle_merge_request SET status = 'rejected' WHERE id = :id",
            ['id' => PuzzleReportFixture::MERGE_REQUEST_PENDING],
        );

        $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-role="merge-overlap"]');
        self::assertSelectorNotExists('[data-role="merge-traps"]');
    }

    public function testTheReviewReadsThePuzzlesInOneStatementEachNotOnePerPuzzle(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $this->startCountingQueries($browser);
        $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);
        self::assertResponseIsSuccessful();

        $sql = $this->executedSql($browser);
        // Two reported puzzles: their overviews (GetPuzzleOverview::byIds()) and their stored records (GetPuzzleRecord::byIds())
        self::assertCount(1, array_filter($sql, static fn (string $statement): bool => str_contains($statement, 'puzzle_statistics.fastest_time_team')));
        self::assertCount(1, array_filter($sql, static fn (string $statement): bool => str_contains($statement, 'added_by.code AS added_by_code')));
    }

    public function testTheReviewStartsFromEveryNameInTheLanguagesTheReporterGave(): void
    {
        $browser = self::createClient();
        $mergeRequestId = $this->mergeRequestOfACzechBox($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/admin/puzzle-merge-requests/' . $mergeRequestId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-puzzle-id="' . PuzzleFixture::PUZZLE_500_05 . '"]', 'The name is in Czech');

        // The Czech box keeps its address (more solving times) - its title starts as the main title, in Czech, so the
        // moderator sees there is no English one yet
        $values = $crawler->filter('form[data-controller~="merge-review"]')->form()->getValues();
        self::assertSame(PuzzleFixture::PUZZLE_500_05, $values[self::FORM . '[survivorPuzzleId]']);
        self::assertSame('Kouzelné ráno', $values[self::FORM . '[names][name]']);
        self::assertSame('cs', $values[self::FORM . '[names][nameLanguage]']);
        self::assertSame('Magischer Morgen', $values[self::FORM . '[names][alternativeNames][0][name]']);
        self::assertSame('de', $values[self::FORM . '[names][alternativeNames][0][language]']);
        self::assertSame('Puzzle 4', $values[self::FORM . '[names][alternativeNames][1][name]']);
        self::assertSame('', $values[self::FORM . '[names][alternativeNames][1][language]']);
    }

    public function testApprovingSavesTheNamesTheReviewerSettled(): void
    {
        $browser = self::createClient();
        $mergeRequestId = $this->mergeRequestOfACzechBox($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/admin/puzzle-merge-requests/' . $mergeRequestId . '?return=/admin/puzzle-approvals');
        $form = $crawler->filter('form[data-controller~="merge-review"]')->form();
        $loaded = $form->getPhpValues()[self::FORM] ?? null;
        self::assertIsArray($loaded);

        // The reviewer types the English title, keeps the Czech one, drops the German one and the other puzzle's title
        $browser->request($form->getMethod(), $form->getUri(), [self::FORM => [
            'survivorPuzzleId' => PuzzleFixture::PUZZLE_500_05,
            'names' => [
                'name' => 'Magic Morning',
                'nameLanguage' => '',
                'alternativeNames' => [
                    1 => ['name' => 'Kouzelné ráno', 'language' => 'cs'],
                ],
            ],
            'piecesCount' => '500',
            'recordVersions' => $loaded['recordVersions'],
            '_token' => $loaded['_token'],
        ]]);

        self::assertResponseRedirects('/admin/puzzle-approvals');

        $survivor = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_500_05);
        self::assertSame('Magic Morning', $survivor->name);
        self::assertNull($survivor->nameLanguage);
        self::assertSame([['name' => 'Kouzelné ráno', 'language' => 'cs']], $survivor->alternativeNames);
    }

    public function testTheReviewStartsFromEveryArtistAndSavesTheReviewersChoice(): void
    {
        $browser = self::createClient();
        $container = $browser->getContainer();
        $artists = $container->get(ArtistRepository::class);
        $puzzles = $container->get(PuzzleRepository::class);
        $puzzles->get(PuzzleFixture::PUZZLE_500_04)->changeArtists([$artists->get(ArtistFixture::ARTIST_MILO)]);
        $puzzles->get(PuzzleFixture::PUZZLE_500_05)->changeArtists([$artists->get(ArtistFixture::ARTIST_CLARA)]);
        $container->get(EntityManagerInterface::class)->flush();

        $mergeRequestId = $this->report($browser, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $url = '/admin/puzzle-merge-requests/' . $mergeRequestId;
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        // The artists of both puzzles, the survivor's first (puzzle 5 has the solving times)
        $selected = $crawler->filter('select[name="' . self::FORM . '[artists][]"] option[selected]')->each(
            static fn ($option): string => $option->text(),
        );
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME, ArtistFixture::ARTIST_MILO_NAME], $selected);

        $fields = $crawler->filter('form[data-controller~="merge-review"]')->form()->getPhpValues()[self::FORM] ?? null;
        self::assertIsArray($fields);

        // The reviewer keeps Milo only and adds a new name
        $fields['artists'] = [ArtistFixture::ARTIST_MILO, 'new:Review Painter'];
        $browser->request('POST', $url, [self::FORM => $fields]);

        self::assertResponseRedirects('/admin/puzzle-merge-requests');

        $container->get(EntityManagerInterface::class)->clear();
        $survivor = $container->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_500_05);
        self::assertSame(
            [ArtistFixture::ARTIST_MILO_NAME, 'Review Painter'],
            array_map(static fn ($artist): string => $artist->name, $survivor->artists()),
        );
    }

    public function testAPuzzleSavedWhileTheReviewWasOpenRefusesTheMergeAndKeepsWhatWasTyped(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);
        $form = $crawler->filter('form[data-controller~="merge-review"]')->form();

        // Somebody edits the other puzzle in the meantime
        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $puzzle = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_500_02);
        $puzzle->changeNames('Puzzle 2', null, new PuzzleNames([new PuzzleName('Hádanka 2', 'cs')]), TestClock::now());
        $entityManager->flush();

        $browser->submit($form, [self::FORM . '[names][name]' => 'Typed In The Review']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[data-controller~="merge-review"]', 'This puzzle was changed while you were editing it.');
        self::assertInputValueSame(self::FORM . '[names][name]', 'Typed In The Review');

        $entityManager->clear();
        $mergeRequest = $browser->getContainer()->get(PuzzleMergeRequestRepository::class)->get(PuzzleReportFixture::MERGE_REQUEST_PENDING);
        self::assertSame(PuzzleReportStatus::Pending, $mergeRequest->status);
    }

    public function testACodeTheReviewerAddsFollowsTheRuleOfEveryForm(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);
        $form = $crawler->filter('form[data-controller~="merge-review"]')->form();

        // A catalogue number is no barcode - the codes the puzzles carry pass as they are
        $browser->submit($form, [self::FORM . '[eans][0]' => '6000-5533']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[data-controller~="merge-review"]', '6000-5533');
        self::assertInputValueSame(self::FORM . '[eans][0]', '6000-5533');

        $mergeRequest = $browser->getContainer()->get(PuzzleMergeRequestRepository::class)->get(PuzzleReportFixture::MERGE_REQUEST_PENDING);
        self::assertSame(PuzzleReportStatus::Pending, $mergeRequest->status);
    }

    public function testApprovingKeepsTheNoteInTheHistory(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING);
        $form = $crawler->filter('form[data-controller~="merge-review"]')->form();

        $browser->submit($form, [
            self::FORM . '[names][name]' => 'Merged In The Review',
            self::FORM . '[decisionNote]' => 'Same EAN on both boxes',
        ]);

        self::assertResponseRedirects('/admin/puzzle-merge-requests');

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $decision = $entityManager->getRepository(PuzzleModerationDecision::class)->findOneBy([
            'mergeRequestId' => Uuid::fromString(PuzzleReportFixture::MERGE_REQUEST_PENDING),
        ]);
        self::assertNotNull($decision);
        self::assertSame('Same EAN on both boxes', $decision->note);
        self::assertSame('Merged In The Review', $decision->puzzleName);

        // The editor's list is final: the main title typed over is gone, the other puzzle's title stays
        $survivor = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_500_01);
        self::assertSame([['name' => 'Puzzle 2', 'language' => null]], $survivor->alternativeNames);
    }

    public function testADroppedPhotoIsKeptWhenTheFormIsRefusedAndBecomesTheMergedPuzzlesImage(): void
    {
        $browser = self::createClient();
        // The kept photo lives in the test's in-memory storage - it must survive between the requests
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $url = '/admin/puzzle-merge-requests/' . PuzzleReportFixture::MERGE_REQUEST_PENDING;

        $crawler = $browser->request('GET', $url);
        $values = $crawler->filter('form[data-controller~="merge-review"]')->form()->getPhpValues();
        $fields = $values[self::FORM];
        self::assertIsArray($fields);

        // A catalogue number typed as an EAN - refused, but the photo stays
        $crawler = $browser->request('POST', $url, [self::FORM => ['eans' => ['6000-5533']] + $fields], [self::FORM => ['puzzlePhoto' => $this->photo()]]);

        self::assertResponseStatusCodeSame(422);
        $token = (string) $crawler->filter('input[name="photo_stash[puzzlePhoto]"]')->attr('value');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);

        // Sent again without the bad code and only the token - the kept photo becomes the merged puzzle's image
        $browser->request('POST', $url, [
            self::FORM => $fields,
            'photo_stash' => ['puzzlePhoto' => $token],
        ]);

        self::assertResponseRedirects('/admin/puzzle-merge-requests');

        $survivor = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($survivor->image);

        $filesystem = $browser->getContainer()->get(Filesystem::class);
        self::assertTrue($filesystem->fileExists($survivor->image));
        self::assertStringContainsString('puzzle-1-500', $survivor->image);
        self::assertSame(2.0, $survivor->imageRatio);
        $filesystem->delete($survivor->image);
    }

    /**
     * Puzzle 4 and the Czech box "Kouzelné ráno" with a German name (the one with solving times), reported as the
     * Czech box
     */
    private function photo(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'merge_photo_') . '.jpg';
        $image = imagecreatetruecolor(40, 20);
        assert($image !== false);
        imagejpeg($image, $path);

        return new UploadedFile($path, 'box.jpg', 'image/jpeg', null, true);
    }

    private function mergeRequestOfACzechBox(KernelBrowser $browser): string
    {
        $container = $browser->getContainer();
        $duplicate = $container->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_500_05);
        $duplicate->changeNames('Kouzelné ráno', null, new PuzzleNames([new PuzzleName('Magischer Morgen', 'de')]), TestClock::now());
        $container->get(EntityManagerInterface::class)->flush();

        $mergeRequestId = Uuid::uuid7()->toString();
        $container->get(MessageBusInterface::class)->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: PuzzleFixture::PUZZLE_500_04,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            duplicatePuzzleIds: [PuzzleFixture::PUZZLE_500_05],
            reportedNameLanguages: [PuzzleFixture::PUZZLE_500_05 => 'cs'],
        ));

        return $mergeRequestId;
    }

    public function testAPuzzleMergedSinceTheReportIsReviewedInItsPlace(): void
    {
        $browser = self::createClient();
        $merged = $this->report($browser, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05);
        $withAnother = $this->report($browser, PuzzleFixture::PUZZLE_500_05, PuzzleFixture::PUZZLE_1000_05);
        $this->approve($browser, $merged, PuzzleFixture::PUZZLE_500_04);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/admin/puzzle-merge-requests/' . $withAnother);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-merge-review-target="card"][data-puzzle-id="' . PuzzleFixture::PUZZLE_500_04 . '"]');
        self::assertSelectorExists('[data-merge-review-target="card"][data-puzzle-id="' . PuzzleFixture::PUZZLE_1000_05 . '"]');
        self::assertSelectorTextContains('[data-role="merged-meanwhile"]', 'was merged into');
    }

    public function testARequestWithNothingLeftToMergeCanStillBeRejected(): void
    {
        $browser = self::createClient();
        $container = $browser->getContainer();
        $request = new PuzzleMergeRequest(
            id: Uuid::uuid7(),
            sourcePuzzle: null,
            reporter: $container->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR),
            submittedAt: TestClock::now(),
            // A puzzle deleted without a merge
            reportedDuplicatePuzzleIds: [PuzzleFixture::PUZZLE_500_04, Uuid::uuid7()->toString()],
        );
        $container->get(EntityManagerInterface::class)->persist($request);
        $container->get(EntityManagerInterface::class)->flush();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/admin/puzzle-merge-requests/' . $request->id->toString());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-role="nothing-to-merge"]', 'only one of the reported puzzles is left (1 deleted without a merge)');
        self::assertSelectorNotExists('form[data-controller~="merge-review"]');
        self::assertSelectorExists('button[data-bs-target="#rejectModal"]');
        self::assertSelectorExists('#rejectModal form[action$="/reject"]');
    }

    public function testARequestTheMergeLeftNothingToDoForIsListedAsAlreadyDone(): void
    {
        $browser = self::createClient();
        $merged = $this->report($browser, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05);
        $sameAgain = $this->report($browser, PuzzleFixture::PUZZLE_500_05, PuzzleFixture::PUZZLE_500_04);
        $this->approve($browser, $merged, PuzzleFixture::PUZZLE_500_04);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/admin/puzzle-merge-requests?tab=outdated');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href^="/admin/puzzle-merge-requests/' . $sameAgain . '"]');
        self::assertSelectorTextContains('[data-testid="queue-states"] [aria-current]', 'Already done');

        $browser->request('GET', '/admin/puzzle-merge-requests');
        self::assertSelectorNotExists('a[href^="/admin/puzzle-merge-requests/' . $sameAgain . '"]');

        $browser->request('GET', '/admin/puzzle-merge-requests/' . $sameAgain);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1 ~ .badge', 'Already done');
        self::assertSelectorTextContains('[data-role="outdated"]', 'other merges already joined these puzzles into one');
        self::assertSelectorExists('[data-role="outdated"] a[href="/admin/puzzle-merge-requests/' . $merged . '"]');
        self::assertSelectorNotExists('#rejectModal');
    }

    public function testAnAdminRevertsAnApprovedMergeFromItsPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $mergeRequestId = $this->report($browser, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05);
        $this->approve($browser, $mergeRequestId, PuzzleFixture::PUZZLE_500_04);

        $crawler = $browser->request('GET', '/admin/puzzle-merge-requests/' . $mergeRequestId);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-role="revert"] [data-bs-target="#revertMergeModal"]');

        $browser->submit($crawler->filter('#revertMergeModal form')->form(), ['note' => 'Two different boxes']);

        self::assertResponseRedirects('/admin/puzzle-merge-requests/' . $mergeRequestId);
        $browser->followRedirect();
        self::assertSelectorExists('[data-role="reverted"]');
        self::assertSelectorNotExists('[data-role="revert"]');

        $mergeRequest = $browser->getContainer()->get(PuzzleMergeRequestRepository::class)->get($mergeRequestId);
        self::assertSame(PuzzleReportStatus::Reverted, $mergeRequest->status);
        $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_500_05);
    }

    public function testOnlyAnAdminMayRevert(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $mergeRequestId = $this->report($browser, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05);
        $this->approve($browser, $mergeRequestId, PuzzleFixture::PUZZLE_500_04);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', '/admin/puzzle-merge-requests/' . $mergeRequestId . '/revert');

        self::assertResponseStatusCodeSame(403);
        self::assertSame(
            PuzzleReportStatus::Approved,
            $browser->getContainer()->get(PuzzleMergeRequestRepository::class)->get($mergeRequestId)->status,
        );
    }

    private function report(KernelBrowser $browser, string $sourceId, string $duplicateId): string
    {
        $mergeRequestId = Uuid::uuid7()->toString();
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: $sourceId,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            duplicatePuzzleIds: [$duplicateId],
            // Two reports of the same puzzles wait since before the rule, or from the internal API
            evenIfReported: true,
        ));

        return $mergeRequestId;
    }

    private function approve(KernelBrowser $browser, string $mergeRequestId, string $survivorId): void
    {
        $container = $browser->getContainer();
        $container->get(MessageBusInterface::class)->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: $survivorId,
            mergedName: 'Merged',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: null,
            selectedImagePuzzleId: null,
        ));
        $container->get(EntityManagerInterface::class)->clear();
    }
}

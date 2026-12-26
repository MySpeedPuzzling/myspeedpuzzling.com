<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\SeedsCropTrustAnalyses;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class PuzzlesNeedingImprovementControllerTest extends WebTestCase
{
    use SeedsCropTrustAnalyses;

    public function testGuestSeesTheListNotIndexed(): void
    {
        $browser = $this->client();

        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement');

        $this->assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertCount(1, $crawler->filter('#improvement-action-' . PuzzleFixture::PUZZLE_9000));
        self::assertCount(1, $crawler->filter('#improvement-ean-' . PuzzleFixture::PUZZLE_9000));
        // A better image wanted, for everybody
        self::assertCount(1, $crawler->filter('#improvement-image-' . PuzzleFixture::PUZZLE_300));
        self::assertCount(1, $crawler->filter('#improvement-action-' . PuzzleFixture::PUZZLE_300));
        // Guests go to the form page (sign-in first), not into the modal
        self::assertCount(0, $crawler->filter('#improvement-action-' . PuzzleFixture::PUZZLE_9000 . '[data-turbo-frame="modal-frame"]'));
        // No collection filter, no wrong pictures
        self::assertCount(0, $crawler->filter('input[name="collection"]'));
        self::assertCount(0, $crawler->filter('#improvement-missing-wrong-picture'));
        self::assertCount(0, $crawler->filter('#improvement-action-' . PuzzleFixture::PUZZLE_1500_01));
        self::assertCount(0, $crawler->filter('[id^="improvement-wrong-picture-"]'));
    }

    public function testGuestCannotAskForWrongPicturesNorACollection(): void
    {
        $browser = $this->client();

        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement?missing=wrong-picture&collection=1');

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#improvement-action-' . PuzzleFixture::PUZZLE_1500_01));
        self::assertCount(1, $crawler->filter('#improvement-action-' . PuzzleFixture::PUZZLE_9000), 'falls back to everything');
    }

    public function testPlayerOpensTheProposalInTheModal(): void
    {
        $browser = $this->client();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement?brand=' . ManufacturerFixture::MANUFACTURER_RAVENSBURGER . '&page=99');

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#improvement-action-' . PuzzleFixture::PUZZLE_9000 . '[data-turbo-frame="modal-frame"]'));
    }

    public function testPlayerFiltersTheirCollectionsImages(): void
    {
        $browser = $this->client();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement?missing=image&collection=1');

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[name="collection"][checked]'));
        self::assertCount(1, $crawler->filter('#improvement-missing-image[checked]'));
        self::assertStringNotContainsString('waiting for review', $crawler->filter('#improvement-image-' . PuzzleFixture::PUZZLE_2000)->text());
        // A new photo of PUZZLE_500_02 waits for review (CHANGE_REQUEST_WITH_IMAGE); the button stays
        self::assertSame('Image suggested, waiting for review', $crawler->filter('#improvement-image-' . PuzzleFixture::PUZZLE_500_02)->text());
        self::assertCount(1, $crawler->filter('#improvement-action-' . PuzzleFixture::PUZZLE_500_02));
        self::assertCount(0, $crawler->filter('#improvement-action-' . PuzzleFixture::PUZZLE_300), 'not in the collections');
        self::assertCount(0, $crawler->filter('#improvement-action-' . PuzzleFixture::PUZZLE_9000), 'only images');
        self::assertStringContainsString('2 puzzles needing a better image', $crawler->filter('main')->text());
    }

    public function testModeratorSeesWrongPictures(): void
    {
        $browser = $this->client();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement?missing=wrong-picture');

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#improvement-missing-wrong-picture[checked]'));
        self::assertCount(1, $crawler->filter('#improvement-wrong-picture-' . PuzzleFixture::PUZZLE_1500_01));
        self::assertCount(1, $crawler->filter('.puzzle-row'));
    }

    public function testTheFiltersStaySelected(): void
    {
        $browser = $this->client();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement?missing=ean&brand=' . ManufacturerFixture::MANUFACTURER_RAVENSBURGER . '&collection=1');

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#improvement-missing-ean[checked]'));
        self::assertCount(1, $crawler->filter('#improvement-brand option[value="' . ManufacturerFixture::MANUFACTURER_RAVENSBURGER . '"][selected]'));
    }

    /**
     * A suggestion waiting for review is moderation in progress, shown to signed-in players only like the puzzle page's
     * "Pending proposal" (Jan, 2026-12-04): a guest sees what the catalogue has now. CHANGE_REQUEST_WITH_IMAGE proposes a
     * new photo of PUZZLE_500_02.
     */
    public function testTheChosenBrandIsNamedWhenNothingOfItIsLeft(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement?missing=image&brand=' . ManufacturerFixture::MANUFACTURER_TREFL);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('0 puzzles', $crawler->filter('.filter-place')->text());
        self::assertStringContainsString('Trefl', $crawler->filter('.filter-pill--chosen')->last()->text());
        self::assertCount(1, $crawler->filter('#improvement-brand option[value="' . ManufacturerFixture::MANUFACTURER_TREFL . '"][selected]'));
        self::assertCount(0, $crawler->filter('.nothing-here a[data-turbo-action]'));

        // In the apps the same list replaces the screen, so Back leaves it
        $app = $browser->request('GET', (string) $browser->getRequest()->getRequestUri(), server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.3.1; Hotwire Native iOS']);
        self::assertCount(1, $app->filter('.nothing-here a[data-turbo-action="replace"]'));
    }

    public function testASuggestionWaitingForReviewIsShownToSignedInPlayersOnly(): void
    {
        $browser = $this->client();
        $badge = '#improvement-image-' . PuzzleFixture::PUZZLE_500_02;

        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement?missing=image');
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter($badge), 'guest: "Image needs improvement"');
        self::assertStringNotContainsString('waiting for review', $crawler->filter($badge)->text());
        self::assertCount(0, $crawler->filter('[id^="improvement-"]')->reduce(static fn (Crawler $label): bool => str_contains($label->text(), 'waiting for review')), 'guest: nothing "suggested"');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement?missing=image');
        $this->assertResponseIsSuccessful();
        self::assertSame('Image suggested, waiting for review', $crawler->filter($badge)->text());
    }

    public function testTheProposalAnswerMarksTheBadgesItCovers(): void
    {
        self::bootKernel();
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');
        $puzzleId = PuzzleFixture::PUZZLE_300;

        $withImage = $twig->render('puzzle-report/_stream.html.twig', ['puzzle_id' => $puzzleId, 'message' => 'ok', 'mark_improvement_row' => true, 'proposed_ean' => false, 'proposed_image' => true]);
        self::assertStringContainsString('target="improvement-image-' . $puzzleId . '"', $withImage);
        self::assertStringContainsString('target="improvement-wrong-picture-' . $puzzleId . '"', $withImage);
        self::assertStringNotContainsString('target="improvement-ean-', $withImage);

        $namesOnly = $twig->render('puzzle-report/_stream.html.twig', ['puzzle_id' => $puzzleId, 'message' => 'ok', 'mark_improvement_row' => true]);
        self::assertStringContainsString('target="improvement-proposed-' . $puzzleId . '"', $namesOnly);
        self::assertStringContainsString('action="remove" target="improvement-hint-' . $puzzleId . '"', $namesOnly, 'the line on the puzzle page');
    }

    public function testFooterLinksToThePage(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/faq');

        self::assertCount(1, $crawler->filter('.footer-links a[href="/en/puzzles-needing-improvement"]'));
    }

    /**
     * One thing at a time: the barcode, for a moderator the picture that may be the wrong one, the small picture
     */
    public function testThePuzzlePageAsksForTheOneThingMissing(): void
    {
        $browser = $this->client();
        $hint = '[data-testid="improvement-hint"]';
        $page = static fn (string $puzzleId): string => '/en/puzzle/' . $puzzleId;
        $form = static fn (string $puzzleId, string $field): string => '/en/puzzle/' . $puzzleId . '/suggest-change?field=' . $field;

        $crawler = $browser->request('GET', $page(PuzzleFixture::PUZZLE_9000));
        self::assertCount(0, $crawler->filter($hint . ', [data-controller~="improvement-scan"]'), 'guests and crawlers get none');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', $page(PuzzleFixture::PUZZLE_9000));
        self::assertStringContainsString('The barcode is missing. Got the box?', $crawler->filter($hint)->text());
        self::assertSame(PuzzleFixture::PUZZLE_9000, $crawler->filter($hint . ' button')->attr('data-puzzle-id'));
        self::assertSame($form(PuzzleFixture::PUZZLE_9000, 'ean'), $crawler->filter($hint . ' a')->attr('href'));
        self::assertCount(1, $crawler->filter('[data-controller~="improvement-scan"] #improvement-scan-window [data-testid="type-instead"]'));

        $crawler = $browser->request('GET', $page(PuzzleFixture::PUZZLE_300));
        self::assertSame('The picture is small. Send a better one', $crawler->filter($hint)->text());
        self::assertSame($form(PuzzleFixture::PUZZLE_300, 'photo'), $crawler->filter($hint . ' a')->attr('href'));
        self::assertCount(0, $crawler->filter('#improvement-scan-window'));

        $crawler = $browser->request('GET', $page(PuzzleFixture::PUZZLE_1500_01));
        self::assertCount(0, $crawler->filter($hint), 'the wrong picture is for moderators');

        $crawler = $browser->request('GET', $page(PuzzleFixture::PUZZLE_500_01));
        self::assertCount(0, $crawler->filter($hint), 'no barcode, but a suggestion waits');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', $page(PuzzleFixture::PUZZLE_1500_01));
        self::assertSame('Is this the right picture? Check it', $crawler->filter($hint)->text());
    }

    /**
     * The thumbnail opens the picture big (lightGallery, as on the puzzle page) - a small picture looks fine as a
     * thumbnail; the badge names its size. The name still leads to the puzzle page.
     */
    public function testThePictureOpensBigAndTheBadgeSaysWhy(): void
    {
        $browser = $this->client();

        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement?missing=image');

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.puzzle-rows.gallery'));
        $picture = $crawler->filter('.puzzle-rows.gallery a.gallery-item[href*="improve-300.jpg"]');
        self::assertCount(1, $picture);
        self::assertStringContainsString('preset:puzzle_large', (string) $picture->attr('href'));
        self::assertCount(1, $crawler->filter('a[href="/en/puzzle/' . PuzzleFixture::PUZZLE_300 . '"]'));

        self::assertStringContainsString('Low resolution: 600 × 441 px', $crawler->filter('#improvement-image-' . PuzzleFixture::PUZZLE_300)->text());
        self::assertStringContainsString('Small in the photo: 482 × 340 px', $crawler->filter('#improvement-image-' . PuzzleFixture::PUZZLE_2000)->text());
        self::assertStringContainsString('at least 700 px', (string) $crawler->filter('#improvement-image-' . PuzzleFixture::PUZZLE_300)->attr('title'));
    }

    public function testAModeratorMarksAPictureFineInPlace(): void
    {
        $browser = $this->client();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $list = '/en/puzzles-needing-improvement?missing=wrong-picture';

        $crawler = $browser->request('GET', $list);
        $form = $crawler->filter('#improvement-picture-fine-' . PuzzleFixture::PUZZLE_1500_01);
        self::assertCount(1, $form);
        self::assertStringContainsString('Check the picture', $crawler->filter('#improvement-wrong-picture-' . PuzzleFixture::PUZZLE_1500_01)->text());

        $browser->request('POST', (string) $form->attr('action'), [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'return' => $list,
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);

        $this->assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('target="improvement-wrong-picture-' . PuzzleFixture::PUZZLE_1500_01 . '"', $stream);
        self::assertStringContainsString('Picture checked', $stream);
        self::assertStringContainsString('action="remove" target="improvement-picture-fine-' . PuzzleFixture::PUZZLE_1500_01 . '"', $stream);

        $crawler = $browser->request('GET', $list);
        self::assertCount(0, $crawler->filter('.puzzle-row'));
    }

    public function testAModeratorMarksASmallLookingPictureFineInPlace(): void
    {
        $browser = $this->client();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $list = '/en/puzzles-needing-improvement?missing=image';

        $crawler = $browser->request('GET', $list);
        self::assertCount(0, $crawler->filter('#improvement-picture-fine-' . PuzzleFixture::PUZZLE_300), 'the whole file is small');
        $form = $crawler->filter('#improvement-picture-fine-' . PuzzleFixture::PUZZLE_2000);
        self::assertCount(1, $form);

        $browser->request('POST', (string) $form->attr('action'), [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'check' => $form->filter('input[name="check"]')->attr('value'),
            'return' => $list,
        ], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);

        $this->assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('target="improvement-image-' . PuzzleFixture::PUZZLE_2000 . '"', $stream);
        self::assertStringContainsString('id="improvement-image-' . PuzzleFixture::PUZZLE_2000 . '"', $stream);
        self::assertStringContainsString('Picture checked', $stream);

        self::assertCount(0, $browser->request('GET', $list)->filter('#improvement-image-' . PuzzleFixture::PUZZLE_2000));
    }

    public function testACommunityModeratorMarksAPictureFineWithoutTurbo(): void
    {
        $browser = $this->client();
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new GrantModeratorRole(PlayerFixture::PLAYER_REGULAR));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $list = '/en/puzzles-needing-improvement?missing=wrong-picture';

        $form = $browser->request('GET', $list)->filter('#improvement-picture-fine-' . PuzzleFixture::PUZZLE_1500_01);
        self::assertCount(1, $form);

        $browser->request('POST', (string) $form->attr('action'), [
            '_token' => $form->filter('input[name="_token"]')->attr('value'),
            'return' => $list,
        ]);

        $this->assertResponseRedirects($list, 303);
        self::assertCount(0, $browser->request('GET', $list)->filter('.puzzle-row'));
    }

    public function testOnlyModeratorsMarkAPictureFine(): void
    {
        $browser = $this->client();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement');
        self::assertCount(0, $crawler->filter('[id^="improvement-picture-fine-"]'));

        $browser->request('POST', '/admin/puzzles/' . PuzzleFixture::PUZZLE_1500_01 . '/picture-is-fine', ['_token' => 'x']);
        $this->assertResponseStatusCodeSame(403);
    }

    private function client(): KernelBrowser
    {
        $browser = self::createClient();
        self::seedImageMarks(self::getContainer()->get(Connection::class));

        return $browser;
    }
}

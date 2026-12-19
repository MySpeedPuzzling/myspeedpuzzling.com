<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;

/**
 * A moderator's direct edit of a puzzle, and the puzzle's history that shows it.
 */
final class EditPuzzleControllerTest extends WebTestCase
{
    private const string EDIT_URL = '/admin/puzzles/' . PuzzleFixture::PUZZLE_500_01 . '/edit';
    private const string HISTORY_URL = '/admin/puzzles/' . PuzzleFixture::PUZZLE_500_01 . '/history';

    public function testAnonymousIsSentToSignIn(): void
    {
        $browser = self::createClient();

        $browser->request('GET', self::EDIT_URL);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/login', (string) $browser->getResponse()->headers->get('Location'));

        $browser->request('GET', self::HISTORY_URL);
        // @phpstan-ignore staticMethod.alreadyNarrowedType (a new response: PHPStan keeps the previous request's narrowing)
        self::assertStringStartsWith('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testAPlayerWhoIsNoModeratorIsForbidden(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $browser->request('GET', self::EDIT_URL);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $browser->request('GET', self::HISTORY_URL);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testThePuzzlePageOffersTheEditToModeratorsOnly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href^="' . self::EDIT_URL . '"]');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        self::assertSelectorExists('a[href^="' . self::EDIT_URL . '"]');
        self::assertSelectorExists('a[href^="' . self::HISTORY_URL . '"]');
    }

    public function testAnEditIsSavedAndShownInTheHistory(): void
    {
        $browser = $this->signedInAdmin();
        $puzzleUrl = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;

        $crawler = $browser->request('GET', self::EDIT_URL . '?return=' . urlencode($puzzleUrl));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[data-controller~="puzzle-record"]')->form();
        $values = $form->getValues();
        self::assertSame('Puzzle 1', $values['puzzle_record_form[names][name]']);
        self::assertSame('RB-500-001', $values['puzzle_record_form[brandCodes][0]']);
        self::assertArrayNotHasKey('puzzle_record_form[image]', $values);

        $browser->submit($form, [
            'puzzle_record_form[names][name]' => 'Puzzle 1 - Edited',
            'puzzle_record_form[piecesCount]' => '520',
            'puzzle_record_form[note]' => 'Counted the pieces',
        ]);

        self::assertResponseRedirects($puzzleUrl);

        $puzzle = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_500_01);
        self::assertSame('Puzzle 1 - Edited', $puzzle->name);
        self::assertSame(520, $puzzle->piecesCount);

        $browser->request('GET', self::HISTORY_URL);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('article', 'Edited directly');
        self::assertSelectorTextContains('article', 'Counted the pieces');
        self::assertSelectorTextContains('article table', 'Puzzle 1 - Edited');
        self::assertSelectorTextContains('article table', '520');
    }

    public function testAnInvalidEanIsRefusedWithTheFormKept(): void
    {
        $browser = $this->signedInAdmin();

        $crawler = $browser->request('GET', self::EDIT_URL);
        $form = $crawler->filter('form[data-controller~="puzzle-record"]')->form();

        $crawler = $browser->submit($form, [
            'puzzle_record_form[names][name]' => 'Typed By The Moderator',
            'puzzle_record_form[eans][0]' => '1234567890123',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(
            'Typed By The Moderator',
            $crawler->filter('form[data-controller~="puzzle-record"]')->form()->getValues()['puzzle_record_form[names][name]'],
        );

        $puzzle = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_500_01);
        self::assertSame('Puzzle 1', $puzzle->name);
    }

    public function testEveryCodeHasItsInputAndARefusedOneIsMarkedOnIt(): void
    {
        $browser = $this->signedInAdmin();
        $editUrl = '/admin/puzzles/' . PuzzleFixture::PUZZLE_1000_05 . '/edit';

        $crawler = $browser->request('GET', $editUrl);
        self::assertResponseIsSuccessful();

        // Two editions: one input per code, the codes card says so for the summary (data-codes, JSON lists)
        $values = $crawler->filter('form[data-controller~="puzzle-record"]')->form()->getValues();
        self::assertSame('4005556174812', $values['puzzle_record_form[eans][0]']);
        self::assertSame('4005556197484', $values['puzzle_record_form[eans][1]']);
        self::assertSame('17481', $values['puzzle_record_form[brandCodes][0]']);
        self::assertSame('19748-2', $values['puzzle_record_form[brandCodes][1]']);
        self::assertSelectorExists('[data-label="EAN"][data-codes][data-current=\'["4005556174812","4005556197484"]\']');
        self::assertSelectorExists('template[data-optional-rows-target="template"] input[name="puzzle_record_form[eans][__name__]"]');

        $form = $crawler->filter('form[data-controller~="puzzle-record"]')->form();
        $fields = $form->getPhpValues();
        self::assertIsArray($fields['puzzle_record_form']);
        // The first code removed (×), one more typed - with a wrong check digit
        $fields['puzzle_record_form']['eans'] = [1 => '4005556197484', 2 => '4005556197485'];
        $crawler = $browser->request('POST', $editUrl, $fields);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(['4005556197484', '4005556197485'], $crawler->filter('[data-optional-rows-target="rows"] input[name^="puzzle_record_form[eans]"]')->each(
            static fn (Crawler $input): string => (string) $input->attr('value'),
        ));
        self::assertStringContainsString('is-invalid', (string) $crawler->filter('input[name="puzzle_record_form[eans][2]"]')->attr('class'));
        self::assertStringNotContainsString('is-invalid', (string) $crawler->filter('input[name="puzzle_record_form[eans][1]"]')->attr('class'));

        $fields['puzzle_record_form']['eans'] = [1 => '4005556197484', 2 => '036000291452'];
        $browser->request('POST', $editUrl, $fields);

        self::assertResponseRedirects();
        $puzzle = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_1000_05);
        self::assertSame('4005556197484, 36000291452', $puzzle->ean);
        self::assertSame('17481, 19748-2', $puzzle->identificationNumber);
    }

    public function testEveryNameIsEditedInTheNamesEditorAndTheLanguageChangeIsInTheHistory(): void
    {
        $browser = $this->signedInAdmin();
        $editUrl = '/admin/puzzles/' . PuzzleFixture::PUZZLE_1000_02 . '/edit';

        $crawler = $browser->request('GET', $editUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-puzzle-record-target="field"][data-names] [data-controller="names-editor"]');
        self::assertSelectorNotExists('input[name="puzzle_record_form[alternativeName]"]');

        $form = $crawler->filter('form[data-controller~="puzzle-record"]')->form();
        $values = $form->getValues();
        self::assertSame(PuzzleFixture::NAME_CS_MAGIC_GARDEN, $values['puzzle_record_form[names][alternativeNames][0][name]']);
        self::assertSame('cs', $values['puzzle_record_form[names][alternativeNames][0][language]']);
        self::assertSame('de', $values['puzzle_record_form[names][alternativeNames][1][language]']);

        // What the editor sends after "Make main title" on the Czech name and "+ Add another name" (rows renumbered in order)
        $phpValues = $form->getPhpValues();
        self::assertIsArray($phpValues['puzzle_record_form']);
        $phpValues['puzzle_record_form']['names'] = [
            'name' => PuzzleFixture::NAME_CS_MAGIC_GARDEN,
            'nameLanguage' => 'cs',
            'alternativeNames' => [
                ['name' => 'Puzzle 7', 'language' => ''],
                ['name' => PuzzleFixture::NAME_DE_MAGIC_GARDEN, 'language' => 'de'],
                ['name' => 'Jardín mágico', 'language' => 'es'],
                ['name' => '', 'language' => 'fr'],
            ],
        ];
        $browser->request('POST', $editUrl, $phpValues);
        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_02);

        $puzzle = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_1000_02);
        self::assertSame(PuzzleFixture::NAME_CS_MAGIC_GARDEN, $puzzle->name);
        self::assertSame('cs', $puzzle->nameLanguage);
        self::assertSame([
            ['name' => 'Puzzle 7', 'language' => null],
            ['name' => PuzzleFixture::NAME_DE_MAGIC_GARDEN, 'language' => 'de'],
            ['name' => 'Jardín mágico', 'language' => 'es'],
        ], $puzzle->alternativeNames);

        $browser->request('GET', '/admin/puzzles/' . PuzzleFixture::PUZZLE_1000_02 . '/history');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('article table', 'Name language');
        self::assertSelectorTextContains('article table', 'Jardín mágico (es)');
    }

    public function testASaveOverAPuzzleChangedMeanwhileIsRefusedWithTheFormKept(): void
    {
        $browser = $this->signedInAdmin();

        $crawler = $browser->request('GET', self::EDIT_URL);
        $form = $crawler->filter('form[data-controller~="puzzle-record"]')->form();

        // Another moderator saves first
        $browser->submit($crawler->filter('form[data-controller~="puzzle-record"]')->form(), [
            'puzzle_record_form[piecesCount]' => '520',
        ]);
        self::assertResponseRedirects();

        $crawler = $browser->submit($form, [
            'puzzle_record_form[names][name]' => 'Typed Over The Old Record',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('form[data-controller~="puzzle-record"]', 'This puzzle was changed while you were editing it. Reload to see the current state.');
        self::assertSame(
            'Typed Over The Old Record',
            $crawler->filter('form[data-controller~="puzzle-record"]')->form()->getValues()['puzzle_record_form[names][name]'],
        );

        $puzzle = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_500_01);
        self::assertSame('Puzzle 1', $puzzle->name);
        self::assertSame(520, $puzzle->piecesCount);
    }

    public function testTheArtistsAreEditedAndARefusedFormKeepsATypedNewName(): void
    {
        $browser = $this->signedInAdmin();
        $editUrl = '/admin/puzzles/' . PuzzleFixture::PUZZLE_4000 . '/edit';

        $crawler = $browser->request('GET', $editUrl);
        self::assertResponseIsSuccessful();

        $selected = static fn (Crawler $page): array => $page->filter('select[name="puzzle_record_form[artists][]"] option[selected]')->each(
            static fn (Crawler $option): array => [$option->attr('value'), $option->text()],
        );
        self::assertSame(
            [[ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_CLARA_NAME], [ArtistFixture::ARTIST_MILO, ArtistFixture::ARTIST_MILO_NAME]],
            $selected($crawler),
        );

        $values = $crawler->filter('form[data-controller~="puzzle-record"]')->form()->getPhpValues();
        self::assertIsArray($values['puzzle_record_form']);
        $values['puzzle_record_form']['artists'] = [ArtistFixture::ARTIST_MILO, 'new:Hana Watercolour'];
        $values['puzzle_record_form']['eans'] = ['1234567890123'];

        $crawler = $browser->request('POST', $editUrl, $values);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame(
            [[ArtistFixture::ARTIST_MILO, ArtistFixture::ARTIST_MILO_NAME], ['new:Hana Watercolour', 'Hana Watercolour']],
            $selected($crawler),
        );

        $values['puzzle_record_form']['eans'] = [''];
        $browser->request('POST', $editUrl, $values);
        self::assertResponseRedirects();

        $puzzle = $browser->getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_4000);
        self::assertSame(
            [ArtistFixture::ARTIST_MILO_NAME, 'Hana Watercolour'],
            array_map(static fn (Artist $artist): string => $artist->name, $puzzle->artists()),
        );
    }

    public function testAnUnknownPuzzleIsNotFound(): void
    {
        $browser = $this->signedInAdmin();

        $browser->request('GET', '/admin/puzzles/018d0003-0000-0000-0000-00000000ffff/edit');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $browser->request('GET', '/admin/puzzles/018d0003-0000-0000-0000-00000000ffff/history');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    private function signedInAdmin(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        return $browser;
    }
}

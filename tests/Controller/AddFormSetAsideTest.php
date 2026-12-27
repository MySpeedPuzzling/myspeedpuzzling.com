<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The server's part of "Back to the add form finds what was typed" (assets/form_set_aside.js, FormSetAsideScriptTest):
 * the mark that says which fresh form a set-aside one may replace, and the same form sent twice. A speed result sent twice:
 * PuzzleAddControllerTest, a hidden one: PuzzleAddHiddenResultTest.
 */
final class AddFormSetAsideTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheMarkIsThePlayersAndTheLanguages(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $mark = $this->mark($browser->request('GET', '/en/puzzle-add'));
        self::assertNotSame('', $mark);
        self::assertSame($mark, $this->mark($browser->request('GET', '/en/puzzle-add')));
        self::assertNotSame($mark, $this->mark($browser->request('GET', '/pridat-puzzle')));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNotSame($mark, $this->mark($browser->request('GET', '/en/puzzle-add')));
    }

    public function testARefusedFormSaysSoAndKeepsTheMark(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $page = $browser->request('GET', '/en/puzzle-add');
        self::assertCount(0, $page->filter('[data-form-refused]'));

        $refused = $browser->request('POST', '/en/puzzle-add', ['puzzle_add_form' => ['puzzle' => ''] + $this->submission($page, 'speed_puzzling')]);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $refused->filter('[data-form-set-aside][data-form-refused]'));
        self::assertSame($this->mark($page), $this->mark($refused));
    }

    public function testSwitchedOffTheFormHasNoMark(): void
    {
        $this->overrideFeatureFlagEnv('ADD_FORM_KEEPS_TYPED', false);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/puzzle-add');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-form-set-aside]');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function modes(): iterable
    {
        yield 'Relax' => ['relax', 'SELECT COUNT(*)::int FROM puzzle_solving_time WHERE player_id = :player'];
        yield 'Collection' => ['collection', 'SELECT COUNT(*)::int FROM collection_item WHERE player_id = :player'];
    }

    #[DataProvider('modes')]
    public function testTheSameFormSentTwiceSavesOnce(string $mode, string $count): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $counted = static fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne($count, ['player' => PlayerFixture::PLAYER_REGULAR]);

        $page = $browser->request('GET', '/en/puzzle-add');
        $sent = [
            'puzzle_add_form' => $this->submission($page, $mode),
            'time_id' => (string) $page->filter('input[name="time_id"]')->attr('value'),
            'new_puzzle_id' => (string) $page->filter('input[name="new_puzzle_id"]')->attr('value'),
        ];
        $before = $counted();
        self::assertIsInt($before);

        $browser->request('POST', '/en/puzzle-add', $sent);
        self::assertResponseRedirects();
        $savedAt = $browser->getResponse()->headers->get('Location');
        self::assertSame($before + 1, $counted());

        $browser->request('POST', '/en/puzzle-add', $sent);
        self::assertResponseRedirects($savedAt);
        self::assertSame($before + 1, $counted());
    }

    private function mark(Crawler $page): string
    {
        return (string) $page->filter('[data-controller="puzzle-add-form"][data-form-set-aside]')->attr('data-form-set-aside');
    }

    /**
     * @return array<string, string>
     */
    private function submission(Crawler $page, string $mode): array
    {
        return [
            '_token' => (string) $page->filter('input[name="puzzle_add_form[_token]"]')->attr('value'),
            'mode' => $mode,
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            'puzzle' => PuzzleFixture::PUZZLE_1000_05,
            'finishedAt' => '12.10.2026',
            'collection' => '__system_collection__',
        ];
    }
}

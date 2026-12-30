<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\BorrowRequest;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A puzzle a round hides after somebody asked to borrow it (docs/features/wishlist-availability.md "Kept secret after it was
 * asked for"): the request goes on - it is answered and withdrawn - without telling which puzzle it is. Every page of a request:
 * SecretPuzzleListsCanaryTest.
 */
final class BorrowRequestRevealTest extends WebTestCase
{
    use BorrowSeeding;

    private KernelBrowser $browser;
    private string $asker;
    private string $owner;
    private string $lighthouse;
    private string $requestId;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->asker = $this->seedPlayer('Jana', userId: 'test|reveal-asker');
        $this->owner = $this->seedPlayer('Anna', userId: 'test|reveal-owner');
        $this->lighthouse = $this->seedPuzzle(1000, 'Lighthouse at Dusk', ManufacturerFixture::MANUFACTURER_RAVENSBURGER, image: 'lighthouse-box.jpg');
        $harbour = $this->seedPuzzle(500, 'Old Harbour');
        $this->seedFavorite($this->asker, $this->owner);
        $this->seedCollectionVisibility($this->owner, true);

        foreach ([$this->lighthouse, $harbour] as $puzzle) {
            $this->seedOwned($this->owner, $puzzle);
            $this->seedWished($this->asker, $puzzle);
        }

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AskToBorrowPuzzles(Uuid::uuid7()->toString(), $this->asker, [$this->owner => [$this->lighthouse, $harbour]], []));
        $requestId = $this->borrowDatabase()->fetchOne('SELECT id FROM borrow_request WHERE asker_id = :asker', ['asker' => $this->asker]);
        self::assertIsString($requestId);
        $this->requestId = $requestId;
    }

    public function testBothSidesFinishARequestOfAPuzzleHiddenMeanwhile(): void
    {
        $page = $this->pageOf($this->owner);
        self::assertSame(['Lighthouse at Dusk', 'Old Harbour'], $this->names($page));
        $before = $page->filter('form .card')->eq(0);
        self::assertMatchesRegularExpression('/1000\spieces/u', $before->text());
        self::assertStringContainsString('Ravensburger', $before->text());
        self::assertCount(1, $before->filter('img'));

        $this->hide();

        $page = $this->pageOf($this->owner);
        // Last, so its place among the names tells nothing either
        self::assertSame(['Old Harbour', 'Secret puzzle'], $this->names($page));
        $secret = $page->filter('form .card')->eq(1);
        self::assertSame('Secret puzzle Secret until a competition reveals it', $secret->filter('.puzzle-row')->text(), 'Neither pieces nor brand');
        self::assertCount(0, $secret->filter('img, a'));
        $answers = [];

        foreach ($page->filter('input[type="radio"][value="yes"]')->each(static fn (Crawler $yes): string => (string) $yes->attr('name')) as $name) {
            $answers[(string) preg_replace('/^answers\[(.+)]$/', '$1', $name)] = 'yes';
        }

        self::assertCount(2, $answers);
        $this->browser->request('POST', '/en/borrow-requests/' . $this->requestId, ['_token' => 'csrf-token', 'answers' => $answers], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();
        self::assertSame(['yes', 'yes'], $this->statuses());

        // The first message of the chat is written now, for the one who asked
        $message = $this->borrowDatabase()->fetchOne('SELECT content FROM chat_message WHERE sender_id = :owner', ['owner' => $this->owner]);
        self::assertIsString($message);
        self::assertStringContainsString('Secret puzzle, Old Harbour', $message);
        self::assertStringNotContainsString('Lighthouse', $message);

        // Nothing is handed over before the reveal: the windows would lead to the puzzle
        self::assertCount(0, $this->pageOf($this->owner)->filter('form .card')->eq(1)->filter('a'));
        $page = $this->pageOf($this->asker);
        self::assertSame(['Old Harbour', 'Secret puzzle'], $this->names($page));
        $secret = $page->filter('.card')->eq(1);
        self::assertCount(0, $secret->filter('a'));

        $itemId = $secret->filter('input[name="itemId"]')->attr('value');
        $this->browser->request('POST', '/en/borrow-requests/' . $this->requestId . '/withdraw', ['_token' => 'csrf-token', 'itemId' => $itemId, 'answered' => '1'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();
        self::assertSame(['withdrawn', 'yes'], $this->statuses());
    }

    public function testWhoeverMaySeeThePuzzleReadsTheRequestAsBefore(): void
    {
        $this->hide();
        EventCollectionSeeding::team($this->borrowDatabase(), CompetitionFixture::COMPETITION_WJPC_2024, $this->owner);

        self::assertSame(['Lighthouse at Dusk', 'Old Harbour'], $this->names($this->pageOf($this->owner)));
        self::assertSame(['Old Harbour', 'Secret puzzle'], $this->names($this->pageOf($this->asker)));
    }

    private function hide(): void
    {
        EventCollectionSeeding::keepSecret($this->borrowDatabase(), $this->lighthouse);
        $this->borrowDatabase()->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts, reveal_mode, hides_everywhere) VALUES (:id, :round, :puzzle, true, 'manual', true)",
            ['id' => Uuid::uuid7()->toString(), 'round' => CompetitionRoundFixture::ROUND_WJPC_FINAL, 'puzzle' => $this->lighthouse],
        );
    }

    private function pageOf(string $playerId): Crawler
    {
        $this->browser->getCookieJar()->clear();
        TestingLogin::asPlayer($this->browser, $playerId);
        $page = $this->browser->request('GET', '/en/borrow-requests/' . $this->requestId);
        self::assertResponseIsSuccessful();

        return $page;
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $page): array
    {
        return $page->filter('.puzzle-row-name')->each(static fn (Crawler $name): string => $name->text());
    }

    /**
     * @return list<mixed>
     */
    private function statuses(): array
    {
        return $this->borrowDatabase()->fetchFirstColumn('SELECT status FROM borrow_request_item WHERE request_id = :id ORDER BY status', ['id' => $this->requestId]);
    }
}

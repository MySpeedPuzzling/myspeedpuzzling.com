<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The brand filter of the moderation lists (docs/features/puzzle-approvals.md "Filters"): it narrows the list, stays on
 * the tabs and pages, and every decision on a review lands back on the filtered list.
 */
final class ModerationBrandFilterTest extends WebTestCase
{
    private const string RAVENSBURGER = ManufacturerFixture::MANUFACTURER_RAVENSBURGER;
    private const string TREFL = ManufacturerFixture::MANUFACTURER_TREFL;

    public function testChangeRequestsAreFilteredByTheBrandOfTheirPuzzle(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->moveToTrefl($browser, PuzzleFixture::PUZZLE_500_01);

        $crawler = $browser->request('GET', '/admin/puzzle-change-requests');
        self::assertResponseIsSuccessful();
        self::assertSame(['Ravensburger (1)', 'Trefl (1)'], self::choices($crawler));

        $list = '/admin/puzzle-change-requests?tab=pending&brand=' . self::TREFL;
        $crawler = $browser->request('GET', $list);
        self::assertSame([PuzzleReportFixture::CHANGE_REQUEST_PENDING], self::listedIds($crawler, '/admin/puzzle-change-requests/'));
        self::assertSelectorTextContains('[data-testid="queue-states"] [aria-current] .label-count--unread', '1');
        // The other tabs keep the brand, every brand of the tab stays on offer
        self::assertSelectorExists('[data-testid="queue-states"] a[href="/admin/puzzle-change-requests?tab=approved&brand=' . self::TREFL . '"]');
        self::assertSelectorExists('select[name="brand"] option[selected][value="' . self::TREFL . '"]');
        self::assertCount(2, self::choices($crawler));

        // A brand with nothing in the tab stays selected
        $crawler = $browser->request('GET', '/admin/puzzle-change-requests?tab=rejected&brand=' . self::TREFL);
        self::assertSame([], self::listedIds($crawler, '/admin/puzzle-change-requests/'));
        self::assertSelectorTextSame('select[name="brand"] option[selected]', 'Trefl (0)');

        // Not an id - no filter
        $crawler = $browser->request('GET', '/admin/puzzle-change-requests?brand=trefl');
        self::assertCount(2, self::listedIds($crawler, '/admin/puzzle-change-requests/'));
    }

    public function testEveryDecisionOnAChangeRequestComesBackToTheFilteredList(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $list = '/admin/puzzle-change-requests?tab=pending&brand=' . self::RAVENSBURGER;

        $crawler = $browser->request('GET', $list);
        $crawler = $browser->click($crawler->filter('.list-group a[href*="' . PuzzleReportFixture::CHANGE_REQUEST_WITH_IMAGE . '"]')->link());
        self::assertSelectorExists('.web-back a[href="' . $list . '"]');

        // A refused rejection keeps the way back
        $reject = $crawler->filter('form[action$="/reject"]')->form();
        $browser->submit($reject, ['rejection_reason' => '']);
        self::assertResponseRedirects();
        $browser->followRedirect();
        self::assertSelectorExists('.web-back a[href="' . $list . '"]');

        $browser->submit($reject, ['rejection_reason' => 'Not on any box']);
        self::assertResponseRedirects($list);

        $crawler = $browser->request('GET', $list);
        $crawler = $browser->click($crawler->filter('.list-group a[href*="' . PuzzleReportFixture::CHANGE_REQUEST_PENDING . '"]')->link());
        $form = $crawler->filter('form[data-controller~="puzzle-record"]')->form();
        $form['puzzle_record_form[eans][0]'] = '4005556123452';
        $browser->submit($form);
        self::assertResponseRedirects($list);
    }

    public function testAnAddressOutsideTheSiteIsNoWayBack(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        $browser->request('POST', '/admin/puzzle-change-requests/' . PuzzleReportFixture::CHANGE_REQUEST_PENDING . '/reject', [
            'rejection_reason' => 'Not on any box',
            'return' => 'https://evil.example/',
        ]);

        self::assertResponseRedirects('/admin/puzzle-change-requests');
    }

    public function testNotSureKeepsTheWayBackToTheFilteredList(): void
    {
        $browser = $this->signedInModerator();
        $list = '/admin/puzzle-change-requests?tab=pending&brand=' . self::RAVENSBURGER;
        $review = '/admin/puzzle-change-requests/' . PuzzleReportFixture::CHANGE_REQUEST_PENDING . '?return=' . rawurlencode($list);

        $crawler = $browser->request('GET', $review);
        $browser->submit($crawler->filter('form[action$="/not-sure"]')->form());

        self::assertResponseRedirects($review);
        $browser->followRedirect();
        self::assertSelectorExists('.web-back a[href="' . $list . '"]');
    }

    public function testAModeratorIsOfferedNoBrandOfASecretPuzzle(): void
    {
        $browser = $this->signedInModerator();
        $this->moveToTrefl($browser, PuzzleFixture::PUZZLE_500_01);
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET approved = false, hide_until = '2099-01-01' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_500_01],
        );

        // The secret puzzle is the only one of its brand in these lists
        foreach (['/admin/puzzle-change-requests', '/admin/puzzle-change-requests/pictures?tag=all', '/admin/puzzle-merge-requests'] as $address) {
            $crawler = $browser->request('GET', $address);
            self::assertResponseIsSuccessful();
            self::assertSame([], array_filter(self::choices($crawler), static fn (string $choice): bool => str_contains($choice, 'Trefl')), $address);
        }

        // New puzzles of the brand wait too - the secret one is not counted
        $crawler = $browser->request('GET', '/admin/puzzle-approvals?brand=' . self::TREFL);
        $listed = self::listedIds($crawler, '/admin/puzzle-approvals/');
        self::assertNotContains(PuzzleFixture::PUZZLE_500_01, $listed);
        self::assertContains('Trefl (' . count($listed) . ')', self::choices($crawler));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/admin/puzzle-change-requests');
        self::assertContains('Trefl (1)', self::choices($crawler));
    }

    public function testMergeRequestsAreFilteredByTheBrandOfAnyOfTheirPuzzles(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        // The other puzzle of the request, not the one it was reported from
        $this->moveToTrefl($browser, PuzzleFixture::PUZZLE_500_02);

        foreach ([self::TREFL => 1, self::RAVENSBURGER => 1, ManufacturerFixture::MANUFACTURER_UNAPPROVED => 0] as $brand => $expected) {
            $crawler = $browser->request('GET', '/admin/puzzle-merge-requests?tab=pending&brand=' . $brand);
            self::assertResponseIsSuccessful();
            self::assertCount($expected, self::listedIds($crawler, '/admin/puzzle-merge-requests/'), $brand);
        }

        $crawler = $browser->request('GET', '/admin/puzzle-merge-requests');
        self::assertSame(['Ravensburger (1)', 'Trefl (1)'], self::choices($crawler));

        $list = '/admin/puzzle-merge-requests?tab=pending&brand=' . self::TREFL;
        $crawler = $browser->request('GET', $list);
        self::assertSelectorExists('[data-testid="queue-states"] a[href="/admin/puzzle-merge-requests?tab=approved&brand=' . self::TREFL . '"]');
        $crawler = $browser->click($crawler->filter('.list-group a')->link());
        $browser->submit($crawler->filter('form[action$="/reject"]')->form(), ['rejection_reason' => 'Two different puzzles']);
        self::assertResponseRedirects($list);
    }

    public function testNewPuzzlesAreFilteredByBrandAndTheMergeDetourComesBack(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $list = '/admin/puzzle-approvals?brand=' . ManufacturerFixture::MANUFACTURER_UNAPPROVED;

        $crawler = $browser->request('GET', '/admin/puzzle-approvals?brand=' . self::TREFL);
        self::assertNotContains(PuzzleFixture::PUZZLE_UNAPPROVED, self::listedIds($crawler, '/admin/puzzle-approvals/'));

        $crawler = $browser->request('GET', $list);
        self::assertSame([PuzzleFixture::PUZZLE_UNAPPROVED], self::listedIds($crawler, '/admin/puzzle-approvals/'));

        $crawler = $browser->click($crawler->filter('.list-group a')->link());
        $merge = $crawler->filter('#target_puzzle')->closest('form');
        self::assertNotNull($merge);
        $browser->submit($merge->form(), ['target_puzzle' => PuzzleFixture::PUZZLE_500_01]);
        self::assertResponseRedirects();
        $browser->followRedirect();
        self::assertSelectorExists('.web-back a[href="' . $list . '"]');
    }

    public function testThePictureReviewKeepsTheBrand(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        // From the filtered queue straight to that brand's pictures
        $browser->request('GET', '/admin/puzzle-change-requests?brand=' . self::RAVENSBURGER);
        self::assertSelectorExists('[data-role="picture-review-link"][href*="brand=' . self::RAVENSBURGER . '"]');

        $crawler = $browser->request('GET', '/admin/puzzle-change-requests/pictures?tag=all&brand=' . self::TREFL);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="picture-proposal"]'));

        $crawler = $browser->request('GET', '/admin/puzzle-change-requests/pictures?tag=all&brand=' . self::RAVENSBURGER);
        self::assertCount(1, $crawler->filter('[data-testid="picture-proposal"]'));
        // Its answers are off (it proposes more than a picture) - sent anyway, refused, and back to the same brand
        $form = $crawler->filter('form.picture-answers button[value="keep"]')->form();
        $browser->request('POST', $form->getUri(), ['decision' => 'keep'] + $form->getPhpValues());
        self::assertResponseRedirects('/admin/puzzle-change-requests/pictures?tag=all&brand=' . self::RAVENSBURGER);
    }

    private function signedIn(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    private function signedInModerator(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->getContainer()->get(Connection::class)->executeStatement(
            "UPDATE player SET moderator_since = '2026-01-01 00:00:00' WHERE id = :id",
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }

    private function moveToTrefl(KernelBrowser $browser, string $puzzleId): void
    {
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle SET manufacturer_id = :brand WHERE id = :id',
            ['brand' => self::TREFL, 'id' => $puzzleId],
        );
    }

    /**
     * @return list<string>
     */
    private static function choices(Crawler $crawler): array
    {
        return $crawler->filter('select[name="brand"] option:not([value=""])')->each(static fn (Crawler $option): string => trim($option->text()));
    }

    /**
     * @return list<string>
     */
    private static function listedIds(Crawler $crawler, string $prefix): array
    {
        return $crawler->filter('.list-group a[href^="' . $prefix . '"]')->each(
            static fn (Crawler $link): string => substr((string) $link->attr('href'), strlen($prefix), 36),
        );
    }
}

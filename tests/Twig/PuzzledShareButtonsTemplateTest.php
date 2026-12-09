<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Results\Puzzled\PuzzledCardFacts;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\PuzzledCardUrls;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\PuzzledCardStyle;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * The share slide's buttons (`puzzled/_share_buttons.html.twig`) with `puzzled_card_urls(owner, recap)`: the owner
 * gets the preview of the checked style's card (its alt = what the card says), the style picker (From my puzzles
 * checked when the card has a cover picture, else Light), the controller, a download link to the signed Story of the checked style and the Copy link button; an admin's `?as=` preview, a missing
 * recap and anybody but the owner get nothing - never a signed URL of somebody else's card.
 */
final class PuzzledShareButtonsTemplateTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_REGULAR;

    private const string SLIDE = <<<'TWIG'
<div class="pz-actions">{{ include('puzzled/_share_buttons.html.twig', {cardUrls: puzzled_card_urls(owner, recap), isAdminPreview: isAdminPreview}) }}</div>
TWIG;

    protected function tearDown(): void
    {
        TestingViewer::signOut(self::getContainer());

        parent::tearDown();
    }

    public function testTheOwnerGetsTheButtons(): void
    {
        self::bootKernel();
        TestingViewer::signIn(self::getContainer(), self::OWNER);

        $crawler = new Crawler($this->render(self::OWNER, isAdminPreview: false));

        $share = $crawler->filter('[data-controller="puzzled-share"]');
        self::assertCount(1, $share);
        $story = (string) $share->attr('data-puzzled-share-image-url-value');
        self::assertMatchesRegularExpression('~/en/puzzled/2026/card/story/(light|dark|colour|covers)/[0-9a-f-]+\.jpg$~', $story);

        // The style picker: one signed URL per style, the default checked and the one the buttons use
        $hasPictures = $this->facts(self::OWNER)->hasCoverPictures();
        $styles = $crawler->filter('[data-testid="puzzled-card-styles"] input[type="radio"]');
        $expected = $hasPictures ? ['light', 'dark', 'colour', 'covers'] : ['light', 'dark', 'colour'];
        self::assertSame($expected, $styles->each(static fn (Crawler $radio): string => (string) $radio->attr('value')));
        $checked = $crawler->filter('[data-testid="puzzled-card-styles"] input:checked');
        self::assertCount(1, $checked);
        self::assertSame($hasPictures ? 'covers' : 'light', $checked->attr('value'));
        self::assertSame($story, $checked->attr('data-story-url'));
        self::assertStringContainsString('/card/story/' . $checked->attr('value') . '/', $story);
        $urls = $styles->each(static fn (Crawler $radio): string => (string) $radio->attr('data-story-url'));
        self::assertCount(count($expected), array_unique($urls));

        foreach ($styles as $index => $radio) {
            self::assertStringContainsString('/card/story/' . $expected[$index] . '/', $urls[$index]);
        }

        // The preview: the checked style's card itself, not a link; its alt says what the card says, per style
        $preview = $crawler->filter('[data-puzzled-share-target="preview"] img');
        self::assertCount(1, $preview);
        self::assertSame($story, $preview->attr('src'));
        self::assertCount(0, $crawler->filter('[data-puzzled-share-target="preview"] a, a [data-puzzled-share-target="preview"]'));
        $alt = (string) $preview->attr('alt');
        self::assertStringContainsString('Puzzled 2026', $alt);
        self::assertMatchesRegularExpression('~\d+ (puzzles?|puzzlers?)~', $alt);
        self::assertSame($alt, $checked->attr('data-preview-alt'));
        $alts = $styles->each(static fn (Crawler $radio): string => (string) $radio->attr('data-preview-alt'));
        self::assertCount(count($expected), array_unique($alts));

        $save = $crawler->filter('a[data-puzzled-share-target="save"]');
        self::assertSame($story, $save->attr('href'));
        self::assertStringStartsWith('puzzled-2026.', (string) $save->attr('download'));
        self::assertCount(1, $crawler->filter('[data-puzzled-share-target="copyLink"]'));

        // Copy link copies the site's address, nothing personal
        self::assertStringNotContainsString('/card/', (string) $share->attr('data-puzzled-share-site-url-value'));
    }

    /**
     * From my puzzles is the default - offered only for a card with a cover picture; without one Light is checked
     */
    public function testTheDefaultStyleIsFromMyPuzzles(): void
    {
        self::bootKernel();
        $facts = $this->facts(self::OWNER);
        $with = new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, $facts->name, $facts->code, $facts->personality, $facts->solves, $facts->pieces, $facts->seconds, $facts->activeDays, ['puzzles/a.jpg', null], $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces);
        $without = new PuzzledCardFacts($facts->playerId, $facts->year, $facts->tier, $facts->name, $facts->code, $facts->personality, $facts->solves, $facts->pieces, $facts->seconds, $facts->activeDays, [null], $facts->colours, $facts->communityPuzzlers, $facts->communitySolves, $facts->communityPieces);

        self::assertSame(PuzzledCardStyle::Covers, PuzzledCardStyle::default());
        self::assertSame(PuzzledCardStyle::Covers, PuzzledCardUrls::defaultStyle($with));
        self::assertSame(PuzzledCardStyle::cases(), PuzzledCardUrls::offered($with));
        self::assertSame(PuzzledCardStyle::Light, PuzzledCardUrls::defaultStyle($without));
        self::assertSame([PuzzledCardStyle::Light, PuzzledCardStyle::Dark, PuzzledCardStyle::Colour], PuzzledCardUrls::offered($without));
    }

    public function testAnAdminPreviewGetsNothing(): void
    {
        self::bootKernel();
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);

        // Even flagged wrongly as no preview: the owner is not the viewer
        self::assertSame('<div class="pz-actions"></div>', $this->render(self::OWNER, isAdminPreview: false));
        self::assertSame('<div class="pz-actions"></div>', $this->render(self::OWNER, isAdminPreview: true));
    }

    public function testThePreviewFlagDropsTheButtonsAndAMissingRecapGetsNothing(): void
    {
        self::bootKernel();
        TestingViewer::signIn(self::getContainer(), self::OWNER);

        // The preview flag drops every button (Jan 2026-12-09: an admin's preview shows the card and chips read-only)
        $preview = $this->render(self::OWNER, isAdminPreview: true);
        self::assertStringContainsString('data-testid="puzzled-share-preview-note"', $preview);
        self::assertStringNotContainsString('data-puzzled-share-target="save"', $preview);
        self::assertStringNotContainsString('data-puzzled-share-target="share"', $preview);
        self::assertStringNotContainsString('data-puzzled-share-target="copyLink"', $preview);
        self::assertSame('<div class="pz-actions"></div>', $this->render(self::OWNER, isAdminPreview: false, withRecap: false));
    }

    public function testAGuestGetsNothing(): void
    {
        self::bootKernel();

        self::assertSame('<div class="pz-actions"></div>', $this->render(self::OWNER, isAdminPreview: false));
    }

    private function facts(string $ownerId): PuzzledCardFacts
    {
        $container = self::getContainer();
        $container->get(EnsureYearRecap::class)->ensure($ownerId, 2026);
        $recap = $container->get(GetYearRecap::class)->forOwner($ownerId, 2026);
        self::assertNotNull($recap);

        return PuzzledCardFacts::of($recap, $container->get(GetPlayerProfile::class)->byId($ownerId));
    }

    private function render(string $ownerId, bool $isAdminPreview, bool $withRecap = true): string
    {
        $container = self::getContainer();
        $request = Request::create('/en/puzzled/2026');
        $request->setLocale('en');
        $container->get(RequestStack::class)->push($request);

        $container->get(EnsureYearRecap::class)->ensure($ownerId, 2026);
        $recap = $withRecap ? $container->get(GetYearRecap::class)->forOwner($ownerId, 2026) : null;

        if ($withRecap) {
            self::assertNotNull($recap);
        }

        return trim($container->get(Environment::class)->createTemplate(self::SLIDE)->render([
            'owner' => $container->get(GetPlayerProfile::class)->byId($ownerId),
            'recap' => $recap,
            'isAdminPreview' => $isAdminPreview,
        ]));
    }
}

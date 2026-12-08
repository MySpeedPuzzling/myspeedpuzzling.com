<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * The share slide's buttons (`puzzled/_share_buttons.html.twig`) with `puzzled_card_urls(owner, recap)`: the owner
 * gets the controller, a download link to the signed Story and the Copy link button; an admin's `?as=` preview, a
 * missing recap and anybody but the owner get nothing - never a signed URL of somebody else's card.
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
        self::assertMatchesRegularExpression('~/en/puzzled/2026/card/story/[0-9a-f-]+\.(png|jpg)$~', $story);

        $save = $crawler->filter('a[data-puzzled-share-target="save"]');
        self::assertSame($story, $save->attr('href'));
        self::assertStringStartsWith('puzzled-2026.', (string) $save->attr('download'));
        self::assertCount(1, $crawler->filter('[data-puzzled-share-target="copyLink"]'));

        // Copy link copies the site's address, nothing personal
        self::assertStringNotContainsString('/card/', (string) $share->attr('data-puzzled-share-site-url-value'));
    }

    public function testAnAdminPreviewGetsNothing(): void
    {
        self::bootKernel();
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);

        // Even flagged wrongly as no preview: the owner is not the viewer
        self::assertSame('<div class="pz-actions"></div>', $this->render(self::OWNER, isAdminPreview: false));
        self::assertSame('<div class="pz-actions"></div>', $this->render(self::OWNER, isAdminPreview: true));
    }

    public function testTheOwnersOwnPreviewFlagAndAMissingRecapGetNothing(): void
    {
        self::bootKernel();
        TestingViewer::signIn(self::getContainer(), self::OWNER);

        self::assertSame('<div class="pz-actions"></div>', $this->render(self::OWNER, isAdminPreview: true));
        self::assertSame('<div class="pz-actions"></div>', $this->render(self::OWNER, isAdminPreview: false, withRecap: false));
    }

    public function testAGuestGetsNothing(): void
    {
        self::bootKernel();

        self::assertSame('<div class="pz-actions"></div>', $this->render(self::OWNER, isAdminPreview: false));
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

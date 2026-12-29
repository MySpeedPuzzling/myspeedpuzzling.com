<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;

/**
 * player_card() is the one place that puts a card's address on the page (docs/features/players-page/README.md)
 */
final class PlayerCardTwigExtensionTest extends KernelTestCase
{
    public function testTheAddressIsPrintedOnlyForAPlayerTheViewerMayKnow(): void
    {
        self::getContainer()->get(RouterInterface::class)->getContext()->setParameter('_locale', 'en');
        $id = PlayerFixture::PLAYER_REGULAR;

        self::assertSame(' data-player-card="/en/puzzler-card/' . $id . '"', $this->render('{{ player_card(id, hidden: false) }}', $id));
        self::assertSame(' data-player-card="/en/msp-rating/card/' . $id . '" data-rating-card', $this->render('{{ player_card(id, hidden: false, rating: true) }}', $id));
        self::assertSame('', $this->render('{{ player_card(id, hidden: true) }}{{ player_card(id, hidden: true, rating: true) }}', $id));
        self::assertSame('', $this->render('{{ player_card(id, hidden: false) }}', null), 'A guest of a team has no account');
    }

    public function testTheLineUnderAProfilesTabsOpensItsOwnCards(): void
    {
        self::getContainer()->get(RouterInterface::class)->getContext()->setParameter('_locale', 'en');
        $id = PlayerFixture::PLAYER_REGULAR;

        self::assertSame(' data-standing-card="/en/skill-tier/card/' . $id . '"', $this->render('{{ tier_card(id) }}', $id));
        self::assertSame(' data-standing-card="/en/msp-rating/card/' . $id . '?standing=1" data-rating-card', $this->render('{{ place_card(id) }}', $id));
    }

    public function testNoTemplateWritesTheAttributeByHand(): void
    {
        $uses = 0;

        foreach (Finder::create()->files()->in(__DIR__ . '/../../templates')->name('*.twig') as $file) {
            self::assertStringNotContainsString('data-player-card=', $file->getContents(), $file->getRelativePathname());
            self::assertStringNotContainsString('data-standing-card=', $file->getContents(), $file->getRelativePathname());
            $uses += substr_count($file->getContents(), '{{ player_card(');
        }

        self::assertGreaterThanOrEqual(4, $uses);
    }

    private function render(string $template, null|string $id): string
    {
        return self::getContainer()->get(Environment::class)->createTemplate($template)->render(['id' => $id]);
    }
}

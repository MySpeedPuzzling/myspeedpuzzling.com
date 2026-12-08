<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * The members' list names the galleries benefit (the 3-gallery cap, docs/features/galleries.md §8) with its link
 */
final class MembershipBenefitsTemplateTest extends KernelTestCase
{
    public function testTheGalleriesBenefitIsListed(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);
        self::getContainer()->get(RouterInterface::class)->getContext()->setParameter('_locale', 'en');
        self::getContainer()->get(LocaleSwitcher::class)->setLocale('en');

        $html = $twig->render('membership/_benefits.html.twig', ['mode' => 'groups', 'player_id' => PlayerFixture::PLAYER_REGULAR, 'show_links' => true]);

        self::assertStringContainsString('Unlimited galleries', $html);
        self::assertStringContainsString('href="/en/my-galleries"', $html);
    }
}

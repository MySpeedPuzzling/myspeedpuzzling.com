<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Services\Native\StreakWidget;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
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
        self::assertStringNotContainsString('Your streak on your home screen', $html, 'Waits for STREAK_WIDGET_PUBLIC');
    }

    /**
     * Nobody reads about the widget before the switch is on (docs/features/feature_flags.md "STREAK_WIDGET_PUBLIC"), and
     * an app older than 1.1.0, the version it came with, not even then
     */
    #[TestWith([null, false, false])]
    #[TestWith([null, true, true])]
    #[TestWith(['MySpeedPuzzling iOS/1.0.1; build/1500; Hotwire Native iOS; Turbo Native iOS;', true, false])]
    #[TestWith(['MySpeedPuzzling iOS/1.1.0; build/1600; Hotwire Native iOS; Turbo Native iOS;', true, true])]
    #[TestWith(['MySpeedPuzzling iOS/1.1.0; build/1600; Hotwire Native iOS; Turbo Native iOS;', false, false])]
    #[TestWith(['MySpeedPuzzling Android/1.0.0; Hotwire Native Android; Turbo Native Android;', true, false])]
    #[TestWith(['MySpeedPuzzling Android/1.10.0; Hotwire Native Android; Turbo Native Android;', true, true])]
    #[TestWith(['Hotwire Native Android; Turbo Native Android;', true, false])]
    public function testTheStreakWidgetIsListedOnlyWhereItExists(null|string $userAgent, bool $switch, bool $listed): void
    {
        self::bootKernel();
        $requestStack = new RequestStack();
        $request = Request::create('/en/membership');
        $request->headers->set('User-Agent', $userAgent ?? 'Mozilla/5.0 (Macintosh)');
        $requestStack->push($request);
        $settings = self::getContainer()->get(StoreBillingSettings::class);

        self::assertSame($listed, new StreakWidget(new PlatformDetector($requestStack, $settings), $requestStack, $switch)->isOut());
    }
}

<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Message\RecalculateCommunityStats;
use SpeedPuzzling\Web\MessageHandler\RecalculateCommunityStatsHandler;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The apps' scope sheet of the Community page (docs/features/home-feed/phase-1-community.md, PlayersScopeController).
 */
final class PlayersScopeControllerTest extends WebTestCase
{
    private const string IOS = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; build/1300; Hotwire Native iOS; bridge-components: [button tab-links share haptic search overlay link-menu top-bar]';

    public function testWorldAndYourCountryFirstThenTheTopThenEveryCountry(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => self::IOS]);
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());
        // John Doe lives in Czechia
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/native/en/community/scope');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');

        $lists = $crawler->filter('.community-sheet-list');
        self::assertCount(3, $lists);
        self::assertSame(
            ['/en/puzzlers', '/en/puzzlers?scope=cz'],
            $lists->eq(0)->filter('a.community-sheet-row:not([hidden])')->each(static fn ($row): string => (string) $row->attr('href')),
        );
        self::assertSame('page', $lists->eq(0)->filter('a')->first()->attr('aria-current'));

        $alphabetical = $lists->eq(2)->filter('.community-sheet-name')->each(static fn ($name): string => trim($name->text()));
        $sorted = $alphabetical;
        sort($sorted);
        self::assertSame($sorted, $alphabetical);
        self::assertContains('Czechia', $alphabetical);

        // Below the tab root every tap pushes
        self::assertCount(0, $crawler->filter('[data-turbo-action="replace"]'));
    }

    public function testAGuestGetsTheGuessFilledInOnTheDevice(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => self::IOS]);
        $crawler = $browser->request('GET', '/native/en/community/scope');

        self::assertResponseIsSuccessful();
        self::assertSame('false', $crawler->filter('[data-controller="players-scope-guess"]')->attr('data-players-scope-guess-skip-value'));
        self::assertCount(1, $crawler->filter('a[hidden][data-players-scope-guess-target="chip"]'));
        // No country has puzzlers yet: the script reads an object, "[]" would stop it
        self::assertSame('{}', $crawler->filter('[data-controller="players-scope-guess"]')->attr('data-players-scope-guess-countries-value'));
    }

    public function testBelowAPushedCountryAnotherCountryReplacesItAndWorldGoesBack(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => self::IOS]);
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        $crawler = $browser->request('GET', '/native/en/community/scope?from=de');

        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('a.community-sheet-row[href="/en/puzzlers"]')->attr('data-turbo-action'));
        self::assertSame('replace', $crawler->filter('a.community-sheet-row[href="/en/puzzlers?scope=cz"]')->first()->attr('data-turbo-action'));
        self::assertSame('page', $crawler->filter('a.community-sheet-row[href="/en/puzzlers?scope=de"]')->first()->attr('aria-current'));
    }

    public function testTheSheetIsANativeModalAtHalfHeightOnIos(): void
    {
        $configuration = self::getContainer()->get(NativePathConfiguration::class);

        foreach ([[Platform::Ios, true], [Platform::Android, false]] as [$platform, $medium]) {
            $rules = $configuration->for($platform)['rules'];
            $matching = array_values(array_filter(
                $rules,
                static fn (array $rule): bool => array_filter($rule['patterns'], static fn (string $pattern): bool => preg_match('~' . $pattern . '~', '/native/en/community/scope') === 1) !== [] && ($rule['properties']['context'] ?? null) === 'modal',
            ));

            self::assertNotEmpty($matching, $platform->value);
            self::assertSame($medium ? 'medium' : null, $matching[0]['properties']['modal_style'] ?? null, $platform->value);
        }
    }
}

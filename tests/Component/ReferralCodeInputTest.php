<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use SpeedPuzzling\Web\Query\GetPendingReferral;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OwnIconFinder;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class ReferralCodeInputTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testInputIsAlwaysVisible(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_FAVORITES);

        $testComponent = $this->createLiveComponent('ReferralCodeInput', [], $client);
        $testComponent->setRouteLocale('en');

        $rendered = $testComponent->render();
        $html = $rendered->toString();

        $this->assertStringContainsString('data-model="code"', $html);
        self::assertCount(1, OwnIconFinder::find(new Crawler($html), 'gift'));
    }

    public function testValidCodeShowsAffiliateName(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_FAVORITES);

        $testComponent = $this->createLiveComponent('ReferralCodeInput', [], $client);
        $testComponent->setRouteLocale('en');

        $testComponent->set('code', 'player1');
        $testComponent->call('validateCode');

        $rendered = $testComponent->render();
        $html = $rendered->toString();

        $this->assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $html);
        self::assertCount(1, OwnIconFinder::find(new Crawler($html), 'gift'));
    }

    public function testInvalidCodeShowsError(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_FAVORITES);

        $testComponent = $this->createLiveComponent('ReferralCodeInput', [], $client);
        $testComponent->setRouteLocale('en');

        $testComponent->set('code', 'INVALIDCODE');
        $testComponent->call('validateCode');

        $rendered = $testComponent->render();
        $html = $rendered->toString();

        $this->assertStringContainsString('invalid-feedback', $html);
    }

    public function testPlayerNotInProgramShowsError(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_FAVORITES);

        $testComponent = $this->createLiveComponent('ReferralCodeInput', [], $client);
        $testComponent->setRouteLocale('en');

        $testComponent->set('code', 'player3');
        $testComponent->call('validateCode');

        $rendered = $testComponent->render();
        $html = $rendered->toString();

        $this->assertStringContainsString('invalid-feedback', $html);
    }

    public function testAValidCodeIsRememberedOnTheAccountUntilItIsCleared(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_FAVORITES);
        $testComponent = $this->createLiveComponent('ReferralCodeInput', [], $client);
        $testComponent->setRouteLocale('en');

        $testComponent->set('code', '#player1');
        $testComponent->call('validateCode');
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->remembered());

        // Another device of the same player: the field is filled in
        $other = $this->createLiveComponent('ReferralCodeInput', [], $client);
        $other->setRouteLocale('en');
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $other->render()->toString());

        $testComponent->call('clearCode');
        self::assertNull($this->remembered());
    }

    public function testThePlayersOwnCodeCreditsNobody(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);
        $testComponent = $this->createLiveComponent('ReferralCodeInput', [], $client);
        $testComponent->setRouteLocale('en');

        $testComponent->set('code', 'player1');
        $testComponent->call('validateCode');

        self::assertStringContainsString('invalid-feedback', $testComponent->render()->toString());
    }

    private function remembered(): null|string
    {
        return self::getContainer()->get(GetPendingReferral::class)->ofPlayer(PlayerFixture::PLAYER_WITH_FAVORITES)?->playerId;
    }
}

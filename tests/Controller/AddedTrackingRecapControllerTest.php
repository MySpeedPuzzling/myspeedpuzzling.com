<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Message\AddPuzzleTracking;
use SpeedPuzzling\Web\Message\DeletePuzzleSolvingTime;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleIntelligenceFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleNames;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

final class AddedTrackingRecapControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/tracking-added/' . PuzzleSolvingTimeFixture::TIME_01);

        $this->assertResponseRedirects();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/tracking-added/' . PuzzleSolvingTimeFixture::TIME_01);

        $this->assertResponseIsSuccessful();
    }

    /**
     * Right after saving, alone and with others: open to whoever saved it and to every registered partner, again after a
     * reload; "Puzzled with" names everybody but the viewer. Nobody else gets the page, an admin neither.
     */
    public function testOnlyThePeopleOfTheResultOpenIt(): void
    {
        $browser = self::createClient();
        $john = PlayerFixture::PLAYER_REGULAR;
        $michael = PlayerFixture::PLAYER_WITH_FAVORITES;
        $sarah = PlayerFixture::PLAYER_WITH_STRIPE;

        $results = [
            'alone' => [[], [$john => []]],
            'a pair' => [['#player4'], [$john => ['Sarah Williams'], $sarah => ['John Doe']]],
            'a team' => [['#player4', '#player3'], [
                $john => ['Sarah Williams', 'Michael Johnson'],
                $sarah => ['John Doe', 'Michael Johnson'],
                $michael => ['John Doe', 'Sarah Williams'],
            ]],
            'a guest without an account' => [['Grandma'], [$john => ['Grandma']]],
            'a partner and a guest' => [['#player4', 'Grandma'], [$john => ['Sarah Williams', 'Grandma'], $sarah => ['John Doe', 'Grandma']]],
        ];

        foreach ($results as $label => [$groupPlayers, $people]) {
            $trackingId = Uuid::uuid7();
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleTracking(
                trackingId: $trackingId,
                userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
                puzzleId: PuzzleFixture::PUZZLE_1500_01,
                comment: 'A slow evening',
                finishedPuzzlesPhoto: null,
                groupPlayers: $groupPlayers,
                finishedAt: null,
            ));
            $url = '/en/tracking-added/' . $trackingId->toString();

            foreach ($people as $playerId => $names) {
                TestingLogin::asPlayer($browser, $playerId);

                foreach (['opened', 'reloaded'] as $time) {
                    $crawler = $browser->request('GET', $url);
                    self::assertResponseIsSuccessful("{$label}, {$playerId}, {$time}");
                    self::assertStringContainsString('A slow evening', $crawler->filter('.card-body')->text());
                    self::assertSame($names, $crawler->filter('[data-testid="result-people"] .lb-name')->each(static fn (Crawler $name): string => trim($name->text())), "{$label}, {$playerId}");
                }
            }

            foreach (array_diff([$michael, $sarah, PlayerFixture::PLAYER_ADMIN], array_keys($people)) as $playerId) {
                TestingLogin::asPlayer($browser, $playerId);
                $browser->request('GET', $url);
                self::assertResponseStatusCodeSame(404, "{$label}, {$playerId}");
            }

            self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeletePuzzleSolvingTime(PlayerFixture::PLAYER_REGULAR_USER_ID, $trackingId->toString()));
            TestingLogin::asPlayer($browser, $john);
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(404, "{$label}, deleted");
        }
    }

    /**
     * The name in the viewer's language under the main title: PLAYER_REGULAR is from Czechia, so on an English page
     * the Czech one - and on a German page the German one
     */
    public function testShowsTheNameInTheViewersLanguage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $puzzle = $entityManager->find(Puzzle::class, PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($puzzle);
        $puzzle->changeNames($puzzle->name, $puzzle->nameLanguage, PuzzleNames::fromArray([
            ['name' => 'Puzzle One', 'language' => null],
            ['name' => 'Bayerische Romanze', 'language' => 'de'],
            ['name' => 'Hádanka jedna', 'language' => 'cs'],
        ]), TestClock::now());
        $entityManager->flush();
        $entityManager->clear();

        $browser->request('GET', '/en/tracking-added/' . PuzzleSolvingTimeFixture::TIME_01);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('h2.part-title + p.puzzle-name-local[lang="cs"]', 'Hádanka jedna');

        $browser->request('GET', '/de/tracking-hinzugefuegt/' . PuzzleSolvingTimeFixture::TIME_01);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('h2.part-title + p.puzzle-name-local[lang="de"]', 'Bayerische Romanze');
    }

    public function testCollectionCtaIsShownForPuzzleNotInCollection(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/tracking-added/' . PuzzleIntelligenceFixture::INTEL_TIME_13);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#recap-collection-cta');
    }

    public function testCollectionCtaIsHiddenWhenPuzzleIsAlreadyInCollection(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/tracking-added/' . PuzzleSolvingTimeFixture::TIME_46_RELAX_NO_FINISHED_AT);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('#recap-collection-cta');
    }
}

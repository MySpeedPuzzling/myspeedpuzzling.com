<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Events;

use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An organiser page of an event that does not exist (a deleted draft, a mistyped link) answers 404 "Page not found" -
 * for its organiser, an admin and anybody else alike - never the generic error page of a 403.
 */
final class MissingEventOrganiserPagesTest extends WebTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        yield 'overview' => ['/en/manage-event/%s'];
        yield 'more' => ['/en/manage-event/%s/more'];
        yield 'edit' => ['/en/edit-event/%s'];
        yield 'rounds' => ['/en/manage-event-rounds/%s'];
        yield 'participants sheet' => ['/en/participants-sheet/%s'];
        yield 'registration' => ['/en/manage-event-registration/%s'];
        yield 'own question of the registration' => ['/en/manage-event-registration/%s/questions/add'];
        yield 'ready-made questions of the registration' => ['/en/manage-event-registration/%s/questions/new'];
        yield 'preview of the own questions' => ['/en/manage-event-registration/%s/questions/preview'];
        yield 'referees' => ['/en/manage-event-referees/%s'];
        yield 'results overview' => ['/en/manage-event-results/%s'];
        yield 'name tags' => ['/en/name-tags/%s'];
        yield 'toolkit' => ['/en/manage-event-toolkit/%s'];
        yield 'displays' => ['/en/manage-displays/%s'];
        yield 'wizard extras' => ['/en/new-event/%s/extras'];
        yield 'wizard review' => ['/en/new-event/%s/review'];
        yield 'backfill done' => ['/en/new-event/%s/past/done'];
        yield 'online timing' => ['/en/online-competitions/%s/links'];
        yield 'event page sections' => ['/en/manage-event-page/%s'];
    }

    #[DataProvider('pages')]
    public function testAMissingEventIsNotFound(string $page): void
    {
        $browser = self::createClient();

        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN] as $player) {
            TestingLogin::asPlayer($browser, $player);
            $browser->request('GET', sprintf($page, Uuid::uuid7()->toString()));
            self::assertResponseStatusCodeSame(404, $player);
            $browser->request('GET', sprintf($page, 'not-a-uuid'));
            self::assertResponseStatusCodeSame(404, $player);
        }
    }
}

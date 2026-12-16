<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ParticipantsSheet;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture as League;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * POST /{_locale}/participants-sheet-api/{competitionId}/copy-people - the sheet's preview of "Copy people to other
 * rounds" (the write is the sheet's own change set; what is planned: CopyRoundPeopleControllerTest, the matching:
 * RoundPeopleCopyPlannerTest).
 */
final class PreviewRoundPeopleCopyControllerTest extends WebTestCase
{
    private const string URL = '/en/participants-sheet-api/' . League::VENUE_B . '/copy-people';

    public function testTheOrganiserSeesWhomEveryOtherRoundWouldGet(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $database = self::getContainer()->get(Connection::class);
        $week1 = League::round('b', 'competitive', 1);
        $week2 = League::round('b', 'competitive', 2);
        $week3 = League::round('b', 'competitive', 3);

        $post = static function (mixed $body) use ($browser): mixed {
            $browser->request('POST', self::URL, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_X_CSRF_TOKEN' => 'csrf-token'], content: (string) json_encode($body));

            return json_decode((string) $browser->getResponse()->getContent(), true);
        };

        $post(['roundId' => $week1]);
        self::assertResponseStatusCodeSame(401);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $post(['roundId' => $week1]);
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $takeOut = 'DELETE FROM competition_participant_round WHERE round_id IN (:week2, :week3) AND participant_id IN (:blue, :quick)';
        $people = ['blue' => League::PARTICIPANT_B_BLUE_2, 'quick' => League::PARTICIPANT_B_QUICK_2];
        $database->executeStatement($takeOut, ['week2' => $week2, 'week3' => $week3, ...$people]);
        $entries = $database->fetchOne('SELECT COUNT(*) FROM competition_participant_round');

        // Every other round of the category, only the people asked about (the offer after typing somebody in)
        $answer = $post(['roundId' => $week1, 'participantIds' => [League::PARTICIPANT_B_BLUE_2]]);
        self::assertResponseIsSuccessful((string) json_encode($answer));
        self::assertIsArray($answer);
        self::assertTrue($answer['dryRun']);
        self::assertSame(2, $answer['addedCount']);
        self::assertIsArray($answer['rounds']);
        self::assertCount(9, $answer['rounds']);
        $added = [];
        foreach ($answer['rounds'] as $round) {
            self::assertIsArray($round);
            self::assertIsArray($round['added']);
            foreach ($round['added'] as $person) {
                self::assertIsArray($person);
                $added[] = [$round['roundId'], $person['participantId']];
            }
        }
        self::assertSame([[$week2, League::PARTICIPANT_B_BLUE_2], [$week3, League::PARTICIPANT_B_BLUE_2]], $added);

        $answer = $post(['roundId' => $week1]);
        self::assertIsArray($answer);
        self::assertSame(4, $answer['addedCount']);
        self::assertSame($entries, $database->fetchOne('SELECT COUNT(*) FROM competition_participant_round'));

        // Another event's round, no round at all
        $answer = $post(['roundId' => League::round('a', 'competitive', 1)]);
        self::assertResponseStatusCodeSame(404);
        self::assertIsArray($answer);
        self::assertSame('Something changed on the event meanwhile - nothing was saved. Try again.', $answer['message']);
        $post(['participantIds' => []]);
        self::assertResponseStatusCodeSame(400);
    }
}
